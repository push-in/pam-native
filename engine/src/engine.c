/* The retained engine (lib.rs), mutation coalescing (bridge_v2.rs),
 * performance observer (performance.rs) and the exported C ABI (ffi.rs). */
#define _POSIX_C_SOURCE 200809L
#include <float.h>
#include <stdatomic.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "engine_internal.h"
#include "platform.h"

/* ---- performance (performance.rs) ------------------------------------------ */

enum { STAGE_DECODE = 1, STAGE_RECONCILE = 2, STAGE_LAYOUT = 3, STAGE_ENCODE = 4, STAGE_COUNT = 8 };

static const uint64_t HISTOGRAM_BUCKETS_MICROS[16] = {
    10, 25, 50, 100, 250, 500, 1000, 2000, 4000, 8000, 12000, 16000, 24000, 40000, 80000, UINT64_MAX,
};

typedef struct stage_snapshot {
    uint64_t samples;
    uint64_t total_micros;
    uint64_t maximum_micros;
    uint64_t buckets[16];
} stage_snapshot;

typedef struct performance_observer {
    stage_snapshot stages[STAGE_COUNT];
    uint64_t frames;
    uint64_t deadline_misses;
    uint64_t coalesced_commands;
} performance_observer;

static uint64_t saturating_add(uint64_t a, uint64_t b) {
    return a > UINT64_MAX - b ? UINT64_MAX : a + b;
}

static uint64_t now_nanos(void) {
    return pam_monotonic_nanos();
}

static void performance_record(performance_observer *p, int stage, uint64_t nanos) {
    uint64_t micros = nanos / 1000;
    stage_snapshot *s = &p->stages[stage];
    s->samples = saturating_add(s->samples, 1);
    s->total_micros = saturating_add(s->total_micros, micros);
    if (micros > s->maximum_micros) {
        s->maximum_micros = micros;
    }
    size_t bucket = 15;
    for (size_t i = 0; i < 16; i++) {
        if (micros <= HISTOGRAM_BUCKETS_MICROS[i]) {
            bucket = i;
            break;
        }
    }
    s->buckets[bucket] = saturating_add(s->buckets[bucket], 1);
}

static uint64_t percentile_micros(const stage_snapshot *s, uint64_t percentile) {
    if (s->samples == 0) {
        return 0;
    }
    uint64_t target;
    if (s->samples > UINT64_MAX / percentile) {
        target = UINT64_MAX / 100 + (UINT64_MAX % 100 != 0);
    } else {
        uint64_t product = s->samples * percentile;
        target = product / 100 + (product % 100 != 0);
    }
    uint64_t observed = 0;
    for (size_t i = 0; i < 16; i++) {
        observed = saturating_add(observed, s->buckets[i]);
        if (observed >= target) {
            return HISTOGRAM_BUCKETS_MICROS[i] < s->maximum_micros ? HISTOGRAM_BUCKETS_MICROS[i] : s->maximum_micros;
        }
    }
    return s->maximum_micros;
}

/* ---- engine state (lib.rs) ------------------------------------------------- */

typedef enum engine_error_code {
    ENGINE_OK = 0,
    ENGINE_PROTOCOL,
    ENGINE_LAYOUT,
    ENGINE_INVALID_VIEWPORT,
    ENGINE_PATCH_WITHOUT_TREE,
    ENGINE_UNKNOWN_PATCH_NODE,
    ENGINE_INVALID_NATIVE_CHILD,
    ENGINE_OUT_OF_MEMORY
} engine_error_code;

typedef struct engine_error {
    engine_error_code code;
    pam_protocol_error protocol;
    pam_layout_error layout;
    uint64_t a;
    uint64_t b;
} engine_error;

typedef struct engine {
    pam_tree current;
    bool has_current;
    float viewport_width;
    float viewport_height;
    float text_scale;
    pam_font_metrics_cache *font_metrics;
    pam_host_text_measurer *text_measurer;
    bool has_safe_area;
    float safe_area[4];
    float keyboard_inset;
    pam_u64_map surface_keyboard_insets; /* .f */
    uint32_t surface_policy;
    pam_u64_map auto_safe_area; /* .f4 */
    bool automatic_safe_area;
    pam_u64_map layouts; /* .layout */
    /* A layout input (viewport, text scale, insets, keyboard, surface
     * policy, text measurer, fonts) changed since the last full layout:
     * `layouts` may no longer be what a full layout computes, so the next
     * structural patch lays out the whole tree. */
    bool layout_inputs_changed;
    uint64_t laid_out_switch_key; /* pam_layout_host_switch_key() of the last full layout */
    uint64_t commits;
    uint64_t created;
    uint64_t removed;
    uint64_t updated;
    uint64_t full_commits;
    uint64_t patch_commits;
    uint64_t input_bytes;
    uint64_t output_bytes;
    uint64_t frame_budget_nanos;
    performance_observer performance;
} engine;

struct PamNativeEngineHandle {
    engine engine;
    char *last_error;
    size_t last_error_length;
};

static bool fail(engine_error *error, engine_error_code code, uint64_t a, uint64_t b) {
    memset(error, 0, sizeof(*error));
    error->code = code;
    error->a = a;
    error->b = b;
    return false;
}

static bool fail_protocol(engine_error *error, const pam_protocol_error *protocol) {
    memset(error, 0, sizeof(*error));
    if (protocol->code == PAM_ERR_OUT_OF_MEMORY) {
        error->code = ENGINE_OUT_OF_MEMORY;
        return false;
    }
    error->code = ENGINE_PROTOCOL;
    error->protocol = *protocol;
    return false;
}

static bool fail_layout(engine_error *error, const pam_layout_error *layout) {
    memset(error, 0, sizeof(*error));
    if (layout->code == PAM_LAYOUT_OUT_OF_MEMORY) {
        error->code = ENGINE_OUT_OF_MEMORY;
        return false;
    }
    error->code = ENGINE_LAYOUT;
    error->layout = *layout;
    return false;
}

/* Rust `format!("{error:?}")` of EngineError. */
static int engine_error_debug(const engine_error *error, char *buffer, size_t capacity) {
    char inner[256];
    switch (error->code) {
    case ENGINE_PROTOCOL:
        pam_protocol_error_debug(&error->protocol, inner, sizeof(inner));
        return snprintf(buffer, capacity, "Protocol(%s)", inner);
    case ENGINE_LAYOUT:
        pam_layout_error_debug(&error->layout, inner, sizeof(inner));
        return snprintf(buffer, capacity, "Layout(%s)", inner);
    case ENGINE_INVALID_VIEWPORT: return snprintf(buffer, capacity, "InvalidViewport");
    case ENGINE_PATCH_WITHOUT_TREE: return snprintf(buffer, capacity, "PatchWithoutTree");
    case ENGINE_UNKNOWN_PATCH_NODE:
        return snprintf(buffer, capacity, "UnknownPatchNode(%llu)", (unsigned long long)error->a);
    case ENGINE_INVALID_NATIVE_CHILD:
        return snprintf(buffer, capacity, "InvalidNativeChild { owner: %llu, child: %llu }",
                        (unsigned long long)error->a, (unsigned long long)error->b);
    case ENGINE_OUT_OF_MEMORY: return snprintf(buffer, capacity, "OutOfMemory");
    default: return snprintf(buffer, capacity, "Ok");
    }
}

static uint64_t refresh_budget_nanos(double hz) {
    if (hz >= 132.0) {
        return 6944444;
    }
    if (hz >= 105.0) {
        return 8333333;
    }
    if (hz >= 75.0) {
        return 11111111;
    }
    return 16666667;
}

static bool engine_init(engine *e) {
    memset(e, 0, sizeof(*e));
    pam_tree_init(&e->current);
    e->viewport_width = 360.0f;
    e->viewport_height = 800.0f;
    e->text_scale = 1.0f;
    e->surface_policy = PAM_SURFACE_IN_WINDOW;
    e->automatic_safe_area = true;
    e->frame_budget_nanos = 16666667;
    pam_u64_map_init(&e->surface_keyboard_insets);
    pam_u64_map_init(&e->auto_safe_area);
    pam_u64_map_init(&e->layouts);
    e->font_metrics = pam_font_metrics_new();
    return e->font_metrics != NULL;
}

static void engine_destroy(engine *e) {
    pam_tree_free(&e->current);
    pam_font_metrics_free(e->font_metrics);
    if (e->text_measurer != NULL) {
        pam_host_text_measurer_free(e->text_measurer);
    }
    pam_u64_map_free(&e->surface_keyboard_insets);
    pam_u64_map_free(&e->auto_safe_area);
    pam_u64_map_free(&e->layouts);
}

static bool valid_extent(float value) {
    return pam_finitef(value) && value > 0.0f;
}

