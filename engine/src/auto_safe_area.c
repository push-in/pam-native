/* Automatic safe area: content stays out of the system bars by default
 * (port of auto_safe_area.rs; see the Rust module documentation). */
#include <stdlib.h>
#include <string.h>

#include "layout_internal.h"

#define PRESENTATION_SHEET 3

static _Thread_local pam_u64_map auto_padding_map;
static _Thread_local bool auto_enabled_flag = true;

bool pam_auto_enabled(void) {
    return auto_enabled_flag;
}

void pam_auto_safe_area_scope_enter(pam_auto_safe_area_scope *saved, pam_u64_map *padding, bool enabled) {
    pam_u64_map incoming = *padding;
    pam_u64_map_init(padding);
    if (!enabled) {
        pam_u64_map_free(&incoming);
    }
    saved->previous_padding = auto_padding_map;
    auto_padding_map = incoming;
    saved->previous_enabled = auto_enabled_flag;
    auto_enabled_flag = enabled;
}

void pam_auto_safe_area_scope_finish(pam_auto_safe_area_scope *saved, pam_u64_map *padding) {
    auto_enabled_flag = saved->previous_enabled;
    *padding = auto_padding_map;
    auto_padding_map = saved->previous_padding;
    pam_u64_map_init(&saved->previous_padding);
}

void pam_auto_padding(uint64_t id, float out[4]) {
    const pam_map_value *value = pam_u64_map_get(&auto_padding_map, id);
    if (value == NULL) {
        out[0] = out[1] = out[2] = out[3] = 0.0f;
        return;
    }
    memcpy(out, value->f4, sizeof(float) * 4);
}

bool pam_auto_set_padding(uint64_t id, const float value[4]) {
    if (value[0] <= 0.0f && value[1] <= 0.0f && value[2] <= 0.0f && value[3] <= 0.0f) {
        pam_u64_map_remove(&auto_padding_map, id);
        return true;
    }
    pam_map_value entry;
    memset(&entry, 0, sizeof(entry));
    memcpy(entry.f4, value, sizeof(float) * 4);
    return pam_u64_map_put(&auto_padding_map, id, entry);
}

static bool contains_id(const uint64_t *ids, size_t count, uint64_t id) {
    for (size_t i = 0; i < count; i++) {
        if (ids[i] == id) {
            return true;
        }
    }
    return false;
}

void pam_auto_retain(const uint64_t *containers, size_t count) {
    /* The map holds one entry per surface container: rescan after each
     * removal (removal shifts entries). */
    for (;;) {
        bool removed = false;
        for (uint32_t i = 0; i < auto_padding_map.capacity; i++) {
            if (auto_padding_map.used[i] && !contains_id(containers, count, auto_padding_map.keys[i])) {
                pam_u64_map_remove(&auto_padding_map, auto_padding_map.keys[i]);
                removed = true;
                break;
            }
        }
        if (!removed) {
            return;
        }
    }
}

static bool is_host(const pam_node *node) {
    return node->kind == PAM_KIND_NAVIGATION_HOST || node->kind == PAM_KIND_TAB_HOST;
}

static bool is_scroll(const pam_node *node) {
    return node->kind == PAM_KIND_SCROLL || node->kind == PAM_KIND_VIRTUAL_LIST || node->kind == PAM_KIND_LIST ||
           node->kind == PAM_KIND_SECTION_LIST;
}

static bool horizontal_scroll(const pam_node *node) {
    switch (node->kind) {
    case PAM_KIND_SCROLL: return layout_boolean(node, PAM_PROP_SCROLL_HORIZONTAL);
    case PAM_KIND_VIRTUAL_LIST:
    case PAM_KIND_LIST:
    case PAM_KIND_SECTION_LIST: return layout_boolean(node, PAM_PROP_LIST_HORIZONTAL);
    default: return false;
    }
}