/* After a full layout, `layouts` matches the current inputs again. */
static void full_layout_done(engine *e) {
    e->layout_inputs_changed = false;
    e->laid_out_switch_key = pam_layout_host_switch_key();
}

static bool engine_set_viewport(engine *e, float width, float height, engine_error *error) {
    if (!pam_finitef(width) || !pam_finitef(height) || width <= 0.0f || height <= 0.0f) {
        return fail(error, ENGINE_INVALID_VIEWPORT, 0, 0);
    }
    e->layout_inputs_changed |= width != e->viewport_width || height != e->viewport_height;
    e->viewport_width = width;
    e->viewport_height = height;
    return true;
}

static bool engine_set_text_scale(engine *e, float text_scale, engine_error *error) {
    if (!valid_extent(text_scale)) {
        return fail(error, ENGINE_INVALID_VIEWPORT, 0, 0);
    }
    e->layout_inputs_changed |= text_scale != e->text_scale;
    e->text_scale = text_scale;
    return true;
}

/* ---- mutation lists -------------------------------------------------------- */

typedef struct mutation_list {
    pam_mutation *items;
    size_t count;
    size_t capacity;
    bool failed;
} mutation_list;

static pam_mutation *push(mutation_list *list, uint8_t kind, uint64_t id) {
    if (list->failed) {
        return NULL;
    }
    if (list->count == list->capacity) {
        size_t capacity = list->capacity < 32 ? 32 : list->capacity * 2;
        pam_mutation *items = realloc(list->items, sizeof(pam_mutation) * capacity);
        if (items == NULL) {
            list->failed = true;
            return NULL;
        }
        list->items = items;
        list->capacity = capacity;
    }
    pam_mutation *m = &list->items[list->count++];
    memset(m, 0, sizeof(*m));
    m->kind = kind;
    m->id = id;
    return m;
}

static void push_layout(mutation_list *list, uint64_t id, pam_layout frame) {
    pam_mutation *m = push(list, PAM_MUTATION_LAYOUT, id);
    if (m != NULL) {
        m->u.frame = frame;
    }
}

static void push_update(mutation_list *list, uint64_t id, uint16_t key, const pam_value *value) {
    pam_mutation *m = push(list, PAM_MUTATION_UPDATE, id);
    if (m != NULL) {
        m->key = key;
        m->has_value = value != NULL;
        m->u.value = value;
    }
}

static void append_creates(const pam_tree *tree, const pam_children *children, uint64_t id, mutation_list *list) {
    const pam_node *node = pam_tree_get(tree, id);
    if (node == NULL) {
        return;
    }
    pam_mutation *m = push(list, PAM_MUTATION_CREATE, id);
    if (m == NULL) {
        return;
    }
    m->u.node = node;
    size_t count;
    const pam_node *const *kids = pam_children_of(children, id, &count);
    for (size_t i = 0; i < count; i++) {
        append_creates(tree, children, kids[i]->id, list);
    }
}

static void append_removes(const pam_children *children, uint64_t id, pam_u64_map *removed, mutation_list *list) {
    bool inserted = false;
    if (pam_u64_map_entry(removed, id, &inserted) == NULL) {
        list->failed = true;
        return;
    }
    if (!inserted) {
        return;
    }
    size_t count;
    const pam_node *const *kids = pam_children_of(children, id, &count);
    for (size_t i = 0; i < count; i++) {
        append_removes(children, kids[i]->id, removed, list);
    }
    push(list, PAM_MUTATION_REMOVE, id);
}

/* lib.rs `diff`. Both trees sorted by id. */
static void diff(const pam_tree *current, const pam_tree *next, const pam_children *next_children,
                 mutation_list *list) {
    pam_children current_children;
    pam_u64_map removed;
    pam_u64_map_init(&removed);
    if (!pam_children_build(&current_children, current)) {
        list->failed = true;
        return;
    }
    if (current->root != next->root) {
        append_removes(&current_children, current->root, &removed, list);
        push(list, PAM_MUTATION_SET_ROOT, next->root);
        append_creates(next, next_children, next->root, list);
        goto done;
    }
    /* Removed subtrees, ascending id of their topmost removed node. */
    for (uint32_t i = 0; i < current->count; i++) {
        const pam_node *node = &current->nodes[i];
        if (pam_tree_get(next, node->id) != NULL) {
            continue;
        }
        bool parent_removed = node->parent != 0 && pam_tree_get(current, node->parent) != NULL &&
                              pam_tree_get(next, node->parent) == NULL;
        if (!parent_removed) {
            append_removes(&current_children, node->id, &removed, list);
        }
    }
    /* New subtrees. */
    for (uint32_t i = 0; i < next->count; i++) {
        const pam_node *node = &next->nodes[i];
        if (pam_tree_get(current, node->id) != NULL) {
            continue;
        }
        bool parent_new = node->parent != 0 && pam_tree_get(next, node->parent) != NULL &&
                          pam_tree_get(current, node->parent) == NULL;
        if (!parent_new) {
            append_creates(next, next_children, node->id, list);
        }
    }
    for (uint32_t i = 0; i < next->count; i++) {
        const pam_node *next_node = &next->nodes[i];
        const pam_node *current_node = pam_tree_get(current, next_node->id);
        if (current_node == NULL) {
            continue;
        }
        if (current_node->kind != next_node->kind) {
            if (pam_u64_map_get(&removed, next_node->id) == NULL) {
                append_removes(&current_children, next_node->id, &removed, list);
            }
            append_creates(next, next_children, next_node->id, list);
            continue;
        }
        if (current_node->parent != next_node->parent || current_node->index != next_node->index) {
            pam_mutation *m = push(list, PAM_MUTATION_MOVE, next_node->id);
            if (m != NULL) {
                m->parent = next_node->parent;
                m->index = next_node->index;
            }
        }
        /* Union of both sorted key lists, ascending. */
        uint16_t a = 0, b = 0;
        while (a < current_node->property_count || b < next_node->property_count) {
            uint16_t key;
            const pam_value *before = NULL, *after = NULL;
            if (b >= next_node->property_count ||
                (a < current_node->property_count &&
                 current_node->properties[a].key < next_node->properties[b].key)) {
                key = current_node->properties[a].key;
                before = &current_node->properties[a++].value;
            } else if (a >= current_node->property_count ||
                       next_node->properties[b].key < current_node->properties[a].key) {
                key = next_node->properties[b].key;
                after = &next_node->properties[b++].value;
            } else {
                key = next_node->properties[b].key;
                before = &current_node->properties[a++].value;
                after = &next_node->properties[b++].value;
            }
            bool same = before != NULL && after != NULL && pam_value_equal(before, after);
            if (!same) {
                push_update(list, next_node->id, key, after);
            }
        }
    }
done:
    pam_children_free(&current_children);
    pam_u64_map_free(&removed);
}

/* bridge_v2::coalesce_in_place: keep only the last Update per (id, key), the
 * last Layout and Move per id and the last SetRoot. */
typedef struct coalesce_entry {
    uint8_t kind;
    uint16_t key;
    uint64_t id;
    size_t index;
} coalesce_entry;

static int compare_coalesce(const void *left, const void *right) {
    const coalesce_entry *a = left, *b = right;
    if (a->kind != b->kind) {
        return a->kind < b->kind ? -1 : 1;
    }
    if (a->id != b->id) {
        return a->id < b->id ? -1 : 1;
    }
    if (a->key != b->key) {
        return a->key < b->key ? -1 : 1;
    }
    return a->index < b->index ? -1 : a->index > b->index ? 1 : 0;
}

static bool coalesce_in_place(mutation_list *list, size_t *removed_count) {
    *removed_count = 0;
    size_t n = 0;
    for (size_t i = 0; i < list->count; i++) {
        uint8_t kind = list->items[i].kind;
        n += kind != PAM_MUTATION_CREATE && kind != PAM_MUTATION_REMOVE;
    }
    if (n < 2) {
        return true;
    }
    coalesce_entry *entries = malloc(sizeof(coalesce_entry) * n);
    uint8_t *drop = calloc(list->count, 1);
    if (entries == NULL || drop == NULL) {
        free(entries);
        free(drop);
        return false;
    }
    size_t k = 0;
    for (size_t i = 0; i < list->count; i++) {
        const pam_mutation *m = &list->items[i];
        if (m->kind == PAM_MUTATION_CREATE || m->kind == PAM_MUTATION_REMOVE) {
            continue;
        }
        entries[k].kind = m->kind;
        entries[k].key = m->kind == PAM_MUTATION_UPDATE ? m->key : 0;
        entries[k].id = m->kind == PAM_MUTATION_SET_ROOT ? 0 : m->id;
        entries[k].index = i;
        k++;
    }
    qsort(entries, n, sizeof(coalesce_entry), compare_coalesce);
    for (size_t i = 0; i + 1 < n; i++) {
        if (entries[i].kind == entries[i + 1].kind && entries[i].id == entries[i + 1].id &&
            entries[i].key == entries[i + 1].key) {
            drop[entries[i].index] = 1;
        }
    }
    size_t out = 0;
    for (size_t i = 0; i < list->count; i++) {
        if (!drop[i]) {
            list->items[out++] = list->items[i];
        }
    }
    *removed_count = list->count - out;
    list->count = out;
    free(entries);
    free(drop);
    return true;
}

static bool encode_mutations(engine *e, pam_bytes *output, mutation_list *list, engine_error *error) {
    if (list->failed) {
        return fail(error, ENGINE_OUT_OF_MEMORY, 0, 0);
    }
    size_t removed;
    if (!coalesce_in_place(list, &removed)) {
        return fail(error, ENGINE_OUT_OF_MEMORY, 0, 0);
    }
    e->performance.coalesced_commands = saturating_add(e->performance.coalesced_commands, removed);
    uint64_t started = now_nanos();
    pam_protocol_error protocol;
    bool ok = pam_batch_encode_into(output, list->items, list->count, &protocol);
    performance_record(&e->performance, STAGE_ENCODE, now_nanos() - started);
    return ok || fail_protocol(error, &protocol);
}

static void count_mutations(engine *e, const mutation_list *list) {
    for (size_t i = 0; i < list->count; i++) {
        switch (list->items[i].kind) {
        case PAM_MUTATION_CREATE: e->created = saturating_add(e->created, 1); break;
        case PAM_MUTATION_REMOVE: e->removed = saturating_add(e->removed, 1); break;
        case PAM_MUTATION_UPDATE:
        case PAM_MUTATION_MOVE: e->updated = saturating_add(e->updated, 1); break;
        default: break;
        }
    }
}

/* Layout mutations for every id (ascending) whose frame changed. */
static bool push_changed_layouts(const engine *e, const pam_u64_map *next, mutation_list *list) {
    size_t count;
    uint64_t *ids = pam_u64_map_sorted_keys(next, &count);
    if (ids == NULL && next->count > 0) {
        return false;
    }
    for (size_t i = 0; i < count; i++) {
        pam_layout frame = pam_u64_map_get(next, ids[i])->layout;
        const pam_map_value *previous = pam_u64_map_get(&e->layouts, ids[i]);
        if (previous == NULL || !pam_layout_equal(previous->layout, frame)) {
            push_layout(list, ids[i], frame);
        }
    }
    free(ids);
    return true;
}

/* The two thread-local scopes every layout runs in. */
typedef struct layout_scopes {
    pam_text_scope text;
    pam_auto_safe_area_scope automatic;
} layout_scopes;

static void scopes_enter(engine *e, layout_scopes *scopes) {
    pam_text_scope_enter(&scopes->text, e->text_measurer, e->has_safe_area ? e->safe_area : NULL, e->keyboard_inset,
                         e->surface_policy, &e->surface_keyboard_insets);
    pam_auto_safe_area_scope_enter(&scopes->automatic, &e->auto_safe_area, e->automatic_safe_area);
}

/* auto_scope.finish() then the text scope guard drop. A failed layout drops
 * the scope instead: the taken padding is lost, as in Rust. */
static void scopes_exit(engine *e, layout_scopes *scopes, bool keep_padding) {
    pam_auto_safe_area_scope_finish(&scopes->automatic, &e->auto_safe_area);
    if (!keep_padding) {
        pam_u64_map_clear(&e->auto_safe_area);
    }
    pam_text_scope_exit(&scopes->text);
}

static uint64_t estimated_tree_bytes(const pam_tree *tree) {
    /* size_of::<Node>() == 48 and size_of::<PropValue>() == 32 in Rust. */
    uint64_t total = 0;
    for (uint32_t i = 0; i < tree->count; i++) {
        total = saturating_add(total, 48);
        for (uint16_t k = 0; k < tree->nodes[i].property_count; k++) {
            const pam_value *v = &tree->nodes[i].properties[k].value;
            bool payload = v->tag == PAM_VALUE_STRING || v->tag == PAM_VALUE_BYTES;
            total = saturating_add(total, payload ? v->length : 32);
        }
    }
    return total;
}

static bool affects_layout(uint16_t key) {
    switch (key) {
    case PAM_PROP_TEXT: case PAM_PROP_WIDTH: case PAM_PROP_HEIGHT: case PAM_PROP_FLEX_GROW: case PAM_PROP_PADDING:
    case PAM_PROP_GAP: case PAM_PROP_PADDING_HORIZONTAL: case PAM_PROP_PADDING_VERTICAL: case PAM_PROP_MARGIN:
    case PAM_PROP_MARGIN_HORIZONTAL: case PAM_PROP_MARGIN_VERTICAL: case PAM_PROP_MIN_WIDTH: case PAM_PROP_MIN_HEIGHT:
    case PAM_PROP_MAX_WIDTH: case PAM_PROP_MAX_HEIGHT: case PAM_PROP_ALIGN_ITEMS: case PAM_PROP_ALIGN_SELF:
    case PAM_PROP_JUSTIFY_CONTENT: case PAM_PROP_FONT_SIZE: case PAM_PROP_FONT_WEIGHT: case PAM_PROP_NUMBER_OF_LINES:
    case PAM_PROP_LETTER_SPACING: case PAM_PROP_LINE_HEIGHT: case PAM_PROP_FLEX_DIRECTION: case PAM_PROP_FLEX_WRAP:
    case PAM_PROP_FLEX_SHRINK: case PAM_PROP_PADDING_LEFT: case PAM_PROP_PADDING_TOP: case PAM_PROP_PADDING_RIGHT:
    case PAM_PROP_PADDING_BOTTOM: case PAM_PROP_MARGIN_LEFT: case PAM_PROP_MARGIN_TOP: case PAM_PROP_MARGIN_RIGHT:
    case PAM_PROP_MARGIN_BOTTOM: case PAM_PROP_POSITION_TYPE: case PAM_PROP_LEFT: case PAM_PROP_TOP:
    case PAM_PROP_RIGHT: case PAM_PROP_BOTTOM: case PAM_PROP_LEFT_PERCENT: case PAM_PROP_TOP_PERCENT:
    case PAM_PROP_RIGHT_PERCENT: case PAM_PROP_BOTTOM_PERCENT: case PAM_PROP_ASPECT_RATIO:
    case PAM_PROP_WIDTH_PERCENT: case PAM_PROP_HEIGHT_PERCENT: case PAM_PROP_MAX_WIDTH_PERCENT:
    case PAM_PROP_MAX_HEIGHT_PERCENT: case PAM_PROP_TEXT_TRANSFORM: case PAM_PROP_FONT_STYLE:
    case PAM_PROP_FONT_FAMILY: case PAM_PROP_TEXT_ALLOW_FONT_SCALING: case PAM_PROP_TEXT_MAX_FONT_SIZE_MULTIPLIER:
    case PAM_PROP_TEXT_ADJUSTS_FONT_SIZE_TO_FIT: case PAM_PROP_TEXT_MINIMUM_FONT_SCALE: case PAM_PROP_VISIBLE:
    case PAM_PROP_LIST_SECTION: case PAM_PROP_LIST_ACTIVE_SECTION: case PAM_PROP_MARGIN_LEFT_AUTO:
    case PAM_PROP_SCROLL_HORIZONTAL: case PAM_PROP_SCROLL_FILL_VIEWPORT: case PAM_PROP_GRID_COLUMNS:
    case PAM_PROP_GRID_MIN_COLUMN_WIDTH: case PAM_PROP_GRID_TEMPLATE: case PAM_PROP_GRID_SPAN2XL:
    case PAM_PROP_GRID_OFFSET2XL: case PAM_PROP_GRID_ORDER2XL: case PAM_PROP_GRID_SPAN: case PAM_PROP_GRID_SPAN_SM:
    case PAM_PROP_GRID_SPAN_MD: case PAM_PROP_GRID_SPAN_LG: case PAM_PROP_GRID_SPAN_XL: case PAM_PROP_GRID_OFFSET:
    case PAM_PROP_GRID_OFFSET_SM: case PAM_PROP_GRID_OFFSET_MD: case PAM_PROP_GRID_OFFSET_LG:
    case PAM_PROP_GRID_OFFSET_XL: case PAM_PROP_GRID_ORDER: case PAM_PROP_GRID_ORDER_SM: case PAM_PROP_GRID_ORDER_MD:
    case PAM_PROP_GRID_ORDER_LG: case PAM_PROP_GRID_ORDER_XL: case PAM_PROP_GRID_COLUMN_GAP:
    case PAM_PROP_GRID_ROW_GAP: case PAM_PROP_FLEX_BASIS: case PAM_PROP_FLEX_BASIS_PERCENT:
    case PAM_PROP_FLEX_BASIS_CONTENT: case PAM_PROP_ALIGN_CONTENT: case PAM_PROP_MARGIN_TOP_AUTO:
    case PAM_PROP_MARGIN_RIGHT_AUTO: case PAM_PROP_MARGIN_BOTTOM_AUTO: case PAM_PROP_MIN_WIDTH_PERCENT:
    case PAM_PROP_MIN_HEIGHT_PERCENT: case PAM_PROP_FONT_FEATURE_SETTINGS: case PAM_PROP_TEXT_SPANS:
    case PAM_PROP_INCLUDE_FONT_PADDING: case PAM_PROP_BORDER_WIDTH: case PAM_PROP_BORDER_LEFT_WIDTH:
    case PAM_PROP_BORDER_TOP_WIDTH: case PAM_PROP_BORDER_RIGHT_WIDTH: case PAM_PROP_BORDER_BOTTOM_WIDTH:
    case PAM_PROP_TEXT_BREAK_STRATEGY: case PAM_PROP_TEXT_HYPHENATION_FREQUENCY:
#if PAM_ENGINE_DESKTOP
    case PAM_PROP_SCROLLBAR_GUTTER: case PAM_PROP_SCROLLBAR_WIDTH: case PAM_PROP_SCROLLBAR_THICKNESS:
    case PAM_PROP_GRID_TRACKS: case PAM_PROP_TEXT_SPAN_BOXES:
#endif
        return true;
    default:
        return false;
    }
}