static bool container_kind(const pam_node *node) {
    switch (node->kind) {
    case PAM_KIND_SCREEN:
    case PAM_KIND_COLUMN:
    case PAM_KIND_ROW:
    case PAM_KIND_VIEW:
    case PAM_KIND_KEYBOARD_AVOIDING_VIEW:
    case PAM_KIND_REFRESH_CONTROL:
    case PAM_KIND_IMAGE_BACKGROUND: return true;
    default: return false;
    }
}

/* flow_children(children, id): count and first item. */
static size_t flow_children_first(const pam_children *children, uint64_t id, const pam_node **first) {
    size_t n;
    const pam_node *const *items = layout_children_of(children, id, &n);
    size_t count = 0;
    *first = NULL;
    for (size_t i = 0; i < n; i++) {
        const pam_node *child = items[i];
        if (layout_visible(child) && child->kind != PAM_KIND_MODAL && !layout_out_of_flow(child)) {
            if (count == 0) {
                *first = child;
            }
            count++;
        }
    }
    return count;
}

static bool chain_container(const pam_tree *tree, const pam_children *children, uint64_t start, uint64_t *out) {
    const pam_node *current = pam_tree_get(tree, start);
    if (current == NULL) {
        return false;
    }
    bool has_container = false;
    uint64_t container = 0;
    for (int step = 0; step < 64; step++) {
        if (current->kind == PAM_KIND_SAFE_AREA_VIEW || is_host(current)) {
            return false;
        }
        if (!container_kind(current)) {
            *out = container;
            return has_container;
        }
        has_container = true;
        container = current->id;
        const pam_node *next;
        if (flow_children_first(children, current->id, &next) != 1) {
            *out = container;
            return true;
        }
        if (!container_kind(next) && next->kind != PAM_KIND_SAFE_AREA_VIEW && !is_host(next)) {
            *out = container;
            return true;
        }
        current = next;
    }
    *out = container;
    return has_container;
}

static bool reachable(const pam_tree *tree, const pam_node *node) {
    const pam_node *current = node;
    for (int step = 0; step < 256; step++) {
        if (current->id == tree->root) {
            return true;
        }
        const pam_node *parent = pam_tree_get(tree, current->parent);
        if (parent == NULL || !layout_visible(parent)) {
            return false;
        }
        current = parent;
    }
    return false;
}

static bool push_id(pam_auto_surfaces *surfaces, uint64_t id) {
    if (surfaces->id_count == surfaces->id_capacity) {
        size_t capacity = surfaces->id_capacity == 0 ? 16 : surfaces->id_capacity * 2;
        uint64_t *ids = realloc(surfaces->ids, capacity * sizeof(uint64_t));
        if (ids == NULL) {
            return false;
        }
        surfaces->ids = ids;
        surfaces->id_capacity = capacity;
    }
    surfaces->ids[surfaces->id_count++] = id;
    return true;
}

static bool push_surface(pam_auto_surfaces *surfaces, const pam_auto_surface *surface) {
    if (surfaces->count == surfaces->capacity) {
        size_t capacity = surfaces->capacity == 0 ? 8 : surfaces->capacity * 2;
        pam_auto_surface *items = realloc(surfaces->items, capacity * sizeof(pam_auto_surface));
        if (items == NULL) {
            return false;
        }
        surfaces->items = items;
        surfaces->capacity = capacity;
    }
    surfaces->items[surfaces->count++] = *surface;
    return true;
}

void pam_auto_surfaces_free(pam_auto_surfaces *surfaces) {
    free(surfaces->items);
    free(surfaces->ids);
    memset(surfaces, 0, sizeof(*surfaces));
}

static void set_edges(pam_auto_surface *surface, bool sheet) {
    surface->edges[0] = true;
    surface->edges[1] = !sheet;
    surface->edges[2] = true;
    surface->edges[3] = true;
}