static bool affects_resolved_layout(const pam_node *node, uint16_t key) {
    if (!affects_layout(key)) {
        return false;
    }
    bool fixed_text_box = node->kind == PAM_KIND_TEXT && pam_node_get(node, PAM_PROP_WIDTH) != NULL &&
                          pam_node_get(node, PAM_PROP_HEIGHT) != NULL;
    if (fixed_text_box) {
        switch (key) {
        case PAM_PROP_TEXT: case PAM_PROP_FONT_SIZE: case PAM_PROP_FONT_WEIGHT: case PAM_PROP_NUMBER_OF_LINES:
        case PAM_PROP_LETTER_SPACING: case PAM_PROP_LINE_HEIGHT: case PAM_PROP_TEXT_TRANSFORM:
        case PAM_PROP_FONT_STYLE: case PAM_PROP_FONT_FAMILY: case PAM_PROP_TEXT_ALLOW_FONT_SCALING:
        case PAM_PROP_TEXT_MAX_FONT_SIZE_MULTIPLIER: case PAM_PROP_TEXT_ADJUSTS_FONT_SIZE_TO_FIT:
        case PAM_PROP_TEXT_MINIMUM_FONT_SCALE: case PAM_PROP_TEXT_SPANS: case PAM_PROP_INCLUDE_FONT_PADDING:
#if PAM_ENGINE_DESKTOP
        case PAM_PROP_TEXT_SPAN_BOXES:
#endif
            return false;
        default: break;
        }
    }
    return true;
}

/* ---- commits ----------------------------------------------------------------- */

static bool commit_tree(engine *e, const uint8_t *frame, size_t length, pam_bytes *output, engine_error *error) {
    uint64_t started = now_nanos();
    pam_tree next;
    pam_protocol_error protocol;
    if (!pam_tree_decode(&next, frame, length, &protocol)) {
        return fail_protocol(error, &protocol);
    }
    performance_record(&e->performance, STAGE_DECODE, now_nanos() - started);

    started = now_nanos();
    layout_scopes scopes;
    scopes_enter(e, &scopes);
    const pam_text_metrics *metrics = pam_font_metrics_measure_tree(e->font_metrics, &next);
    pam_u64_map next_layouts;
    pam_u64_map_init(&next_layouts);
    pam_layout_error layout_error;
    bool laid_out = pam_layout_calculate(&next, e->viewport_width, e->viewport_height, e->text_scale, metrics,
                                         &next_layouts, &layout_error);
    scopes_exit(e, &scopes, laid_out);
    if (!laid_out) {
        pam_u64_map_free(&next_layouts);
        pam_tree_free(&next);
        return fail_layout(error, &layout_error);
    }
    performance_record(&e->performance, STAGE_LAYOUT, now_nanos() - started);

    mutation_list list = {0};
    pam_children next_children;
    if (!pam_children_build(&next_children, &next)) {
        list.failed = true;
    } else {
        started = now_nanos();
        if (!e->has_current) {
            push(&list, PAM_MUTATION_SET_ROOT, next.root);
            append_creates(&next, &next_children, next.root, &list);
        } else {
            diff(&e->current, &next, &next_children, &list);
        }
        performance_record(&e->performance, STAGE_RECONCILE, now_nanos() - started);
        pam_children_free(&next_children);
    }
    if (!push_changed_layouts(e, &next_layouts, &list)) {
        list.failed = true;
    }
    if (list.failed) {
        free(list.items);
        pam_u64_map_free(&next_layouts);
        pam_tree_free(&next);
        return fail(error, ENGINE_OUT_OF_MEMORY, 0, 0);
    }
    count_mutations(e, &list);
    e->commits = saturating_add(e->commits, 1);
    e->full_commits = saturating_add(e->full_commits, 1);
    /* The mutations borrow nodes of `next`: it becomes current first. */
    pam_tree_free(&e->current);
    e->current = next;
    e->has_current = true;
    pam_u64_map_swap(&e->layouts, &next_layouts);
    full_layout_done(e);
    pam_u64_map_free(&next_layouts);
    bool ok = encode_mutations(e, output, &list, error);
    free(list.items);
    return ok;
}

typedef struct rollback_entry {
    pam_node *node;
    uint16_t key;
    bool had_previous;
    pam_value previous;
} rollback_entry;

static void rollback_property_updates(rollback_entry *entries, size_t count) {
    for (size_t i = count; i-- > 0;) {
        pam_value replaced;
        bool had;
        if (pam_node_put(entries[i].node, entries[i].key, entries[i].had_previous ? &entries[i].previous : NULL,
                         &replaced, &had) &&
            had) {
            pam_value_release(&replaced);
        }
    }
}

static void release_rollback(rollback_entry *entries, size_t count) {
    for (size_t i = 0; i < count; i++) {
        if (entries[i].had_previous) {
            pam_value_release(&entries[i].previous);
        }
    }
    free(entries);
}

static int compare_u64_values(const void *left, const void *right) {
    uint64_t a = *(const uint64_t *)left, b = *(const uint64_t *)right;
    return a < b ? -1 : a > b ? 1 : 0;
}

static bool commit_structural_patch(engine *e, const pam_patch *patch, pam_bytes *output, engine_error *error);

static bool commit_patch(engine *e, const uint8_t *frame, size_t length, pam_bytes *output, engine_error *error) {
    uint64_t started = now_nanos();
    pam_patch patch;
    pam_protocol_error protocol;
    if (!pam_patch_decode(&patch, frame, length, &protocol)) {
        return fail_protocol(error, &protocol);
    }
    performance_record(&e->performance, STAGE_DECODE, now_nanos() - started);
    if (!pam_patch_is_property_only(&patch)) {
        bool ok = commit_structural_patch(e, &patch, output, error);
        pam_patch_free(&patch);
        return ok;
    }
    if (!e->has_current) {
        pam_patch_free(&patch);
        return fail(error, ENGINE_PATCH_WITHOUT_TREE, 0, 0);
    }
    for (size_t i = 0; i < patch.count; i++) {
        if (pam_tree_get(&e->current, patch.operations[i].id) == NULL) {
            uint64_t id = patch.operations[i].id;
            pam_patch_free(&patch);
            return fail(error, ENGINE_UNKNOWN_PATCH_NODE, id, 0);
        }
    }

    mutation_list list = {0};
    rollback_entry *rollback = malloc(sizeof(rollback_entry) * (patch.count ? patch.count : 1));
    uint64_t *dirty = malloc(sizeof(uint64_t) * (patch.count ? patch.count : 1));
    size_t rollback_count = 0, dirty_count = 0;
    bool layout_dirty = false;
    bool ok = rollback != NULL && dirty != NULL;
    for (size_t i = 0; ok && i < patch.count; i++) {
        const pam_patch_operation *op = &patch.operations[i];
        pam_node *node = pam_tree_get(&e->current, op->id);
        rollback_entry entry = {.node = node, .key = op->key};
        if (!pam_node_put(node, op->key, op->has_value ? &op->value : NULL, &entry.previous, &entry.had_previous)) {
            ok = false;
            break;
        }
        bool same = op->has_value ? (entry.had_previous && pam_value_equal(&entry.previous, &op->value))
                                  : !entry.had_previous;
        if (same) {
            if (entry.had_previous) {
                pam_value_release(&entry.previous);
            }
            continue;
        }
        if (affects_resolved_layout(node, op->key)) {
            layout_dirty = true;
            bool known = false;
            for (size_t k = 0; k < dirty_count; k++) {
                known |= dirty[k] == op->id;
            }
            if (!known) {
                dirty[dirty_count++] = op->id;
            }
        }
        rollback[rollback_count++] = entry;
        push_update(&list, op->id, op->key, op->has_value ? &op->value : NULL);
    }
    if (!ok || list.failed) {
        if (rollback != NULL) {
            rollback_property_updates(rollback, rollback_count);
            release_rollback(rollback, rollback_count);
        }
        free(dirty);
        free(list.items);
        pam_patch_free(&patch);
        return fail(error, ENGINE_OUT_OF_MEMORY, 0, 0);
    }

    pam_u64_map calculated;
    pam_u64_map_init(&calculated);
    if (layout_dirty) {
        started = now_nanos();
        qsort(dirty, dirty_count, sizeof(uint64_t), compare_u64_values);
        layout_scopes scopes;
        scopes_enter(e, &scopes);
        const pam_text_metrics *metrics =
            pam_font_metrics_measure_nodes(e->font_metrics, &e->current, dirty, dirty_count);
        size_t visited = 0;
        pam_layout_error layout_error;
        bool laid_out = pam_layout_calculate_incremental(&e->current, e->viewport_width, e->viewport_height,
                                                         e->text_scale, metrics, &e->layouts, dirty, dirty_count,
                                                         &calculated, &visited, &layout_error);
        scopes_exit(e, &scopes, true); /* finish() runs before the result is checked */
        if (!laid_out) {
            rollback_property_updates(rollback, rollback_count);
            release_rollback(rollback, rollback_count);
            free(dirty);
            free(list.items);
            pam_u64_map_free(&calculated);
            pam_patch_free(&patch);
            return fail_layout(error, &layout_error);
        }
        performance_record(&e->performance, STAGE_LAYOUT, now_nanos() - started);
        if (!push_changed_layouts(e, &calculated, &list)) {
            list.failed = true;
        }
    }
    free(dirty);

    if (!encode_mutations(e, output, &list, error)) {
        rollback_property_updates(rollback, rollback_count);
        release_rollback(rollback, rollback_count);
        free(list.items);
        pam_u64_map_free(&calculated);
        pam_patch_free(&patch);
        return false;
    }
    if (layout_dirty) {
        pam_u64_map_swap(&e->layouts, &calculated);
    }
    pam_u64_map_free(&calculated);
    e->updated = saturating_add(e->updated, rollback_count);
    e->commits = saturating_add(e->commits, 1);
    e->patch_commits = saturating_add(e->patch_commits, 1);
    release_rollback(rollback, rollback_count);
    free(list.items);
    pam_patch_free(&patch);
    return true;
}

/* The nodes a structural patch touched (desktop lib.rs; the mobile profile
 * too, #702): `dirty` (and their ancestors) are laid out again, `touched`
 * measured again; `full` when the engine has no layout yet or the root
 * changed. Everything else keeps its layout and text measurement, which is
 * what a full layout would compute again for it. */
typedef struct structural_dirty {
    uint64_t *dirty;
    size_t dirty_count;
    uint64_t *touched;
    size_t touched_count;
    bool full;
} structural_dirty;

static bool commit_structural_patch_with(engine *e, const pam_patch *patch, pam_bytes *output, engine_error *error,
                                         structural_dirty *d);

static bool commit_structural_patch(engine *e, const pam_patch *patch, pam_bytes *output, engine_error *error) {
    structural_dirty d = {malloc(sizeof(uint64_t) * (3 * patch->count + 1)), 0,
                          malloc(sizeof(uint64_t) * (patch->count + 1)), 0,
                          e->layouts.count == 0 || e->layout_inputs_changed ||
                              e->laid_out_switch_key != pam_layout_host_switch_key()};
    if (d.dirty == NULL || d.touched == NULL) {
        free(d.dirty);
        free(d.touched);
        return fail(error, ENGINE_OUT_OF_MEMORY, 0, 0);
    }
    bool ok = commit_structural_patch_with(e, patch, output, error, &d);
    free(d.dirty);
    free(d.touched);
    return ok;
}

/* dirty.retain(|id| next.nodes.contains_key(id)) as a sorted set. */
static void retain_existing(structural_dirty *d, const pam_tree *next) {
    size_t kept = 0;
    for (size_t i = 0; i < d->dirty_count; i++) {
        if (pam_tree_get(next, d->dirty[i]) != NULL) {
            d->dirty[kept++] = d->dirty[i];
        }
    }
    qsort(d->dirty, kept, sizeof(uint64_t), compare_u64_values);
    size_t unique = 0;
    for (size_t i = 0; i < kept; i++) {
        if (unique == 0 || d->dirty[unique - 1] != d->dirty[i]) {
            d->dirty[unique++] = d->dirty[i];
        }
    }
    d->dirty_count = unique;
}

/* layouts.retain(|id, _| next.nodes.contains_key(id)) */
static bool retain_layouts_of(pam_u64_map *layouts, const pam_tree *next) {
    size_t count = 0;
    uint64_t *keys = pam_u64_map_sorted_keys(layouts, &count);
    if (keys == NULL && count > 0) {
        return false;
    }
    for (size_t i = 0; i < count; i++) {
        if (pam_tree_get(next, keys[i]) == NULL) {
            pam_u64_map_remove(layouts, keys[i]);
        }
    }
    free(keys);
    return true;
}

static bool commit_structural_patch_with(engine *e, const pam_patch *patch, pam_bytes *output, engine_error *error,
                                         structural_dirty *d) {
    if (!e->has_current) {
        return fail(error, ENGINE_PATCH_WITHOUT_TREE, 0, 0);
    }
    uint64_t started = now_nanos();
    pam_tree next;
    if (!pam_tree_clone(&next, &e->current)) {
        return fail(error, ENGINE_OUT_OF_MEMORY, 0, 0);
    }
    pam_protocol_error protocol;
    for (size_t i = 0; i < patch->count; i++) {
        const pam_patch_operation *op = &patch->operations[i];
        switch (op->kind) {
        case PAM_PATCH_CREATE:
            d->dirty[d->dirty_count++] = op->node.id;
            d->dirty[d->dirty_count++] = op->node.parent;
            d->touched[d->touched_count++] = op->node.id;
            break;
        case PAM_PATCH_REMOVE: {
            const pam_node *removed = pam_tree_get(&next, op->id);
            if (removed != NULL) {
                d->dirty[d->dirty_count++] = removed->parent;
                d->touched[d->touched_count++] = op->id;
            }
            break;
        }
        case PAM_PATCH_UPDATE:
            if (pam_tree_get(&next, op->id) != NULL) {
                d->dirty[d->dirty_count++] = op->id;
                d->touched[d->touched_count++] = op->id;
            }
            break;
        case PAM_PATCH_MOVE: {
            const pam_node *moved = pam_tree_get(&next, op->id);
            if (moved != NULL) {
                d->dirty[d->dirty_count++] = moved->parent;
                d->dirty[d->dirty_count++] = op->id;
                d->dirty[d->dirty_count++] = op->parent;
            }
            break;
        }
        case PAM_PATCH_SET_ROOT: d->full = true; break;
        default: break;
        }
        switch (op->kind) {
        case PAM_PATCH_CREATE:
            if (op->node.id == 0 || !pam_tree_insert(&next, &op->node, &protocol)) {
                bool oom = op->node.id != 0 && protocol.code == PAM_ERR_OUT_OF_MEMORY;
                pam_tree_free(&next);
                if (oom) {
                    return fail(error, ENGINE_OUT_OF_MEMORY, 0, 0);
                }
                pam_protocol_error duplicate = {.code = PAM_ERR_DUPLICATE_NODE, .a = op->node.id};
                return fail_protocol(error, &duplicate);
            }
            break;
        case PAM_PATCH_REMOVE:
            if (!pam_tree_remove(&next, op->id)) {
                pam_tree_free(&next);
                return fail(error, ENGINE_UNKNOWN_PATCH_NODE, op->id, 0);
            }
            break;
        case PAM_PATCH_UPDATE: {
            pam_node *node = pam_tree_get(&next, op->id);
            if (node == NULL) {
                pam_tree_free(&next);
                return fail(error, ENGINE_UNKNOWN_PATCH_NODE, op->id, 0);
            }
            pam_value previous;
            bool had;
            if (!pam_node_put(node, op->key, op->has_value ? &op->value : NULL, &previous, &had)) {
                pam_tree_free(&next);
                return fail(error, ENGINE_OUT_OF_MEMORY, 0, 0);
            }
            if (had) {
                pam_value_release(&previous);
            }
            break;
        }
        case PAM_PATCH_MOVE: {
            pam_node *node = pam_tree_get(&next, op->id);
            if (node == NULL) {
                pam_tree_free(&next);
                return fail(error, ENGINE_UNKNOWN_PATCH_NODE, op->id, 0);
            }
            node->parent = op->parent;
            node->index = op->index;
            break;
        }
        case PAM_PATCH_SET_ROOT: next.root = op->id; break;
        default: break;
        }
    }
    if (!pam_tree_finish(&next)) {
        pam_tree_free(&next);
        return fail(error, ENGINE_OUT_OF_MEMORY, 0, 0);
    }
    if (!pam_tree_validate(&next, &protocol)) {
        pam_tree_free(&next);
        return fail_protocol(error, &protocol);
    }
    retain_existing(d, &next);
    performance_record(&e->performance, STAGE_RECONCILE, now_nanos() - started);

    started = now_nanos();
    layout_scopes scopes;
    scopes_enter(e, &scopes);
    pam_u64_map next_layouts;
    pam_u64_map_init(&next_layouts);
    pam_layout_error layout_error;
    bool laid_out;
    if (!d->full) {
        /* A structural patch (a row joining a list, a toast) lays out only
         * what it touched. */
        const pam_text_metrics *metrics =
            pam_font_metrics_measure_nodes(e->font_metrics, &next, d->touched, d->touched_count);
        size_t visited = 0;
        laid_out = pam_layout_calculate_incremental(&next, e->viewport_width, e->viewport_height, e->text_scale,
                                                    metrics, &e->layouts, d->dirty, d->dirty_count, &next_layouts,
                                                    &visited, &layout_error);
        if (laid_out && !retain_layouts_of(&next_layouts, &next)) {
            laid_out = false;
            layout_error.code = PAM_LAYOUT_OUT_OF_MEMORY;
        }
    } else {
        const pam_text_metrics *metrics = pam_font_metrics_measure_tree(e->font_metrics, &next);
        laid_out = pam_layout_calculate(&next, e->viewport_width, e->viewport_height, e->text_scale, metrics,
                                        &next_layouts, &layout_error);
    }
    scopes_exit(e, &scopes, laid_out);
    if (!laid_out) {
        pam_u64_map_free(&next_layouts);
        pam_tree_free(&next);
        return fail_layout(error, &layout_error);
    }
    performance_record(&e->performance, STAGE_LAYOUT, now_nanos() - started);

    mutation_list list = {0};
    pam_children next_children;
    if (!pam_children_build(&next_children, &next)) {
        list.failed = true;
    } else {
        diff(&e->current, &next, &next_children, &list);
        pam_children_free(&next_children);
    }
    if (!push_changed_layouts(e, &next_layouts, &list)) {
        list.failed = true;
    }
    if (list.failed) {
        free(list.items);
        pam_u64_map_free(&next_layouts);
        pam_tree_free(&next);
        return fail(error, ENGINE_OUT_OF_MEMORY, 0, 0);
    }
    count_mutations(e, &list);
    pam_tree_free(&e->current);
    e->current = next;
    pam_u64_map_swap(&e->layouts, &next_layouts);
    if (d->full) {
        full_layout_done(e);
    }
    pam_u64_map_free(&next_layouts);
    e->commits = saturating_add(e->commits, 1);
    e->patch_commits = saturating_add(e->patch_commits, 1);
    bool ok = encode_mutations(e, output, &list, error);
    free(list.items);
    return ok;
}