bool pam_auto_surfaces_collect(const pam_tree *tree, const pam_children *children, pam_auto_surfaces *out) {
    memset(out, 0, sizeof(*out));
    pam_auto_surface surface;
    memset(&surface, 0, sizeof(surface));
    surface.kind = PAM_AUTO_SURFACE_ROOT;
    surface.start_offset = out->id_count;
    surface.start_count = 1;
    if (!push_id(out, tree->root)) {
        goto fail;
    }
    surface.has_container = chain_container(tree, children, tree->root, &surface.container);
    set_edges(&surface, false);
    if (!push_surface(out, &surface)) {
        goto fail;
    }
    for (uint32_t i = 0; i < tree->count; i++) {
        const pam_node *node = &tree->nodes[i];
        if (!layout_visible(node) || !reachable(tree, node)) {
            continue;
        }
        if (node->kind == PAM_KIND_MODAL && node->id != tree->root) {
            size_t n;
            const pam_node *const *items = layout_children_of(children, node->id, &n);
            memset(&surface, 0, sizeof(surface));
            surface.kind = PAM_AUTO_SURFACE_MODAL;
            surface.id = node->id;
            surface.start_offset = out->id_count;
            for (size_t c = 0; c < n; c++) {
                if (layout_visible(items[c])) {
                    if (!push_id(out, items[c]->id)) {
                        goto fail;
                    }
                    surface.start_count++;
                }
            }
            surface.has_container = surface.start_count == 1 &&
                                    chain_container(tree, children, out->ids[surface.start_offset], &surface.container);
            int64_t presentation;
            bool sheet = layout_integer(node, PAM_PROP_MODAL_PRESENTATION, &presentation) &&
                         presentation == PRESENTATION_SHEET;
            set_edges(&surface, sheet);
            if (!push_surface(out, &surface)) {
                goto fail;
            }
        } else if (is_host(node)) {
            size_t n;
            const pam_node *const *items = layout_children_of(children, node->id, &n);
            const pam_node *route = NULL;
            for (size_t c = n; c > 0; c--) {
                if (layout_visible(items[c - 1])) {
                    route = items[c - 1];
                    break;
                }
            }
            if (route == NULL) {
                continue;
            }
            memset(&surface, 0, sizeof(surface));
            surface.kind = PAM_AUTO_SURFACE_ROUTE;
            surface.id = node->id;
            surface.route = route->id;
            surface.start_offset = out->id_count;
            surface.start_count = 1;
            if (!push_id(out, route->id)) {
                goto fail;
            }
            surface.has_container = chain_container(tree, children, route->id, &surface.container);
            set_edges(&surface, false);
            if (!push_surface(out, &surface)) {
                goto fail;
            }
        }
    }
    return true;
fail:
    pam_auto_surfaces_free(out);
    return false;
}

static bool push_rect(pam_content_rects *rects, uint64_t id, int kind, pam_layout rect) {
    if (rects->count == rects->capacity) {
        size_t capacity = rects->capacity == 0 ? 32 : rects->capacity * 2;
        pam_content_rect *items = realloc(rects->items, capacity * sizeof(pam_content_rect));
        if (items == NULL) {
            return false;
        }
        rects->items = items;
        rects->capacity = capacity;
    }
    rects->items[rects->count].id = id;
    rects->items[rects->count].kind = kind;
    rects->items[rects->count].rect = rect;
    rects->count++;
    return true;
}

static layout_optf end_padding_of(const pam_node *node) {
    layout_optf value = layout_plain_number(node, PAM_PROP_PADDING_BOTTOM);
    if (!value.some) {
        value = layout_plain_number(node, PAM_PROP_PADDING_VERTICAL);
    }
    if (!value.some) {
        value = layout_plain_number(node, PAM_PROP_PADDING);
    }
    return value;
}