static bool engine_commit(engine *e, const uint8_t *frame, size_t length, pam_bytes *output, engine_error *error) {
    uint64_t frame_started = now_nanos();
    output->length = 0;
    if (length < 4) {
        pam_protocol_error end = {.code = PAM_ERR_UNEXPECTED_END};
        return fail_protocol(error, &end);
    }
    bool ok;
    if (memcmp(frame, PAM_TREE_MAGIC, 4) == 0) {
        ok = commit_tree(e, frame, length, output, error);
    } else if (memcmp(frame, PAM_PATCH_MAGIC, 4) == 0) {
        ok = commit_patch(e, frame, length, output, error);
    } else {
        pam_protocol_error magic = {.code = PAM_ERR_INVALID_MAGIC};
        return fail_protocol(error, &magic);
    }
    if (!ok) {
        return false;
    }
    e->input_bytes = saturating_add(e->input_bytes, length);
    e->output_bytes = saturating_add(e->output_bytes, output->length);
    e->performance.frames = saturating_add(e->performance.frames, 1);
    if (now_nanos() - frame_started > e->frame_budget_nanos) {
        e->performance.deadline_misses = saturating_add(e->performance.deadline_misses, 1);
    }
    return true;
}

static bool engine_relayout(engine *e, float width, float height, float text_scale, pam_bytes *output,
                            engine_error *error) {
    output->length = 0;
    if (!engine_set_viewport(e, width, height, error) || !engine_set_text_scale(e, text_scale, error)) {
        return false;
    }
    if (!e->has_current) {
        return true;
    }
    uint64_t started = now_nanos();
    layout_scopes scopes;
    scopes_enter(e, &scopes);
    const pam_text_metrics *metrics = pam_font_metrics_measure_tree(e->font_metrics, &e->current);
    pam_u64_map next_layouts;
    pam_u64_map_init(&next_layouts);
    pam_layout_error layout_error;
    bool laid_out = pam_layout_calculate(&e->current, e->viewport_width, e->viewport_height, e->text_scale, metrics,
                                         &next_layouts, &layout_error);
    scopes_exit(e, &scopes, laid_out);
    if (!laid_out) {
        pam_u64_map_free(&next_layouts);
        return fail_layout(error, &layout_error);
    }
    performance_record(&e->performance, STAGE_LAYOUT, now_nanos() - started);
    mutation_list list = {0};
    if (!push_changed_layouts(e, &next_layouts, &list)) {
        list.failed = true;
    }
    pam_u64_map_swap(&e->layouts, &next_layouts);
    full_layout_done(e);
    pam_u64_map_free(&next_layouts);
    if (list.count == 0 && !list.failed) {
        free(list.items);
        return true;
    }
    bool ok = encode_mutations(e, output, &list, error);
    free(list.items);
    if (ok) {
        e->output_bytes = saturating_add(e->output_bytes, output->length);
    }
    return ok;
}

static bool engine_remount(engine *e, pam_bytes *output, engine_error *error) {
    output->length = 0;
    if (!e->has_current) {
        return true;
    }
    mutation_list list = {0};
    pam_children children;
    if (!pam_children_build(&children, &e->current)) {
        return fail(error, ENGINE_OUT_OF_MEMORY, 0, 0);
    }
    push(&list, PAM_MUTATION_SET_ROOT, e->current.root);
    append_creates(&e->current, &children, e->current.root, &list);
    pam_children_free(&children);
    size_t count;
    uint64_t *ids = pam_u64_map_sorted_keys(&e->layouts, &count);
    if (ids == NULL && e->layouts.count > 0) {
        list.failed = true;
    }
    for (size_t i = 0; i < count; i++) {
        push_layout(&list, ids[i], pam_u64_map_get(&e->layouts, ids[i])->layout);
    }
    free(ids);
    bool ok = encode_mutations(e, output, &list, error);
    free(list.items);
    return ok;
}

static bool engine_set_native_child_visibility(engine *e, uint64_t owner, uint64_t child, bool visible,
                                               pam_bytes *output, engine_error *error) {
    output->length = 0;
    if (!e->has_current) {
        return fail(error, ENGINE_PATCH_WITHOUT_TREE, 0, 0);
    }
    const pam_node *host = pam_tree_get(&e->current, owner);
    if (host == NULL) {
        return fail(error, ENGINE_UNKNOWN_PATCH_NODE, owner, 0);
    }
    const pam_node *node = pam_tree_get(&e->current, child);
    if (node == NULL) {
        return fail(error, ENGINE_UNKNOWN_PATCH_NODE, child, 0);
    }
    if (host->kind != PAM_KIND_CUSTOM_VIEW || node->parent != owner) {
        return fail(error, ENGINE_INVALID_NATIVE_CHILD, owner, child);
    }
    pam_patch_operation op;
    memset(&op, 0, sizeof(op));
    op.kind = PAM_PATCH_UPDATE;
    op.id = child;
    op.key = PAM_PROP_VISIBLE;
    op.has_value = 1;
    op.value.tag = PAM_VALUE_BOOLEAN;
    op.value.boolean = visible;
    pam_patch patch = {.operations = &op, .count = 1};
    pam_bytes frame = {0};
    pam_protocol_error protocol;
    if (!pam_patch_encode(&patch, &frame, &protocol)) {
        pam_bytes_free(&frame);
        return fail_protocol(error, &protocol);
    }
    bool ok = engine_commit(e, frame.data, frame.length, output, error);
    pam_bytes_free(&frame);
    return ok;
}

/* ---- output buffer pool (ffi.rs) --------------------------------------------- */