static bool overflowing_scroll_end(const pam_node *node, pam_layout frame, const pam_node *const *node_children,
                                   size_t child_count, const pam_u64_map *layouts, pam_layout *out) {
    float padding_bottom = pam_maxf(layout_unwrap_or(end_padding_of(node), 0.0f), 0.0f);
    float content_bottom = -3.40282347e+38f;
    float end_padding = padding_bottom;
    for (size_t i = 0; i < child_count; i++) {
        const pam_node *child = node_children[i];
        if (!layout_visible(child)) {
            continue;
        }
        const pam_map_value *child_frame = pam_u64_map_get(layouts, child->id);
        if (child_frame == NULL) {
            continue;
        }
        content_bottom = pam_maxf(content_bottom, child_frame->layout.y + child_frame->layout.height);
        if (node->kind == PAM_KIND_SCROLL) {
            end_padding = padding_bottom + pam_maxf(layout_unwrap_or(end_padding_of(child), 0.0f), 0.0f);
        }
    }
    if (content_bottom == -3.40282347e+38f || content_bottom <= frame.y + frame.height - padding_bottom + 0.5f) {
        return false;
    }
    float bottom = frame.y + frame.height - end_padding;
    out->x = frame.x;
    out->y = frame.y;
    out->width = frame.width;
    out->height = pam_maxf(bottom - frame.y, 0.0f);
    return true;
}

bool pam_auto_content(const pam_tree *tree, const pam_children *children, const pam_auto_surfaces *surfaces,
                      const pam_auto_surface *surface, const pam_u64_map *layouts, pam_layout viewport,
                      bool include_absolute, pam_content_rects *output) {
    const uint64_t *start = surfaces->ids + surface->start_offset;
    size_t start_count = surface->start_count;
    size_t capacity = start_count < 64 ? 64 : start_count;
    size_t count = 0;
    uint64_t *stack = malloc(capacity * sizeof(uint64_t));
    if (stack == NULL) {
        return false;
    }
    memcpy(stack, start, start_count * sizeof(uint64_t));
    count = start_count;
    float viewport_area = pam_maxf(viewport.width * viewport.height, 1.0f);
    size_t steps = 0;
    bool ok = true;
    while (count > 0) {
        uint64_t id = stack[--count];
        steps++;
        if (steps > 200000) {
            break;
        }
        const pam_node *node = pam_tree_get(tree, id);
        if (node == NULL) {
            continue;
        }
        if (!layout_visible(node) ||
            (!include_absolute && layout_out_of_flow(node) && !contains_id(start, start_count, id))) {
            continue;
        }
        const pam_map_value *frame_value = pam_u64_map_get(layouts, id);
        if (frame_value == NULL) {
            continue;
        }
        pam_layout frame = frame_value->layout;
        if (node->kind == PAM_KIND_MODAL && !contains_id(start, start_count, id)) {
            continue;
        }
        size_t child_count;
        const pam_node *const *node_children = layout_children_of(children, id, &child_count);
        if (is_host(node)) {
            continue;
        }
        if (is_scroll(node)) {
            if (!horizontal_scroll(node) && layout_boolean(node, PAM_PROP_SCROLL_PAGING_ENABLED)) {
                continue;
            }
            if (horizontal_scroll(node)) {
                bool any = false;
                for (size_t i = 0; i < child_count; i++) {
                    if (layout_visible(node_children[i])) {
                        any = true;
                        break;
                    }
                }
                if (any && !push_rect(output, id, PAM_CONTENT_INTERACTIVE, frame)) {
                    ok = false;
                    break;
                }
                continue;
            }
            pam_layout end;
            if (overflowing_scroll_end(node, frame, node_children, child_count, layouts, &end)) {
                if (!push_rect(output, id, PAM_CONTENT_SCROLL_END, end)) {
                    ok = false;
                    break;
                }
                continue;
            }
        }
        if (frame.width > 0.0f && frame.height > 0.0f) {
            bool pushed = true;
            switch (node->kind) {
            case PAM_KIND_TEXT: pushed = push_rect(output, id, PAM_CONTENT_TEXT, frame); break;
            case PAM_KIND_BUTTON:
            case PAM_KIND_INPUT:
            case PAM_KIND_SWITCH: pushed = push_rect(output, id, PAM_CONTENT_INTERACTIVE, frame); break;
            case PAM_KIND_PRESSABLE:
                if (frame.width * frame.height < viewport_area * 0.5f) {
                    pushed = push_rect(output, id, PAM_CONTENT_INTERACTIVE, frame);
                }
                break;
            default: break;
            }
            if (!pushed) {
                ok = false;
                break;
            }
        }
        if (count + child_count > capacity) {
            size_t next = capacity * 2;
            while (next < count + child_count) {
                next *= 2;
            }
            uint64_t *grown = realloc(stack, next * sizeof(uint64_t));
            if (grown == NULL) {
                ok = false;
                break;
            }
            stack = grown;
            capacity = next;
        }
        for (size_t i = 0; i < child_count; i++) {
            stack[count++] = node_children[i]->id;
        }
    }
    free(stack);
    return ok;
}