#define MAX_POOLED_BUFFERS 8
#define MAX_POOLED_CAPACITY ((size_t)4 * 1024 * 1024)

static pam_lock pool_lock = PAM_LOCK_INIT;
static pam_bytes pool[MAX_POOLED_BUFFERS];
static size_t pool_count = 0;
static _Atomic uint64_t buffer_reuses = 0;
static _Atomic uint64_t reused_buffer_bytes = 0;

typedef struct lease {
    pam_bytes bytes;
} lease;

static pam_bytes acquire_buffer(void) {
    pam_bytes buffer = {0};
    pam_lock_acquire(&pool_lock);
    if (pool_count > 0) {
        buffer = pool[--pool_count];
    }
    pam_lock_release(&pool_lock);
    if (buffer.capacity > 0) {
        atomic_fetch_add_explicit(&buffer_reuses, 1, memory_order_relaxed);
        atomic_fetch_add_explicit(&reused_buffer_bytes, buffer.capacity, memory_order_relaxed);
    }
    buffer.length = 0;
    return buffer;
}

static void recycle_buffer(pam_bytes buffer) {
    if (buffer.capacity == 0 || buffer.capacity > MAX_POOLED_CAPACITY) {
        pam_bytes_free(&buffer);
        return;
    }
    buffer.length = 0;
    pam_lock_acquire(&pool_lock);
    if (pool_count < MAX_POOLED_BUFFERS) {
        pool[pool_count++] = buffer;
        buffer.data = NULL;
    }
    pam_lock_release(&pool_lock);
    pam_bytes_free(&buffer);
}

static PamNativeBuffer lease_buffer(pam_bytes buffer) {
    PamNativeBuffer result = {NULL, 0, 0};
    if (buffer.length == 0) {
        recycle_buffer(buffer);
        return result;
    }
    lease *owner = malloc(sizeof(lease));
    if (owner == NULL) {
        pam_bytes_free(&buffer);
        return result;
    }
    owner->bytes = buffer;
    result.data = buffer.data;
    result.length = buffer.length;
    result.lease = (uint64_t)(uintptr_t)owner;
    return result;
}

void pam_native_buffer_free(PamNativeBuffer buffer) {
    if (buffer.lease == 0) {
        return;
    }
    lease *owner = (lease *)(uintptr_t)buffer.lease;
    pam_bytes bytes = owner->bytes;
    free(owner);
    if (bytes.data != buffer.data || bytes.length != buffer.length) {
        pam_bytes_free(&bytes);
        return;
    }
    recycle_buffer(bytes);
}

/* ---- exported ABI (ffi.rs) ---------------------------------------------------- */

static void reset(PamNativeBuffer *output) {
    output->data = NULL;
    output->length = 0;
    output->lease = 0;
}

PamNativeEngineHandle *pam_native_engine_new(void) {
    PamNativeEngineHandle *handle = calloc(1, sizeof(PamNativeEngineHandle));
    if (handle == NULL) {
        return NULL;
    }
    if (!engine_init(&handle->engine)) {
        engine_destroy(&handle->engine);
        free(handle);
        return NULL;
    }
    return handle;
}

void pam_native_engine_free(PamNativeEngineHandle *handle) {
    if (handle == NULL) {
        return;
    }
    engine_destroy(&handle->engine);
    free(handle->last_error);
    free(handle);
}