void pam_auto_clearance(const pam_content_rects *rects, pam_layout viewport, float out[4]) {
    out[0] = out[1] = out[2] = out[3] = INFINITY;
    for (size_t i = 0; i < rects->count; i++) {
        pam_layout rect = rects->items[i].rect;
        out[0] = pam_minf(out[0], rect.x - viewport.x);
        out[1] = pam_minf(out[1], rect.y - viewport.y);
        out[2] = pam_minf(out[2], viewport.x + viewport.width - (rect.x + rect.width));
        out[3] = pam_minf(out[3], viewport.y + viewport.height - (rect.y + rect.height));
    }
}

void pam_auto_settle_padding(const float current[4], const float insets[4], const float clearance[4],
                             const bool edges[4], float out[4]) {
    for (int edge = 0; edge < 4; edge++) {
        out[edge] = 0.0f;
        if (!edges[edge] || insets[edge] <= 0.0f || !pam_finitef(clearance[edge])) {
            continue;
        }
        out[edge] = pam_clampf(current[edge] + insets[edge] - clearance[edge], 0.0f, insets[edge]);
        if (out[edge] < 0.5f) {
            out[edge] = 0.0f;
        }
    }
}

bool pam_auto_absolute_holds_content(const pam_children *children, const pam_node *node) {
    /* At most 512 steps: a bounded stack suffices except for wide fan-out;
     * grow it on the heap when needed. */
    size_t capacity = 64;
    const pam_node *inline_stack[64];
    const pam_node **stack = inline_stack;
    size_t count = 0;
    stack[count++] = node;
    size_t steps = 0;
    bool result = false;
    while (count > 0) {
        const pam_node *current = stack[--count];
        steps++;
        if (steps > 512) {
            result = true;
            break;
        }
        if (!layout_visible(current)) {
            continue;
        }
        if (current->kind == PAM_KIND_TEXT || current->kind == PAM_KIND_BUTTON || current->kind == PAM_KIND_INPUT ||
            current->kind == PAM_KIND_SWITCH || current->kind == PAM_KIND_PRESSABLE) {
            result = true;
            break;
        }
        size_t n;
        const pam_node *const *next = layout_children_of(children, current->id, &n);
        if (count + n > capacity) {
            size_t grown_capacity = capacity * 2;
            while (grown_capacity < count + n) {
                grown_capacity *= 2;
            }
            const pam_node **grown = malloc(grown_capacity * sizeof(*grown));
            if (grown == NULL) {
                /* Treat as content (the conservative answer). */
                result = true;
                break;
            }
            memcpy(grown, stack, count * sizeof(*grown));
            if (stack != inline_stack) {
                free(stack);
            }
            stack = grown;
            capacity = grown_capacity;
        }
        for (size_t i = 0; i < n; i++) {
            stack[count++] = next[i];
        }
    }
    if (stack != inline_stack) {
        free(stack);
    }
    return result;
}