PamStatus pam_native_engine_set_asset_root(PamNativeEngineHandle *handle, const uint8_t *data, size_t length) {
    if (handle == NULL || data == NULL || length == 0) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    /* The path must be UTF-8 (Rust `str::from_utf8`). */
    size_t i = 0;
    while (i < length) {
        uint8_t c = data[i];
        size_t need = c < 0x80 ? 0 : (c >= 0xC2 && c <= 0xDF) ? 1 : (c >= 0xE0 && c <= 0xEF) ? 2
                                                              : (c >= 0xF0 && c <= 0xF4) ? 3 : 99;
        if (need == 99 || length - i - 1 < need) {
            return PAM_STATUS_INVALID_ARGUMENT;
        }
        uint8_t lo = 0x80, hi = 0xBF;
        if (c == 0xE0) lo = 0xA0;
        if (c == 0xED) hi = 0x9F;
        if (c == 0xF0) lo = 0x90;
        if (c == 0xF4) hi = 0x8F;
        if (need > 0 && (data[i + 1] < lo || data[i + 1] > hi)) {
            return PAM_STATUS_INVALID_ARGUMENT;
        }
        for (size_t k = 2; k <= need; k++) {
            if ((data[i + k] & 0xC0) != 0x80) {
                return PAM_STATUS_INVALID_ARGUMENT;
            }
        }
        i += need + 1;
    }
    if (!pam_font_metrics_set_asset_root(handle->engine.font_metrics, (const char *)data, length)) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    handle->engine.layout_inputs_changed = true;
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_set_text_measurer(PamNativeEngineHandle *handle, PamTextMeasureCallback callback,
                                              void *context) {
    if (handle == NULL) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    pam_host_text_measurer *measurer = NULL;
    if (callback != NULL) {
        measurer = pam_host_text_measurer_new(callback, context);
        if (measurer == NULL) {
            return PAM_STATUS_INVALID_ARGUMENT;
        }
    }
    if (handle->engine.text_measurer != NULL) {
        pam_host_text_measurer_free(handle->engine.text_measurer);
    }
    handle->engine.text_measurer = measurer;
    handle->engine.layout_inputs_changed = true;
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_set_safe_area_insets(PamNativeEngineHandle *handle, float left, float top, float right,
                                                 float bottom) {
    if (handle == NULL) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    float values[4] = {left, top, right, bottom};
    for (int i = 0; i < 4; i++) {
        if (!pam_finitef(values[i]) || values[i] < 0.0f) {
            return PAM_STATUS_INVALID_ARGUMENT;
        }
    }
    handle->engine.layout_inputs_changed |=
        !handle->engine.has_safe_area || memcmp(handle->engine.safe_area, values, sizeof(values)) != 0;
    memcpy(handle->engine.safe_area, values, sizeof(values));
    handle->engine.has_safe_area = true;
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_set_surface_policy(PamNativeEngineHandle *handle, uint32_t policy, uint8_t *changed) {
    if (handle == NULL || policy > PAM_SURFACE_EDGE_TO_EDGE_WINDOWS) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    bool value = handle->engine.surface_policy != policy;
    handle->engine.surface_policy = policy;
    handle->engine.layout_inputs_changed |= value;
    if (changed != NULL) {
        *changed = value ? 1 : 0;
    }
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_set_keyboard_inset(PamNativeEngineHandle *handle, float bottom, uint8_t *changed) {
    if (handle == NULL || !pam_finitef(bottom) || bottom < 0.0f) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    bool value = fabsf(handle->engine.keyboard_inset - bottom) > FLT_EPSILON;
    handle->engine.layout_inputs_changed |= handle->engine.keyboard_inset != bottom;
    handle->engine.keyboard_inset = bottom;
    if (changed != NULL) {
        *changed = value ? 1 : 0;
    }
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_set_surface_keyboard_inset(PamNativeEngineHandle *handle, uint64_t surface, float bottom,
                                                       uint8_t *changed) {
    if (handle == NULL || !pam_finitef(bottom) || bottom < 0.0f) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    engine *e = &handle->engine;
    const pam_map_value *current = pam_u64_map_get(&e->surface_keyboard_insets, surface);
    float previous = current != NULL ? current->f : 0.0f;
    if (bottom > 0.0f) {
        pam_map_value value = {.f = bottom};
        if (!pam_u64_map_put(&e->surface_keyboard_insets, surface, value)) {
            return PAM_STATUS_INVALID_ARGUMENT;
        }
    } else {
        pam_u64_map_remove(&e->surface_keyboard_insets, surface);
    }
    e->layout_inputs_changed |= previous != bottom;
    bool value = false;
    if (fabsf(previous - bottom) > FLT_EPSILON) {
        value = e->has_current && pam_layout_surface_avoids_keyboard(&e->current, surface, e->surface_policy);
    }
    if (changed != NULL) {
        *changed = value ? 1 : 0;
    }
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_set_viewport(PamNativeEngineHandle *handle, float width, float height) {
    engine_error error;
    if (handle == NULL || !engine_set_viewport(&handle->engine, width, height, &error)) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_set_refresh_rate(PamNativeEngineHandle *handle, double refresh_rate_hz) {
    if (handle == NULL || !(refresh_rate_hz - refresh_rate_hz == 0.0) || refresh_rate_hz <= 0.0) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    handle->engine.frame_budget_nanos = refresh_budget_nanos(refresh_rate_hz);
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_set_switch_size(float width, float height) {
    pam_layout_set_host_switch_size(width, height);
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_set_text_scale(PamNativeEngineHandle *handle, float text_scale) {
    engine_error error;
    if (handle == NULL || !engine_set_text_scale(&handle->engine, text_scale, &error)) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    return PAM_STATUS_SUCCESS;
}

static PamStatus relayout(PamNativeEngineHandle *handle, float width, float height, float text_scale,
                          PamNativeBuffer *output) {
    pam_bytes batch = acquire_buffer();
    engine_error error;
    if (!engine_relayout(&handle->engine, width, height, text_scale, &batch, &error)) {
        pam_bytes_free(&batch);
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    *output = lease_buffer(batch);
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_relayout(PamNativeEngineHandle *handle, float width, float height,
                                     PamNativeBuffer *output) {
    if (handle == NULL || output == NULL) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    reset(output);
    return relayout(handle, width, height, handle->engine.text_scale, output);
}

PamStatus pam_native_engine_relayout_with_metrics(PamNativeEngineHandle *handle, float width, float height,
                                                  float text_scale, PamNativeBuffer *output) {
    if (handle == NULL || output == NULL) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    reset(output);
    return relayout(handle, width, height, text_scale, output);
}

PamStatus pam_native_engine_set_native_child_visibility(PamNativeEngineHandle *handle, uint64_t owner, uint64_t child,
                                                        uint8_t visible, PamNativeBuffer *output) {
    if (output == NULL) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    reset(output);
    if (handle == NULL || visible > 1) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    /* Rust builds a fresh Vec here (not a pooled one). */
    pam_bytes batch = {0};
    engine_error error;
    if (!engine_set_native_child_visibility(&handle->engine, owner, child, visible == 1, &batch, &error)) {
        pam_bytes_free(&batch);
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    *output = lease_buffer(batch);
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_remount(PamNativeEngineHandle *handle, PamNativeBuffer *output) {
    if (handle == NULL || output == NULL) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    reset(output);
    pam_bytes batch = acquire_buffer();
    engine_error error;
    if (!engine_remount(&handle->engine, &batch, &error)) {
        pam_bytes_free(&batch);
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    *output = lease_buffer(batch);
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_invalidate_text_measurements(PamNativeEngineHandle *handle) {
    if (handle == NULL) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    if (handle->engine.text_measurer != NULL) {
        pam_host_text_measurer_clear(handle->engine.text_measurer);
    }
    handle->engine.layout_inputs_changed = true;
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_commit(PamNativeEngineHandle *handle, const uint8_t *input, size_t input_length,
                                   PamNativeBuffer *output) {
    if (handle == NULL || output == NULL) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    reset(output);
    if (input == NULL || input_length == 0) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    pam_bytes batch = acquire_buffer();
    engine_error error;
    if (!engine_commit(&handle->engine, input, input_length, &batch, &error)) {
        pam_bytes_free(&batch);
        char detail[512];
        int n = engine_error_debug(&error, detail, sizeof(detail));
        if (n < 0) {
            n = 0;
        } else if ((size_t)n >= sizeof(detail)) {
            n = (int)sizeof(detail) - 1;
        }
        fprintf(stderr, PAM_PRODUCT_NAME " rejected render frame: %.*s\n", n, detail);
        char *copy = malloc((size_t)n + 1);
        free(handle->last_error);
        handle->last_error = copy;
        handle->last_error_length = 0;
        if (copy != NULL) {
            memcpy(copy, detail, (size_t)n);
            copy[n] = '\0';
            handle->last_error_length = (size_t)n;
        }
        return PAM_STATUS_INVALID_FRAME;
    }
    free(handle->last_error);
    handle->last_error = NULL;
    handle->last_error_length = 0;
    *output = lease_buffer(batch);
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_last_error(const PamNativeEngineHandle *handle, PamNativeBuffer *output) {
    if (handle == NULL || output == NULL) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    reset(output);
    if (handle->last_error != NULL) {
        /* Rust leases `error.as_bytes().to_vec()`: a fresh, exact-size copy. */
        pam_bytes copy = {0};
        if (handle->last_error_length > 0) {
            if (!pam_bytes_reserve(&copy, handle->last_error_length)) {
                return PAM_STATUS_SUCCESS;
            }
            memcpy(copy.data, handle->last_error, handle->last_error_length);
            copy.length = handle->last_error_length;
        }
        *output = lease_buffer(copy);
    }
    return PAM_STATUS_SUCCESS;
}

PamStatus pam_native_engine_stats(const PamNativeEngineHandle *handle, PamNativeStats *output) {
    if (handle == NULL || output == NULL) {
        return PAM_STATUS_INVALID_ARGUMENT;
    }
    const engine *e = &handle->engine;
    memset(output, 0, sizeof(*output));
    output->commits = e->commits;
    output->nodes = e->has_current ? e->current.count : 0;
    output->created = e->created;
    output->removed = e->removed;
    output->updated = e->updated;
    output->retained_bytes = e->has_current ? estimated_tree_bytes(&e->current) : 0;
    output->full_commits = e->full_commits;
    output->patch_commits = e->patch_commits;
    output->input_bytes = e->input_bytes;
    output->output_bytes = e->output_bytes;
    output->decode_p95_micros = percentile_micros(&e->performance.stages[STAGE_DECODE], 95);
    output->reconcile_p95_micros = percentile_micros(&e->performance.stages[STAGE_RECONCILE], 95);
    output->layout_p95_micros = percentile_micros(&e->performance.stages[STAGE_LAYOUT], 95);
    output->encode_p95_micros = percentile_micros(&e->performance.stages[STAGE_ENCODE], 95);
    output->coalesced_commands = e->performance.coalesced_commands;
    output->buffer_reuses = atomic_load_explicit(&buffer_reuses, memory_order_relaxed);
    output->reused_buffer_bytes = atomic_load_explicit(&reused_buffer_bytes, memory_order_relaxed);
    output->measured_frames = e->performance.frames;
    output->deadline_misses = e->performance.deadline_misses;
    return PAM_STATUS_SUCCESS;
}

/* ---- tooling: safe-area lint --------------------------------------------------------------- */

/* crates/pam-native-cli safe_area_lint::lint on this engine (Engine::new,
 * set_automatic_safe_area, set_viewport, set_surface_policy,
 * set_safe_area_insets, commit each frame, safe_area_violations). Used by
 * engine/tools/pam_native_layout.c, not part of the host ABI. */
bool pam_engine_lint_safe_area(const uint8_t *const *frames, const size_t *lengths, size_t frame_count, float width,
                               float height, uint32_t policy, const float insets[4], bool automatic,
                               pam_safe_area_lint_result *result) {
    memset(result, 0, sizeof(*result));
    engine e;
    if (!engine_init(&e)) {
        result->stage = PAM_SAFE_AREA_LINT_FAILED;
        snprintf(result->error, sizeof(result->error), "OutOfMemory");
        return false;
    }
    e.automatic_safe_area = automatic;
    engine_error error;
    bool ok = engine_set_viewport(&e, width, height, &error);
    if (!ok) {
        result->stage = PAM_SAFE_AREA_LINT_VIEWPORT;
    } else {
        e.surface_policy = policy;
        for (int i = 0; i < 4; i++) {
            if (!pam_finitef(insets[i]) || insets[i] < 0.0f) {
                ok = fail(&error, ENGINE_INVALID_VIEWPORT, 0, 0);
                result->stage = PAM_SAFE_AREA_LINT_INSETS;
                break;
            }
        }
    }
    if (ok) {
        memcpy(e.safe_area, insets, sizeof(e.safe_area));
        e.has_safe_area = true;
        pam_bytes output = {0};
        for (size_t i = 0; ok && i < frame_count; i++) {
            ok = engine_commit(&e, frames[i], lengths[i], &output, &error);
            if (!ok) {
                result->stage = PAM_SAFE_AREA_LINT_FRAME;
            }
        }
        pam_bytes_free(&output);
    }
    if (!ok) {
        engine_error_debug(&error, result->error, sizeof(result->error));
        engine_destroy(&e);
        return false;
    }
    if (e.has_current) {
        result->violations = pam_layout_safe_area_violations(&e.current, &e.layouts, e.viewport_width,
                                                             e.viewport_height, e.safe_area, e.surface_policy,
                                                             &result->count);
        result->node_kinds = result->count > 0 ? calloc(result->count, 1) : NULL;
        if (result->count > 0 && (result->violations == NULL || result->node_kinds == NULL)) {
            free(result->violations);
            free(result->node_kinds);
            memset(result, 0, sizeof(*result));
            result->stage = PAM_SAFE_AREA_LINT_FAILED;
            snprintf(result->error, sizeof(result->error), "OutOfMemory");
            engine_destroy(&e);
            return false;
        }
        for (size_t i = 0; i < result->count; i++) {
            const pam_node *node = pam_tree_get(&e.current, result->violations[i].node);
            result->node_kinds[i] = node != NULL ? node->kind : 0;
        }
    }
    engine_destroy(&e);
    return true;
}