bool pam_auto_exempt_from_absolute_insets(const pam_tree *tree, const pam_node *node) {
    const pam_node *current = pam_tree_get(tree, node->parent);
    for (int step = 0; step < 256; step++) {
        const pam_node *candidate = current;
        if (candidate == NULL) {
            return false;
        }
        if (is_scroll(candidate)) {
            return true;
        }
        if (candidate->kind == PAM_KIND_SAFE_AREA_VIEW && pam_auto_full_bleed(candidate)) {
            return true;
        }
        if (candidate->kind == PAM_KIND_MODAL || candidate->id == tree->root) {
            return false;
        }
        current = pam_tree_get(tree, candidate->parent);
    }
    return false;
}

bool pam_auto_full_bleed(const pam_node *node) {
    return layout_boolean_false(node, PAM_PROP_SAFE_AREA_LEFT) && layout_boolean_false(node, PAM_PROP_SAFE_AREA_TOP) &&
           layout_boolean_false(node, PAM_PROP_SAFE_AREA_RIGHT) &&
           layout_boolean_false(node, PAM_PROP_SAFE_AREA_BOTTOM_EDGE);
}

/* Copies at most `capacity - 1` bytes of UTF-8 ending on a code point
 * boundary and at most `max_chars` code points (0: unlimited). */
static void copy_text(char *buffer, size_t capacity, const uint8_t *text, size_t length, size_t max_chars) {
    size_t end = 0;
    size_t chars = 0;
    while (end < length) {
        if (max_chars != 0 && chars == max_chars) {
            break;
        }
        uint32_t code_point;
        size_t next = pam_utf8_next(text, length, end, &code_point);
        if (next > capacity - 1) {
            break;
        }
        end = next;
        chars++;
    }
    memcpy(buffer, text, end);
    buffer[end] = '\0';
}

bool pam_auto_violations_of(const pam_tree *tree, const pam_content_rects *rects, pam_layout viewport,
                            const float insets[4], const bool edges[4], pam_violations *output) {
    for (size_t i = 0; i < rects->count; i++) {
        const pam_content_rect *content = &rects->items[i];
        pam_layout rect = content->rect;
        float distance[4] = {
            rect.x - viewport.x,
            rect.y - viewport.y,
            viewport.x + viewport.width - (rect.x + rect.width),
            viewport.y + viewport.height - (rect.y + rect.height),
        };
        for (int edge = 0; edge < 4; edge++) {
            if (!edges[edge] || insets[edge] <= 0.0f) {
                continue;
            }
            float intrusion = insets[edge] - distance[edge];
            if (!(intrusion > 0.5f)) {
                continue;
            }
            const pam_node *node = pam_tree_get(tree, content->id);
            if (output->count == output->capacity) {
                size_t capacity = output->capacity == 0 ? 8 : output->capacity * 2;
                pam_safe_area_violation *items = realloc(output->items, capacity * sizeof(*items));
                if (items == NULL) {
                    return false;
                }
                output->items = items;
                output->capacity = capacity;
            }
            pam_safe_area_violation *violation = &output->items[output->count++];
            memset(violation, 0, sizeof(*violation));
            violation->node = content->id;
            violation->kind = (uint8_t)content->kind;
            violation->edge = (uint8_t)edge;
            violation->intrusion = intrusion;
            const uint8_t *text;
            size_t length;
            if (node != NULL && layout_string(node, PAM_PROP_TEST_ID, &text, &length)) {
                violation->has_test_id = true;
                copy_text(violation->test_id, sizeof(violation->test_id), text, length, 0);
            }
            if (node != NULL && (layout_string(node, PAM_PROP_ACCESSIBILITY_LABEL, &text, &length) ||
                                 layout_string(node, PAM_PROP_TEXT, &text, &length))) {
                violation->has_label = true;
                copy_text(violation->label, sizeof(violation->label), text, length, 48);
            }
        }
    }
    return true;
}
