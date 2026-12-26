/* Layout engine (C port of layout.rs): calculation entry points,
 * layout_node and its container strategies (scroll, modal, hosts, drawer,
 * virtual list, grid, flex and wrapped flex, absolute children), presentation
 * surfaces, automatic safe area and keyboard avoidance. */
#include <math.h>
#include <stdlib.h>
#include <string.h>

#include "layout_internal.h"

typedef struct layout_context {
    const pam_tree *tree;
    layout_measure m;
    const pam_u64_map *previous;   /* NULL: None */
    const pam_u64_map *dirty_path; /* NULL: None (a set: keys only) */
    size_t visited_nodes;
    pam_layout viewport;
    float window_top_inset;
} layout_context;

static layout_status layout_node(layout_context *context, uint64_t id, pam_layout bounds, bool resolve_dimensions,
                                 size_t depth, pam_u64_map *output);

static pam_layout make_layout(float x, float y, float width, float height) {
    pam_layout layout = {x, y, width, height};
    return layout;
}

static float number_or(const pam_node *node, uint16_t key, float fallback) {
    return layout_unwrap_or(layout_number(node, key), fallback);
}

static layout_status output_insert(layout_context *context, pam_u64_map *output, uint64_t id, pam_layout frame) {
    pam_map_value value;
    memset(&value, 0, sizeof(value));
    value.layout = frame;
    if (!pam_u64_map_put(output, id, value)) {
        context->m.shared->out_of_memory = true;
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
    return 0;
}

static bool previous_frame_equals(const pam_u64_map *previous, uint64_t id, pam_layout frame) {
    if (previous == NULL) {
        return false;
    }
    const pam_map_value *value = pam_u64_map_get(previous, id);
    return value != NULL && pam_layout_equal(value->layout, frame);
}

/* ---- keyboard ------------------------------------------------------------------- */

#define KEYBOARD_RESIZE 1
#define KEYBOARD_PAN 2
#define KEYBOARD_PADDING 3

typedef enum keyboard_kind { KEYBOARD_NONE = 0, AVOID_RESIZE, AVOID_PADDING, AVOID_POSITION } keyboard_kind;

typedef struct keyboard_avoidance {
    keyboard_kind kind;
    float overlap;
} keyboard_avoidance;

static bool enclosing_modal(const pam_tree *tree, const pam_node *node, uint64_t *out) {
    const pam_node *current = pam_tree_get(tree, node->parent);
    size_t steps = 0;
    while (current != NULL) {
        if (current->kind == PAM_KIND_MODAL) {
            *out = current->id;
            return true;
        }
        if (current->id == tree->root || steps > LAYOUT_MAX_DEPTH) {
            return false;
        }
        steps++;
        current = pam_tree_get(tree, current->parent);
    }
    return false;
}

static bool inside_modal(const pam_tree *tree, const pam_node *node) {
    const pam_node *current = node;
    size_t steps = 0;
    while (current != NULL) {
        if (current->kind == PAM_KIND_MODAL) {
            return true;
        }
        if (current->id == tree->root || steps > LAYOUT_MAX_DEPTH) {
            return false;
        }
        steps++;
        current = pam_tree_get(tree, current->parent);
    }
    return false;
}

static bool avoids_surface_keyboard(const pam_node *node, uint32_t policy) {
    int64_t behavior = layout_integer_or(node, PAM_PROP_KEYBOARD_BEHAVIOR, KEYBOARD_RESIZE);
    return node->kind == PAM_KIND_KEYBOARD_AVOIDING_VIEW &&
           (behavior == KEYBOARD_RESIZE || behavior == KEYBOARD_PADDING ||
            (behavior == KEYBOARD_PAN && policy == PAM_SURFACE_IN_WINDOW)) &&
           !layout_boolean_false(node, PAM_PROP_KEYBOARD_AVOIDING_ENABLED);
}

static float vertical_offset_of(const pam_node *node) {
    layout_optf offset = layout_number(node, PAM_PROP_KEYBOARD_VERTICAL_OFFSET);
    return offset.some && pam_finitef(offset.value) ? offset.value : 0.0f;
}

static keyboard_avoidance surface_keyboard_avoidance(const pam_node *node, pam_layout frame) {
    keyboard_avoidance none = {KEYBOARD_NONE, 0.0f};
    if (!avoids_surface_keyboard(node, pam_text_surface_policy())) {
        return none;
    }
    float keyboard_top;
    if (!pam_text_surface_keyboard_top(&keyboard_top)) {
        return none;
    }
    float offset = vertical_offset_of(node);
    float overlap = pam_clampf(frame.y + frame.height + offset - keyboard_top, 0.0f, frame.height);
    if (overlap <= 0.0f) {
        return none;
    }
    int64_t behavior;
    bool has_behavior = layout_integer(node, PAM_PROP_KEYBOARD_BEHAVIOR, &behavior);
    keyboard_avoidance result = {AVOID_RESIZE, overlap};
    if (has_behavior && behavior == KEYBOARD_PADDING) {
        result.kind = AVOID_PADDING;
    } else if (has_behavior && behavior == KEYBOARD_PAN) {
        result.kind = AVOID_POSITION;
    }
    return result;
}

static keyboard_avoidance root_keyboard_avoidance(const layout_context *context, const pam_node *node,
                                                  pam_layout frame) {
    keyboard_avoidance none = {KEYBOARD_NONE, 0.0f};
    float ignored;
    if (node->kind != PAM_KIND_KEYBOARD_AVOIDING_VIEW || pam_text_surface_keyboard_top(&ignored)) {
        return none;
    }
    int64_t behavior = layout_integer_or(node, PAM_PROP_KEYBOARD_BEHAVIOR, KEYBOARD_RESIZE);
    if (!(behavior == KEYBOARD_RESIZE || behavior == KEYBOARD_PADDING) ||
        layout_boolean_false(node, PAM_PROP_KEYBOARD_AVOIDING_ENABLED)) {
        return none;
    }
    float keyboard = pam_text_keyboard_inset();
    if (keyboard <= 0.0f || inside_modal(context->tree, node)) {
        return none;
    }
    pam_layout viewport = context->viewport;
    float keyboard_top = viewport.y + viewport.height - keyboard;
    float offset = vertical_offset_of(node);
    float overlap = pam_clampf(frame.y + frame.height + offset - keyboard_top, 0.0f, frame.height);
    if (overlap <= 0.0f) {
        return none;
    }
    keyboard_avoidance result = {behavior == KEYBOARD_PADDING ? AVOID_PADDING : AVOID_RESIZE, overlap};
    return result;
}

static pam_layout reserve_keyboard_space(const layout_context *context, const pam_node *node,
                                         const pam_node *const *node_children, size_t count, pam_layout inner) {
    float keyboard = pam_text_keyboard_inset();
    if (keyboard <= 0.0f) {
        return inner;
    }
    const pam_node *trailing = NULL;
    for (size_t i = count; i > 0; i--) {
        if (layout_visible(node_children[i - 1]) && !layout_out_of_flow(node_children[i - 1])) {
            trailing = node_children[i - 1];
            break;
        }
    }
    if (trailing == NULL) {
        return inner;
    }
    int64_t behavior;
    if (trailing->kind != PAM_KIND_KEYBOARD_AVOIDING_VIEW ||
        !(layout_integer(trailing, PAM_PROP_KEYBOARD_BEHAVIOR, &behavior) && behavior == 2) ||
        layout_boolean_false(trailing, PAM_PROP_KEYBOARD_AVOIDING_ENABLED) || inside_modal(context->tree, node)) {
        return inner;
    }
    float offset = vertical_offset_of(trailing);
    pam_layout viewport = context->viewport;
    float below_content = (viewport.y + viewport.height) - (inner.y + inner.height);
    float reserve = pam_clampf(keyboard + offset - pam_maxf(below_content, 0.0f), 0.0f, inner.height);
    inner.height = inner.height - reserve;
    return inner;
}

bool pam_layout_surface_avoids_keyboard(const pam_tree *tree, uint64_t surface, uint32_t policy) {
    for (uint32_t i = 0; i < tree->count; i++) {
        const pam_node *node = &tree->nodes[i];
        uint64_t modal;
        if (avoids_surface_keyboard(node, policy) && enclosing_modal(tree, node, &modal) && modal == surface) {
            return true;
        }
    }
    return false;
}

/* ---- incremental helpers -------------------------------------------------------- */

static layout_status restore_previous_subtree(layout_context *context, uint64_t id, pam_u64_map *output) {
    if (context->previous == NULL) {
        return 0;
    }
    size_t capacity = 64, count = 0;
    uint64_t *pending = malloc(capacity * sizeof(uint64_t));
    if (pending == NULL) {
        context->m.shared->out_of_memory = true;
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
    pending[count++] = id;
    layout_status status = 0;
    while (count > 0) {
        uint64_t current = pending[--count];
        const pam_map_value *frame = pam_u64_map_get(context->previous, current);
#if PAM_ENGINE_DESKTOP
        /* An anonymous block box has no previous frame; its children do. */
        if (frame != NULL) {
            if ((status = output_insert(context, output, current, frame->layout)) != 0) {
                break;
            }
        } else if (current < LAYOUT_ANONYMOUS_BASE) {
            continue;
        }
#else
        if (frame == NULL) {
            continue;
        }
        if ((status = output_insert(context, output, current, frame->layout)) != 0) {
            break;
        }
#endif
        size_t n;
        const pam_node *const *children = layout_children_of(context->m.children, current, &n);
        if (count + n > capacity) {
            size_t next = capacity * 2;
            while (next < count + n) {
                next *= 2;
            }
            uint64_t *grown = realloc(pending, next * sizeof(uint64_t));
            if (grown == NULL) {
                context->m.shared->out_of_memory = true;
                status = PAM_LAYOUT_OUT_OF_MEMORY;
                break;
            }
            pending = grown;
            capacity = next;
        }
        for (size_t i = 0; i < n; i++) {
            pending[count++] = children[i]->id;
        }
    }
    free(pending);
    return status;
}

/* Section key: Some(non-empty String). */
typedef struct section_ref {
    const uint8_t *text;
    size_t length;
} section_ref;

static bool section_key(const pam_node *node, uint16_t key, section_ref *out) {
    const pam_value *value = pam_node_get(node, key);
    if (value != NULL && value->tag == PAM_VALUE_STRING && value->length > 0) {
        out->text = value->u.bytes;
        out->length = value->length;
        return true;
    }
    return false;
}

static bool section_equal(section_ref a, section_ref b) {
    return a.length == b.length && memcmp(a.text, b.text, a.length) == 0;
}

/* Two Option<&str> section keys compare equal. */
static bool section_keys_equal(const pam_node *a, const pam_node *b) {
    section_ref first = {NULL, 0}, second = {NULL, 0};
    bool has_first = section_key(a, PAM_PROP_LIST_SECTION, &first);
    bool has_second = section_key(b, PAM_PROP_LIST_SECTION, &second);
    if (has_first != has_second) {
        return false;
    }
    return !has_first || section_equal(first, second);
}

typedef struct section_flow {
    bool has_origin;
    float origin;
    section_ref *keys;
    float *ends;
    size_t count;
} section_flow;

static float section_flow_start(section_flow *flow, const section_ref *section, float cursor, section_ref active) {
    if (section != NULL && flow->has_origin) {
        for (size_t i = 0; i < flow->count; i++) {
            if (section_equal(flow->keys[i], *section)) {
                return flow->ends[i];
            }
        }
        return flow->origin;
    }
    if (section != NULL) {
        flow->has_origin = true;
        flow->origin = cursor;
        return cursor;
    }
    if (flow->has_origin) {
        float end = flow->origin;
        for (size_t i = 0; i < flow->count; i++) {
            if (section_equal(flow->keys[i], active)) {
                end = flow->ends[i];
                break;
            }
        }
        flow->has_origin = false;
        flow->count = 0;
        return end;
    }
    return cursor;
}

static void section_flow_advance(section_flow *flow, section_ref section, float end) {
    for (size_t i = 0; i < flow->count; i++) {
        if (section_equal(flow->keys[i], section)) {
            flow->ends[i] = end;
            return;
        }
    }
    flow->keys[flow->count] = section;
    flow->ends[flow->count] = end;
    flow->count++;
}

static layout_optf retained_row_extent(const layout_context *context, const pam_node *const *row, size_t count,
                                       float origin_x, float cell_width) {
    if (context->previous == NULL || context->dirty_path == NULL) {
        return layout_none();
    }
    float extent = 0.0f;
    for (size_t column = 0; column < count; column++) {
        const pam_node *child = row[column];
        /* A modal's previous frame is its surface's (layout_modal_surfaces
         * runs last), not its cell in the list (#702). */
        if (pam_u64_map_get(context->dirty_path, child->id) != NULL || child->kind == PAM_KIND_MODAL) {
            return layout_none();
        }
        const pam_map_value *value = pam_u64_map_get(context->previous, child->id);
        if (value == NULL) {
            return layout_none();
        }
        pam_layout frame = value->layout;
        layout_edges4 margins = layout_cell_margins(child);
        float x = origin_x + (float)column * cell_width + margins.left;
        float width = pam_maxf(cell_width - margins.left - margins.right, 0.0f);
        if (fabsf(frame.x - x) > 1.1920929e-7f || fabsf(frame.width - width) > 1.1920929e-7f) {
            return layout_none();
        }
        /* A cell whose margins took the whole row height was clamped to 0:
         * its frame no longer tells the row's extent (#702). */
        if (frame.height <= 0.0f) {
            return layout_none();
        }
        extent = pam_maxf(extent, frame.height + margins.top + margins.bottom);
    }
    return layout_some(extent);
}

/* ---- bottom sheets ---------------------------------------------------------------- */

static int total_cmp_f32(float a, float b) {
    int32_t x, y;
    memcpy(&x, &a, sizeof(x));
    memcpy(&y, &b, sizeof(y));
    x ^= (int32_t)(((uint32_t)(x >> 31)) >> 1);
    y ^= (int32_t)(((uint32_t)(y >> 31)) >> 1);
    return x < y ? -1 : x > y ? 1 : 0;
}

size_t layout_sheet_snap_points(const pam_node *node, float out[16]) {
    const pam_value *value = pam_node_get(node, PAM_PROP_BOTTOM_SHEET_SNAP_POINTS);
    if (value == NULL || value->tag != PAM_VALUE_BYTES || value->length < 2) {
        out[0] = 0.5f;
        out[1] = 0.9f;
        return 2;
    }
    const uint8_t *bytes = value->u.bytes;
    size_t count = (size_t)bytes[0] | (size_t)bytes[1] << 8;
    if (count > 16 || value->length != 2 + count * 8) {
        out[0] = 0.5f;
        out[1] = 0.9f;
        return 2;
    }
    for (size_t i = 0; i < count; i++) {
        uint64_t bits = 0;
        for (size_t b = 0; b < 8; b++) {
            bits |= (uint64_t)bytes[2 + i * 8 + b] << (8 * b);
        }
        double point;
        memcpy(&point, &bits, sizeof(point));
        out[i] = pam_clampf((float)point, 0.05f, 1.0f);
    }
    /* sort_by(f32::total_cmp) (stable insertion sort) then dedup. */
    for (size_t i = 1; i < count; i++) {
        float key = out[i];
        size_t j = i;
        while (j > 0 && total_cmp_f32(out[j - 1], key) > 0) {
            out[j] = out[j - 1];
            j--;
        }
        out[j] = key;
    }
    size_t unique = 0;
    for (size_t i = 0; i < count; i++) {
        if (unique == 0 || !(out[i] == out[unique - 1])) {
            out[unique++] = out[i];
        }
    }
    return unique;
}

static layout_status sheet_content_frame(layout_context *context, const pam_node *sheet, const pam_node *child,
                                         pam_layout inner, size_t depth, pam_layout *out) {
    float base = pam_maxf(inner.height - context->window_top_inset, 1.0f);
    float points[16];
    size_t count = layout_sheet_snap_points(sheet, points);
    float height;
    if (count == 0) {
        float extent;
        LAYOUT_TRY(layout_intrinsic_extent(&context->m, child, AXIS_VERTICAL, inner.width, base, depth + 1, &extent));
        height = pam_minf(extent, base);
    } else {
        int64_t index = layout_integer_or(sheet, PAM_PROP_BOTTOM_SHEET_INDEX, 0);
        int64_t last = (int64_t)count - 1;
        index = index < 0 ? 0 : index > last ? last : index;
        height = base * points[index];
    }
    height = pam_maxf(height, 1.0f);
    *out = make_layout(inner.x, inner.y + inner.height - height, inner.width, height);
    return 0;
}

/* ---- absolute children -------------------------------------------------------------- */

static pam_layout absolute_safe_frame(const layout_context *context, const pam_node *child, pam_layout frame,
                                      pam_layout containing, const bool anchored[4]) {
    float insets[4];
    if (!pam_text_safe_area(insets)) {
        return frame;
    }
    if ((insets[0] <= 0.0f && insets[1] <= 0.0f && insets[2] <= 0.0f && insets[3] <= 0.0f) || !pam_auto_enabled()) {
        return frame;
    }
    bool vertical = anchored[1] != anchored[3];
    bool horizontal = anchored[0] != anchored[2];
    if (!vertical && !horizontal) {
        return frame;
    }
    if (!pam_auto_absolute_holds_content(context->m.children, child) ||
        pam_auto_exempt_from_absolute_insets(context->tree, child)) {
        return frame;
    }
    pam_layout viewport = context->viewport;
    bool reaches[4] = {
        containing.x - viewport.x < insets[0],
        containing.y - viewport.y < insets[1],
        viewport.x + viewport.width - (containing.x + containing.width) < insets[2],
        viewport.y + viewport.height - (containing.y + containing.height) < insets[3],
    };
    vertical = vertical && (anchored[3] ? reaches[3] : reaches[1]);
    horizontal = horizontal && (anchored[2] ? reaches[2] : reaches[0]);
    pam_layout result = frame;
    if (vertical) {
        if (anchored[3]) {
            float distance = viewport.y + viewport.height - (frame.y + frame.height);
            if (distance < insets[3]) {
                result.y -= insets[3] - distance;
            }
        } else {
            float distance = frame.y - viewport.y;
            if (distance < insets[1]) {
                result.y += insets[1] - distance;
            }
        }
    }
    if (horizontal) {
        if (anchored[2]) {
            float distance = viewport.x + viewport.width - (frame.x + frame.width);
            if (distance < insets[2]) {
                result.x -= insets[2] - distance;
            }
        } else {
            float distance = frame.x - viewport.x;
            if (distance < insets[0]) {
                result.x += insets[0] - distance;
            }
        }
    }
    return result;
}

/* ---- wrapped flex lines ---------------------------------------------------------------- */

static layout_cross_alignment child_alignment(const pam_node *child, layout_axis axis,
                                              layout_cross_alignment parent_alignment) {
    layout_cross_alignment alignment;
    if (layout_auto_cross_alignment(child, axis, &alignment)) {
        return alignment;
    }
    int64_t value;
    return layout_integer(child, PAM_PROP_ALIGN_SELF, &value) ? layout_cross_alignment_of(value) : parent_alignment;
}

static bool has_baseline_child(const pam_node *const *children, size_t count) {
    for (size_t i = 0; i < count; i++) {
        int64_t value;
        if (layout_integer(children[i], PAM_PROP_ALIGN_SELF, &value) &&
            layout_cross_alignment_of(value) == ALIGN_BASELINE) {
            return true;
        }
    }
    return false;
}

static size_t auto_margin_count_of(const pam_node *const *children, size_t count, layout_axis axis) {
    size_t total = 0;
    for (size_t i = 0; i < count; i++) {
        bool before, after;
        layout_auto_margins(children[i], axis, &before, &after);
        total += (size_t)before + (size_t)after;
    }
    return total;
}

static pam_layout axis_frame(layout_axis axis, pam_layout inner, float main_position, float cross_position,
                             float main, float cross) {
    if (axis == AXIS_VERTICAL) {
        return make_layout(inner.x + cross_position, inner.y + main_position, cross, main);
    }
    return make_layout(inner.x + main_position, inner.y + cross_position, main, cross);
}

static layout_status layout_wrapped_children(layout_context *context, const pam_node *node,
                                             const pam_node *const *children, size_t count, pam_layout inner,
                                             layout_axis axis, float available_main, float available_cross,
                                             float main_gap, float cross_gap, size_t depth, pam_u64_map *output) {
    if (count == 0) {
        return 0;
    }
    const layout_measure *m = &context->m;
    layout_mark mark = layout_mark_get(m);
    layout_status status = 0;
    layout_flex_item *items = layout_alloc(m, count, sizeof(*items));
    size_t *line_starts = layout_alloc(m, count + 1, sizeof(size_t));
    float *mains = layout_alloc(m, count, sizeof(float));
    layout_optf *explicit_cross = layout_alloc(m, count, sizeof(layout_optf));
    float *intrinsic = layout_alloc(m, count, sizeof(float));
    float *line_cross_of = layout_alloc(m, count, sizeof(float));
    float *line_consumed = layout_alloc(m, count, sizeof(float));
    if (items == NULL || line_starts == NULL || mains == NULL || explicit_cross == NULL || intrinsic == NULL ||
        line_cross_of == NULL || line_consumed == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    size_t lines = 0;
    size_t line_length = 0;
    float consumed = 0.0f;
    for (size_t i = 0; i < count; i++) {
        if ((status = layout_flex_item_of(m, node, children[i], axis, available_main, available_cross, false,
                                          depth + 1, &items[i])) != 0) {
            goto done;
        }
        float outer = items[i].hypothetical + items[i].margins;
        float candidate = line_length == 0 ? outer : consumed + main_gap + outer;
        if (line_length > 0 && candidate > available_main) {
            line_starts[lines++] = i - line_length;
            line_length = 0;
            consumed = outer;
        } else {
            consumed = candidate;
        }
        line_length++;
    }
    line_starts[lines++] = count - line_length;
    line_starts[lines] = count;

#if PAM_ENGINE_DESKTOP
    layout_cross_alignment parent_alignment = layout_cross_alignment_of(layout_align_items(node, axis));
    int64_t justify = layout_justify_content(node, axis);
#else
    layout_cross_alignment parent_alignment =
        layout_cross_alignment_of(layout_integer_or(node, PAM_PROP_ALIGN_ITEMS, 4));
    int64_t justify = layout_integer_or(node, PAM_PROP_JUSTIFY_CONTENT, 1);
#endif

    /* Pass 1: every line's main sizes and cross extent. */
    for (size_t line = 0; line < lines; line++) {
        size_t first = line_starts[line], n = line_starts[line + 1] - first;
        float line_gaps = main_gap * (float)(n - 1);
        if (!layout_resolve_flexible_lengths(m, items + first, n, available_main - line_gaps, mains + first)) {
            status = PAM_LAYOUT_OUT_OF_MEMORY;
            goto done;
        }
        float line_cross = 0.0f;
        for (size_t i = first; i < first + n; i++) {
            const pam_node *child = children[i];
            if ((status = layout_child_cross(child, axis, available_cross, mains[i], &explicit_cross[i])) != 0) {
                goto done;
            }
            if ((status = layout_intrinsic_cross(m, child, axis, axis == AXIS_HORIZONTAL ? mains[i] : available_main,
                                                 available_cross, depth + 1, &intrinsic[i])) != 0) {
                goto done;
            }
            float cross = layout_unwrap_or(explicit_cross[i], intrinsic[i]);
            layout_pair margins = layout_margin_cross(child, axis);
            line_cross = pam_maxf(line_cross, cross + margins.first + margins.second);
        }
        float sum = -0.0f;
        for (size_t i = first; i < first + n; i++) {
            sum += mains[i] + items[i].margins;
        }
        line_cross_of[line] = line_cross;
        line_consumed[line] = line_gaps + sum;
    }

    /* Pass 2: distribute the cross axis between lines (align-content). */
    float total_lines_cross = -0.0f;
    for (size_t line = 0; line < lines; line++) {
        total_lines_cross += line_cross_of[line];
    }
    total_lines_cross = total_lines_cross + cross_gap * (float)(lines - 1);
    float free_cross = pam_maxf(available_cross - total_lines_cross, 0.0f);
    int64_t align_content = layout_integer_or(node, PAM_PROP_ALIGN_CONTENT, 1);
    float cross_cursor = 0.0f, extra_line_gap = 0.0f, stretch_extra = 0.0f;
    if (align_content == 2) {
        cross_cursor = free_cross / 2.0f;
    } else if (align_content == 3) {
        cross_cursor = free_cross;
    } else if (align_content == 4 && lines > 0) {
        stretch_extra = free_cross / (float)lines;
    } else if (align_content == 5 && lines > 1) {
        extra_line_gap = free_cross / (float)(lines - 1);
    } else if (align_content == 6 && lines > 0) {
        float space = free_cross / (float)lines;
        cross_cursor = space / 2.0f;
        extra_line_gap = space;
    } else if (align_content == 7 && lines > 0) {
        float space = free_cross / (float)(lines + 1);
        cross_cursor = space;
        extra_line_gap = space;
    }
    int64_t wrap;
    bool reverse_lines = layout_integer(node, PAM_PROP_FLEX_WRAP, &wrap) && wrap == 3;

    for (size_t line = 0; line < lines; line++) {
        size_t first = line_starts[line], n = line_starts[line + 1] - first;
        const pam_node *const *line_children = children + first;
        float line_cross =
            pam_minf(line_cross_of[line] + stretch_extra, pam_maxf(available_cross - cross_cursor, 0.0f));
        float line_start =
            reverse_lines ? pam_maxf(available_cross - cross_cursor - line_cross, 0.0f) : cross_cursor;
#if PAM_ENGINE_DESKTOP
        float free_space = available_main - line_consumed[line];
        size_t auto_count = auto_margin_count_of(line_children, n, axis);
        float auto_margin = auto_count > 0 ? pam_maxf(free_space, 0.0f) / (float)auto_count : 0.0f;
#else
        float free_space = pam_maxf(available_main - line_consumed[line], 0.0f);
        size_t auto_count = auto_margin_count_of(line_children, n, axis);
        float auto_margin = auto_count > 0 ? free_space / (float)auto_count : 0.0f;
#endif
        layout_pair offsets = layout_justify_offsets(justify, auto_count > 0 ? 0.0f : free_space, n, main_gap);
        float main_cursor = offsets.first;
        float distributed_gap = offsets.second;
        bool has_line_baseline = parent_alignment == ALIGN_BASELINE || has_baseline_child(line_children, n);
        float line_baseline = 0.0f;
        if (axis == AXIS_HORIZONTAL && has_line_baseline) {
            for (size_t i = first; i < first + n; i++) {
                line_baseline = pam_maxf(
                    line_baseline,
                    layout_baseline_from_top(m, children[i], layout_unwrap_or(explicit_cross[i], intrinsic[i])));
            }
        }
        for (size_t i = first; i < first + n; i++) {
            const pam_node *child = children[i];
            float main = mains[i];
            layout_pair main_margins = layout_margin_main(child, axis);
            bool auto_before, auto_after;
            layout_auto_margins(child, axis, &auto_before, &auto_after);
            if (auto_before) {
                main_margins.first += auto_margin;
            }
            if (auto_after) {
                main_margins.second += auto_margin;
            }
            layout_pair cross_margins = layout_margin_cross(child, axis);
            layout_cross_alignment alignment = child_alignment(child, axis, parent_alignment);
            float cross;
            if (explicit_cross[i].some) {
                cross = explicit_cross[i].value;
            } else if (alignment == ALIGN_STRETCH) {
                cross = layout_stretched_cross(
                    child, axis, pam_maxf(line_cross - cross_margins.first - cross_margins.second, 0.0f),
                    available_cross);
            } else {
                cross = pam_minf(intrinsic[i], pam_maxf(line_cross - cross_margins.first - cross_margins.second, 0.0f));
            }
            float cross_offset;
            switch (alignment) {
            case ALIGN_CENTER:
#if PAM_ENGINE_DESKTOP
                cross_offset =
                    pam_maxf(layout_half(line_cross - cross + cross_margins.first - cross_margins.second), 0.0f);
#else
                cross_offset = pam_maxf((line_cross - cross + cross_margins.first - cross_margins.second) / 2.0f, 0.0f);
#endif
                break;
            case ALIGN_END: cross_offset = pam_maxf(line_cross - cross - cross_margins.second, 0.0f); break;
            case ALIGN_BASELINE:
                if (axis == AXIS_HORIZONTAL) {
                    cross_offset = pam_maxf(
                        line_baseline - layout_baseline_from_top(m, child, cross) + cross_margins.first, 0.0f);
                } else {
                    cross_offset = cross_margins.first;
                }
                break;
            default: cross_offset = cross_margins.first; break;
            }
            main_cursor += main_margins.first;
            pam_layout child_frame;
            if (axis == AXIS_VERTICAL) {
                child_frame = make_layout(inner.x + line_start + cross_offset, inner.y + main_cursor, cross, main);
            } else {
                child_frame = make_layout(inner.x + main_cursor, inner.y + line_start + cross_offset, main, cross);
            }
            if ((status = layout_node(context, child->id, layout_relative_offset(child, child_frame, inner), false,
                                      depth + 1, output)) != 0) {
                goto done;
            }
            main_cursor += main + main_margins.second + distributed_gap;
        }
        cross_cursor += line_cross + cross_gap + extra_line_gap;
    }
done:
    layout_release(m, mark);
    return status;
}

/* ---- grid ---------------------------------------------------------------------------- */

static int64_t clamp_i64(int64_t value, int64_t minimum, int64_t maximum) {
    return value < minimum ? minimum : value > maximum ? maximum : value;
}

static layout_status layout_grid(layout_context *context, const pam_node *node, const pam_node *const *node_children,
                                 size_t child_count, pam_layout inner, pam_layout padding_box, float fallback_gap,
                                 size_t depth, pam_u64_map *output) {
    const layout_measure *m = &context->m;
    layout_grid_plan plan;
    LAYOUT_TRY(layout_resolved_grid_plan(node, inner.width, fallback_gap, &plan));
    size_t columns = plan.columns;
#if PAM_ENGINE_DESKTOP
    layout_mark mark = layout_mark_get(m);
    layout_status status = 0;
    float *track_widths = layout_alloc(m, columns, sizeof(float));
    if (track_widths == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    if ((status = layout_resolved_grid_widths(node, columns, inner.width - plan.column_gap * (float)(columns - 1),
                                              plan.has_level, track_widths)) != 0) {
        goto done;
    }
#else
    float unit = pam_maxf(inner.width - plan.column_gap * (float)(columns - 1), 0.0f) / (float)columns;
    layout_mark mark = layout_mark_get(m);
    layout_status status = 0;
#endif
    const pam_node **children = layout_alloc(m, child_count, sizeof(*children));
    size_t *rows_of = layout_alloc(m, child_count, sizeof(size_t));
    size_t *columns_of = layout_alloc(m, child_count, sizeof(size_t));
    float *widths = layout_alloc(m, child_count, sizeof(float));
    float *heights = layout_alloc(m, child_count, sizeof(float));
    float *row_heights = layout_alloc(m, child_count, sizeof(float));
    float *row_offsets = layout_alloc(m, child_count, sizeof(float));
    if (children == NULL || rows_of == NULL || columns_of == NULL || widths == NULL || heights == NULL ||
        row_heights == NULL || row_offsets == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    size_t count = 0;
    for (size_t i = 0; i < child_count; i++) {
        const pam_node *child = node_children[i];
        if (layout_visible(child) && child->kind != PAM_KIND_MODAL && !layout_out_of_flow(child)) {
            children[count++] = child;
        }
    }
    if (!layout_sort_grid_children(m, children, count, inner.width, &plan)) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    size_t row = 0, cursor = 0, rows = 0;
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = children[i];
        size_t span = (size_t)clamp_i64(layout_responsive_grid_value(child, inner.width, GRID_SPAN, (int64_t)columns,
                                                                     plan.has_level, plan.level),
                                        1, (int64_t)columns);
        size_t offset = (size_t)clamp_i64(
            layout_responsive_grid_value(child, inner.width, GRID_OFFSET, 0, plan.has_level, plan.level), 0,
            (int64_t)(columns - 1));
        if (cursor > 0 && cursor + offset + span > columns) {
            row++;
            cursor = 0;
        }
        size_t last = columns - span;
        size_t column = cursor + offset < last ? cursor + offset : last;
#if PAM_ENGINE_DESKTOP
        float width = layout_track_sum(track_widths, column, span) + plan.column_gap * (float)(span - 1);
#else
        float width = unit * (float)span + plan.column_gap * (float)(span - 1);
#endif
        layout_pair vertical = layout_margin_main(child, AXIS_VERTICAL);
        layout_pair horizontal = layout_margin_cross(child, AXIS_VERTICAL);
        float content_width = pam_maxf(width - horizontal.first - horizontal.second, 0.0f);
        float height;
        if ((status = layout_child_main(m, child, AXIS_VERTICAL, inner.height, content_width, depth + 1, &height)) !=
            0) {
            goto done;
        }
        if (rows <= row) {
            row_heights[rows++] = 0.0f;
        }
        row_heights[row] = pam_maxf(row_heights[row], height + vertical.first + vertical.second);
        rows_of[i] = row;
        columns_of[i] = column;
        widths[i] = width;
        heights[i] = height;
        cursor = column + span;
        if (cursor >= columns) {
            row++;
            cursor = 0;
        }
    }
    float y = 0.0f;
    for (size_t r = 0; r < rows; r++) {
        row_offsets[r] = y;
        y += row_heights[r] + plan.row_gap;
    }
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = children[i];
        layout_pair vertical = layout_margin_main(child, AXIS_VERTICAL);
        layout_pair horizontal = layout_margin_cross(child, AXIS_VERTICAL);
        int64_t value;
        layout_cross_alignment alignment =
            layout_integer(child, PAM_PROP_ALIGN_SELF, &value)
                ? layout_cross_alignment_of(value)
                : layout_cross_alignment_of(layout_integer_or(node, PAM_PROP_ALIGN_ITEMS, 4));
        float row_height = row_heights[rows_of[i]];
        float height;
        if (alignment == ALIGN_STRETCH &&
            !layout_dimension(child, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, inner.height).some) {
            if ((status = layout_constrained(
                     pam_maxf(row_height - vertical.first - vertical.second, 0.0f),
                     layout_dimension(child, PAM_PROP_MIN_HEIGHT, PAM_PROP_MIN_HEIGHT_PERCENT, inner.height),
                     layout_dimension(child, PAM_PROP_MAX_HEIGHT, PAM_PROP_MAX_HEIGHT_PERCENT, inner.height),
                     &height)) != 0) {
                goto done;
            }
        } else {
            height = heights[i];
        }
        float offset;
        if (alignment == ALIGN_CENTER) {
            offset = (row_height - height + vertical.first - vertical.second) / 2.0f;
        } else if (alignment == ALIGN_END) {
            offset = row_height - height - vertical.second;
        } else {
            offset = vertical.first;
        }
        offset = pam_maxf(offset, 0.0f);
#if PAM_ENGINE_DESKTOP
        float x = inner.x + layout_track_sum(track_widths, 0, columns_of[i]) + (float)columns_of[i] * plan.column_gap +
                  horizontal.first;
#else
        float x = inner.x + (float)columns_of[i] * (unit + plan.column_gap) + horizontal.first;
#endif
        pam_layout frame = make_layout(x, inner.y + row_offsets[rows_of[i]] + offset,
                                       pam_maxf(widths[i] - horizontal.first - horizontal.second, 0.0f), height);
        if ((status = layout_node(context, child->id, frame, false, depth + 1, output)) != 0) {
            goto done;
        }
    }
    for (size_t i = 0; i < child_count; i++) {
        const pam_node *child = node_children[i];
        if (!(layout_visible(child) && child->kind != PAM_KIND_MODAL && layout_out_of_flow(child))) {
            continue;
        }
        float left =
            layout_unwrap_or(layout_dimension(child, PAM_PROP_LEFT, PAM_PROP_LEFT_PERCENT, padding_box.width), 0.0f);
        float top =
            layout_unwrap_or(layout_dimension(child, PAM_PROP_TOP, PAM_PROP_TOP_PERCENT, padding_box.height), 0.0f);
        float width = layout_unwrap_or(layout_dimension(child, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, padding_box.width),
                                       padding_box.width);
        float height;
        if ((status = layout_child_main(m, child, AXIS_VERTICAL, padding_box.height, width, depth + 1, &height)) != 0) {
            goto done;
        }
        if ((status = layout_node(context, child->id,
                                  make_layout(padding_box.x + left, padding_box.y + top, width, height), false,
                                  depth + 1, output)) != 0) {
            goto done;
        }
    }
done:
    layout_release(m, mark);
    return status;
}

/* ---- layout_node strategies ------------------------------------------------------------- */

#if PAM_ENGINE_DESKTOP
/* scroll_overflows: whether a ScrollView's content is longer than its
 * viewport along `axis` (a classic `auto` scrollbar then takes room). */
static layout_status scroll_overflows(layout_context *context, const pam_node *const *node_children, size_t count,
                                      pam_layout inner, layout_axis axis, size_t depth, bool *out) {
    float main = axis == AXIS_VERTICAL ? inner.height : inner.width;
    float cross = axis == AXIS_VERTICAL ? inner.width : inner.height;
    *out = false;
    for (size_t i = 0; i < count; i++) {
        if (!layout_visible(node_children[i])) {
            continue;
        }
        float natural;
        LAYOUT_TRY(layout_natural_scroll_extent(&context->m, node_children[i], axis, main, cross, depth + 1, &natural));
        if (natural > main + 0.5f) {
            *out = true;
            return 0;
        }
    }
    return 0;
}

/* list_overflows: whether a vertical list's cells, measured at the full
 * width, are taller than the list (stops at the first row past the bottom). */
static layout_status list_overflows(layout_context *context, const pam_node *node,
                                    const pam_node *const *node_children, size_t count, pam_layout inner,
                                    size_t depth, bool *out) {
    int64_t columns_value = layout_integer_or(node, PAM_PROP_LIST_NUM_COLUMNS, 1);
    size_t columns = (size_t)(columns_value < 1 ? 1 : columns_value > 64 ? 64 : columns_value);
    float column_gap = columns < 2 ? 0.0f : pam_maxf(number_or(node, PAM_PROP_GRID_COLUMN_GAP, 0.0f), 0.0f);
    float row_gap = pam_maxf(number_or(node, PAM_PROP_GRID_ROW_GAP, 0.0f), 0.0f);
    float cell_width = pam_maxf((inner.width - column_gap * (float)(columns - 1)) / (float)columns, 0.0f);
    layout_optf row_height = layout_number(node, PAM_PROP_LIST_ROW_HEIGHT);
    float estimate = row_height.some ? pam_maxf(row_height.value, 1.0f) : LAYOUT_DEFAULT_CONTROL_HEIGHT;
    *out = false;
    float total = 0.0f, tallest = 0.0f;
    size_t in_row = 0, row_index = 0;
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = node_children[i];
        if (!layout_visible(child)) {
            continue;
        }
        if (in_row == 0) {
            if (row_index > 0) {
                total += row_gap;
            }
            tallest = 0.0f;
        }
        layout_edges4 margins = layout_cell_margins(child);
        layout_optf explicit_height = layout_number(child, PAM_PROP_HEIGHT);
        float height;
        size_t grandchildren;
        if (explicit_height.some) {
            height = explicit_height.value;
        } else if (layout_children_of(context->m.children, child->id, &grandchildren) != NULL && grandchildren > 0) {
            LAYOUT_TRY(layout_constrained_intrinsic_extent(&context->m, child, AXIS_VERTICAL,
                                                           pam_maxf(cell_width - margins.left - margins.right, 0.0f),
                                                           inner.height, depth + 1, &height));
        } else {
            height = estimate;
        }
        tallest = pam_maxf(tallest, height + margins.top + margins.bottom);
        if (++in_row == columns || i + 1 == count) {
            in_row = 0;
            row_index++;
            total += tallest;
            if (total > inner.height + 0.5f) {
                *out = true;
                return 0;
            }
        }
    }
    if (in_row > 0) {
        total += tallest;
        if (total > inner.height + 0.5f) {
            *out = true;
        }
    }
    return 0;
}

/* layout_scroll_both_axes: a ScrollView with `overflow: auto`: each child at
 * its used width (at least the viewport's) and its natural height. A classic
 * bar takes its thickness on each axis that overflows (CSS 2.1 §11.1.1). */
static layout_status scroll_used_width(layout_context *context, const pam_node *child, float width, size_t depth,
                                       float *out) {
    float used;
    layout_optf explicit_width;
    if (layout_table_role_of(child) == TABLE_ROLE_TABLE) {
        LAYOUT_TRY(layout_table_used_width(&context->m, child, width, depth + 1, &used));
    } else if ((explicit_width = layout_dimension(child, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, width)).some) {
        used = explicit_width.value;
    } else {
        /* A block fills the viewport; what cannot shrink below its
         * min-content width (a table's columns) overflows it. */
        bool previous = layout_min_content_enter();
        layout_status status = layout_intrinsic_extent(&context->m, child, AXIS_HORIZONTAL, 1.0f, INFINITY, depth + 1,
                                                       &used);
        layout_min_content_exit(previous);
        LAYOUT_TRY(status);
    }
    *out = pam_maxf(used, width);
    return 0;
}

static layout_status layout_scroll_both_axes(layout_context *context, const pam_node *node,
                                             const pam_node *const *node_children, size_t count, pam_layout inner,
                                             size_t depth, pam_u64_map *output) {
    bool reserved = layout_integer_or(node, PAM_PROP_SCROLLBAR_GUTTER, 1) >= 2;
    float thickness =
        reserved ? layout_scrollbar_gutter_when(node, true).second : layout_classic_bar_thickness(node);
    bool vertical_bar = reserved, horizontal_bar = false;
    for (int pass = 0; pass < 3; pass++) {
        float width = pam_maxf(inner.width - (vertical_bar ? thickness : 0.0f), 0.0f);
        float height = pam_maxf(inner.height - (horizontal_bar ? thickness : 0.0f), 0.0f);
        float extent_width = 0.0f, extent_height = 0.0f;
        for (size_t i = 0; i < count; i++) {
            const pam_node *child = node_children[i];
            if (!layout_visible(child)) {
                continue;
            }
            float child_width, natural;
            LAYOUT_TRY(scroll_used_width(context, child, width, depth, &child_width));
            LAYOUT_TRY(layout_natural_scroll_extent(&context->m, child, AXIS_VERTICAL, inner.height, child_width,
                                                    depth + 1, &natural));
            extent_width = pam_maxf(extent_width, child_width);
            extent_height = pam_maxf(extent_height, natural);
        }
        bool overflow_x = extent_width > width + 0.5f;
        bool overflow_y = extent_height > height + 0.5f;
        bool next_vertical = reserved || (thickness > 0.0f && overflow_y);
        bool next_horizontal = thickness > 0.0f && overflow_x;
        if (next_vertical == vertical_bar && next_horizontal == horizontal_bar) {
            break;
        }
        vertical_bar = next_vertical;
        horizontal_bar = next_horizontal;
    }
    float width = pam_maxf(inner.width - (vertical_bar ? thickness : 0.0f), 0.0f);
    float height = pam_maxf(inner.height - (horizontal_bar ? thickness : 0.0f), 0.0f);
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = node_children[i];
        if (!layout_visible(child)) {
            continue;
        }
        float child_width, natural;
        LAYOUT_TRY(scroll_used_width(context, child, width, depth, &child_width));
        LAYOUT_TRY(layout_natural_scroll_extent(&context->m, child, AXIS_VERTICAL, height, child_width, depth + 1,
                                                &natural));
        LAYOUT_TRY(layout_node(context, child->id, make_layout(inner.x, inner.y, child_width, pam_maxf(natural, height)),
                               false, depth + 1, output));
    }
    return 0;
}
#endif

static layout_status layout_scroll(layout_context *context, const pam_node *node,
                                   const pam_node *const *node_children, size_t count, pam_layout inner, size_t depth,
                                   pam_u64_map *output) {
    layout_axis axis = layout_boolean(node, PAM_PROP_SCROLL_HORIZONTAL) ? AXIS_HORIZONTAL : AXIS_VERTICAL;
#if PAM_ENGINE_DESKTOP
    if (layout_boolean(node, PAM_PROP_SCROLL_BOTH_AXES)) {
        return layout_scroll_both_axes(context, node, node_children, count, inner, depth, output);
    }
    bool overflowing = false;
    if (layout_classic_auto_gutter(node)) {
        LAYOUT_TRY(scroll_overflows(context, node_children, count, inner, axis, depth, &overflowing));
    }
    layout_pair gutter = layout_scrollbar_gutter_when(node, overflowing);
    inner.x = inner.x + gutter.first;
    inner.width = pam_maxf(inner.width - gutter.first - gutter.second, 0.0f);
    /* A horizontal classic bar takes its height below the content. */
    if (axis == AXIS_HORIZONTAL && overflowing) {
        inner.height = pam_maxf(inner.height - layout_classic_bar_thickness(node), 0.0f);
    }
#endif
    bool fill_viewport = !layout_boolean_false(node, PAM_PROP_SCROLL_FILL_VIEWPORT);
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = node_children[i];
        if (!layout_visible(child)) {
            continue;
        }
        float available_main = axis == AXIS_VERTICAL ? inner.height : inner.width;
        float available_cross = axis == AXIS_VERTICAL ? inner.width : inner.height;
        float natural;
        LAYOUT_TRY(layout_natural_scroll_extent(&context->m, child, axis, available_main, available_cross, depth + 1,
                                                &natural));
        float main = fill_viewport ? pam_maxf(natural, available_main) : natural;
        pam_layout content_frame = inner;
        if (axis == AXIS_VERTICAL) {
            content_frame.width = inner.width;
            content_frame.height = main;
        } else {
            content_frame.width = main;
            content_frame.height = inner.height;
        }
        LAYOUT_TRY(layout_node(context, child->id, content_frame, false, depth + 1, output));
    }
    return 0;
}

static layout_status modal_size(const pam_node *child, uint16_t key, uint16_t percent, uint16_t min_key,
                                uint16_t min_percent, uint16_t max_key, uint16_t max_percent, float available,
                                layout_optf start, layout_optf end, bool intrinsic_available, float intrinsic,
                                float *out) {
    layout_optf value = layout_dimension(child, key, percent, available);
    if (!value.some && start.some && end.some) {
        value = layout_some(pam_maxf(available - start.value - end.value, 0.0f));
    }
    float resolved = value.some ? value.value : intrinsic_available ? intrinsic : available;
    float constrained;
    LAYOUT_TRY(layout_constrained(resolved, layout_dimension(child, min_key, min_percent, available),
                                  layout_dimension(child, max_key, max_percent, available), &constrained));
    *out = pam_minf(constrained, available);
    return 0;
}

static layout_status layout_modal_children(layout_context *context, const pam_node *node,
                                           const pam_node *const *node_children, size_t count, pam_layout inner,
                                           size_t depth, pam_u64_map *output) {
    int64_t presentation = layout_integer_or(node, PAM_PROP_MODAL_PRESENTATION, 2);
    bool dialog = presentation == 2;
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = node_children[i];
        if (!layout_visible(child)) {
            continue;
        }
        if (presentation == 3 && node->id != context->tree->root) {
            pam_layout frame;
            LAYOUT_TRY(sheet_content_frame(context, node, child, inner, depth, &frame));
            LAYOUT_TRY(layout_node(context, child->id, frame, true, depth + 1, output));
            continue;
        }
        if (!dialog) {
            LAYOUT_TRY(layout_node(context, child->id, inner, true, depth + 1, output));
            continue;
        }
        layout_optf left = layout_dimension(child, PAM_PROP_LEFT, PAM_PROP_LEFT_PERCENT, inner.width);
        layout_optf right = layout_dimension(child, PAM_PROP_RIGHT, PAM_PROP_RIGHT_PERCENT, inner.width);
        layout_optf top = layout_dimension(child, PAM_PROP_TOP, PAM_PROP_TOP_PERCENT, inner.height);
        layout_optf bottom = layout_dimension(child, PAM_PROP_BOTTOM, PAM_PROP_BOTTOM_PERCENT, inner.height);
        float width, height;
        if (layout_flex_grow(child) > 0.0f) {
            layout_optf none = layout_none();
            LAYOUT_TRY(modal_size(child, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, PAM_PROP_MIN_WIDTH,
                                  PAM_PROP_MIN_WIDTH_PERCENT, PAM_PROP_MAX_WIDTH, PAM_PROP_MAX_WIDTH_PERCENT,
                                  inner.width, none, none, false, 0.0f, &width));
            LAYOUT_TRY(modal_size(child, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, PAM_PROP_MIN_HEIGHT,
                                  PAM_PROP_MIN_HEIGHT_PERCENT, PAM_PROP_MAX_HEIGHT, PAM_PROP_MAX_HEIGHT_PERCENT,
                                  inner.height, none, none, false, 0.0f, &height));
        } else {
            /* `.unwrap_or(intrinsic_extent(..)?)` evaluates the intrinsic
             * extent eagerly. */
            float intrinsic;
            LAYOUT_TRY(layout_intrinsic_extent(&context->m, child, AXIS_HORIZONTAL, inner.width, inner.height,
                                               depth + 1, &intrinsic));
            LAYOUT_TRY(modal_size(child, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, PAM_PROP_MIN_WIDTH,
                                  PAM_PROP_MIN_WIDTH_PERCENT, PAM_PROP_MAX_WIDTH, PAM_PROP_MAX_WIDTH_PERCENT,
                                  inner.width, left, right, true, intrinsic, &width));
            LAYOUT_TRY(layout_intrinsic_extent(&context->m, child, AXIS_VERTICAL, width, inner.height, depth + 1,
                                               &intrinsic));
            LAYOUT_TRY(modal_size(child, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, PAM_PROP_MIN_HEIGHT,
                                  PAM_PROP_MIN_HEIGHT_PERCENT, PAM_PROP_MAX_HEIGHT, PAM_PROP_MAX_HEIGHT_PERCENT,
                                  inner.height, top, bottom, true, intrinsic, &height));
        }
        LAYOUT_TRY(layout_node(context, child->id,
                               make_layout(inner.x + (inner.width - width) / 2.0f,
                                           inner.y + (inner.height - height) / 2.0f, width, height),
                               false, depth + 1, output));
    }
    return 0;
}

static layout_status layout_host_children(layout_context *context, const pam_node *node,
                                          const pam_node *const *node_children, size_t count, pam_layout inner,
                                          size_t depth, pam_u64_map *output) {
    float route_insets[4];
    bool has_route_insets = false;
    if (node->kind == PAM_KIND_NAVIGATION_HOST) {
        float window[4];
        bool has_window = pam_text_safe_area(window);
        has_route_insets =
            pam_navigation_route_insets(node, has_window ? window : NULL, pam_text_surface_policy(), route_insets);
    }
    const pam_node *active_route = NULL;
    for (size_t i = count; i > 0; i--) {
        if (layout_visible(node_children[i - 1])) {
            active_route = node_children[i - 1];
            break;
        }
    }
#if PAM_ENGINE_DESKTOP
    /* The host draws the tab bar inside the TabHost: scenes take the area
     * the bar leaves free. */
    if (node->kind == PAM_KIND_TAB_HOST) {
        inner = layout_tab_scene_area(node, inner);
    }
#endif
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = node_children[i];
        if (!layout_visible(child)) {
            continue;
        }
        bool sheet = has_route_insets && active_route != NULL && child->id == active_route->id;
        pam_surface_insets_scope scope;
        if (sheet) {
            pam_surface_insets_scope_enter(&scope, route_insets);
        }
        layout_status status = layout_node(context, child->id, inner, true, depth + 1, output);
        if (sheet) {
            pam_surface_insets_scope_exit(&scope);
        }
        LAYOUT_TRY(status);
    }
    return 0;
}

static layout_status layout_drawer(layout_context *context, const pam_node *node,
                                   const pam_node *const *node_children, size_t count, pam_layout inner, size_t depth,
                                   pam_u64_map *output) {
    int64_t drawer_type;
    layout_optf breakpoint = layout_number(node, PAM_PROP_DRAWER_PERMANENT_BREAKPOINT);
    bool permanent = (layout_integer(node, PAM_PROP_DRAWER_TYPE, &drawer_type) && drawer_type == 4) ||
                     (breakpoint.some && breakpoint.value > 0.0f && inner.width >= breakpoint.value);
    layout_optf drawer_width_value = layout_number(node, PAM_PROP_DRAWER_WIDTH);
    if (!drawer_width_value.some) {
        size_t seen = 0;
        for (size_t i = 0; i < count; i++) {
            if (!layout_visible(node_children[i])) {
                continue;
            }
            if (seen == 1) {
                drawer_width_value = layout_number(node_children[i], PAM_PROP_WIDTH);
                break;
            }
            seen++;
        }
    }
    float drawer_width = pam_clampf(layout_unwrap_or(drawer_width_value, inner.width * 0.82f), 0.0f, inner.width);
    float content_width = pam_maxf(inner.width - drawer_width, 0.0f);
    int64_t position_value;
    bool right = layout_integer(node, PAM_PROP_DRAWER_POSITION, &position_value) && position_value == 3;
    size_t position = 0;
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = node_children[i];
        if (!layout_visible(child)) {
            continue;
        }
        pam_layout child_frame = inner;
        if (permanent && position == 0) {
            child_frame.x = right ? inner.x : inner.x + drawer_width;
            child_frame.width = content_width;
        } else if (permanent) {
            child_frame.x = right ? inner.x + content_width : inner.x;
            child_frame.width = drawer_width;
        } else if (position != 0) {
            child_frame.width = drawer_width;
        }
        LAYOUT_TRY(layout_node(context, child->id, child_frame, false, depth + 1, output));
        position++;
    }
    return 0;
}

static layout_status layout_virtual_list(layout_context *context, const pam_node *node, uint64_t id,
                                         pam_layout frame, const pam_node *const *node_children, size_t child_count,
                                         pam_layout inner, size_t depth, pam_u64_map *output) {
    const layout_measure *m = &context->m;
#if PAM_ENGINE_DESKTOP
    bool overflowing = false;
    if (layout_classic_auto_gutter(node)) {
        LAYOUT_TRY(list_overflows(context, node, node_children, child_count, inner, depth, &overflowing));
    }
    layout_pair gutter = layout_scrollbar_gutter_when(node, overflowing);
    inner.x = inner.x + gutter.first;
    inner.width = pam_maxf(inner.width - gutter.first - gutter.second, 0.0f);
#endif
    bool horizontal = layout_boolean(node, PAM_PROP_LIST_HORIZONTAL);
    size_t columns = horizontal ? 1 : (size_t)clamp_i64(layout_integer_or(node, PAM_PROP_LIST_NUM_COLUMNS, 1), 1, 64);
    layout_optf authored_row = layout_number(node, PAM_PROP_LIST_ROW_HEIGHT);
    if (authored_row.some) {
        authored_row.value = pam_maxf(authored_row.value, 1.0f);
    }
    float row_height = layout_unwrap_or(authored_row, LAYOUT_DEFAULT_CONTROL_HEIGHT);
#if PAM_ENGINE_DESKTOP
    /* CSS column-gap/row-gap separate the cells of a vertical list, like a
     * CSS grid of cards. Without them cells touch, as in a FlatList. */
    float column_gap =
        horizontal || columns < 2 ? 0.0f : pam_maxf(number_or(node, PAM_PROP_GRID_COLUMN_GAP, 0.0f), 0.0f);
    float row_gap = horizontal ? 0.0f : pam_maxf(number_or(node, PAM_PROP_GRID_ROW_GAP, 0.0f), 0.0f);
    float cell_width =
        horizontal ? row_height
                   : pam_maxf((inner.width - column_gap * (float)(columns - 1)) / (float)columns, 0.0f);
#else
    float cell_width = horizontal ? row_height : inner.width / (float)columns;
#endif
    layout_mark mark = layout_mark_get(m);
    layout_status status = 0;
    const pam_node **visible_children = layout_alloc(m, child_count, sizeof(*visible_children));
    section_flow sections;
    memset(&sections, 0, sizeof(sections));
    sections.keys = layout_alloc(m, child_count, sizeof(section_ref));
    sections.ends = layout_alloc(m, child_count, sizeof(float));
    size_t *row_starts = layout_alloc(m, child_count + 1, sizeof(size_t));
    if (visible_children == NULL || sections.keys == NULL || sections.ends == NULL || row_starts == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    size_t count = 0;
    for (size_t i = 0; i < child_count; i++) {
        if (layout_visible(node_children[i])) {
            visible_children[count++] = node_children[i];
        }
    }
    section_ref active;
    if (!section_key(node, PAM_PROP_LIST_ACTIVE_SECTION, &active)) {
        active.text = (const uint8_t *)"";
        active.length = 0;
    }
    bool list_unchanged = previous_frame_equals(context->previous, id, frame);
    if (horizontal) {
        float cursor = inner.x;
        for (size_t i = 0; i < count; i++) {
            const pam_node *child = visible_children[i];
            section_ref section;
            bool has_section = section_key(child, PAM_PROP_LIST_SECTION, &section);
            float start = section_flow_start(&sections, has_section ? &section : NULL, cursor, active);
            if (!has_section) {
                cursor = start;
            }
            layout_edges4 margins = layout_cell_margins(child);
            layout_optf width = layout_number(child, PAM_PROP_WIDTH);
            float item_width;
            if (width.some) {
                item_width = width.value + margins.left + margins.right;
            } else if (authored_row.some) {
                item_width = authored_row.value;
            } else {
                float extent;
                if ((status = layout_intrinsic_extent(m, child, AXIS_HORIZONTAL, INFINITY,
                                                      pam_maxf(inner.height - margins.top - margins.bottom, 0.0f),
                                                      depth + 1, &extent)) != 0) {
                    goto done;
                }
                item_width = extent + margins.left + margins.right;
            }
            item_width = pam_maxf(item_width, 1.0f);
            pam_layout item_frame =
                make_layout(start + margins.left, inner.y + margins.top,
                            pam_maxf(item_width - margins.left - margins.right, 0.0f),
                            pam_maxf(inner.height - margins.top - margins.bottom, 0.0f));
            if ((status = layout_node(context, child->id, item_frame, false, depth + 1, output)) != 0) {
                goto done;
            }
            if (has_section) {
                section_flow_advance(&sections, section, start + item_width);
            } else {
                cursor = start + item_width;
            }
        }
        goto done;
    }
    /* Rows are consecutive runs of the visible children. */
    size_t rows = 0, pending = 0;
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = visible_children[i];
        if (pending > 0 && !section_keys_equal(visible_children[i - pending], child)) {
            row_starts[rows++] = i - pending;
            pending = 0;
        }
        if (layout_boolean(child, PAM_PROP_LIST_FULL_SPAN)) {
            if (pending > 0) {
                row_starts[rows++] = i - pending;
                pending = 0;
            }
            row_starts[rows++] = i;
        } else {
            pending++;
            if (pending == columns) {
                row_starts[rows++] = i + 1 - pending;
                pending = 0;
            }
        }
    }
    if (pending > 0) {
        row_starts[rows++] = count - pending;
    }
    row_starts[rows] = count;
    float cursor = inner.y;
    for (size_t r = 0; r < rows; r++) {
        const pam_node *const *row = visible_children + row_starts[r];
        size_t length = row_starts[r + 1] - row_starts[r];
#if PAM_ENGINE_DESKTOP
        if (r > 0) {
            cursor += row_gap;
        }
#endif
        section_ref section;
        bool has_section = section_key(row[0], PAM_PROP_LIST_SECTION, &section);
        float start = section_flow_start(&sections, has_section ? &section : NULL, cursor, active);
        if (!has_section) {
            cursor = start;
        }
        bool full_span = length == 1 && layout_boolean(row[0], PAM_PROP_LIST_FULL_SPAN);
        float row_cell_width = full_span ? inner.width : cell_width;
        layout_optf retained =
            list_unchanged ? retained_row_extent(context, row, length, inner.x, row_cell_width) : layout_none();
        layout_optf authored = layout_none();
        for (size_t c = 0; c < length; c++) {
            layout_optf height = layout_number(row[c], PAM_PROP_HEIGHT);
            if (height.some) {
                layout_edges4 margins = layout_cell_margins(row[c]);
                float value = height.value + margins.top + margins.bottom;
                authored = layout_some(authored.some ? pam_maxf(authored.value, value) : value);
            }
        }
        float item_height;
        if (authored.some) {
            item_height = pam_maxf(authored.value, 0.0f);
        } else if (retained.some) {
            item_height = retained.value;
        } else {
            float tallest = 0.0f;
            bool mounted_empty = false;
            for (size_t c = 0; c < length; c++) {
                const pam_node *child = row[c];
                size_t cell_count;
                const pam_node *const *cell = layout_children_of(m->children, child->id, &cell_count);
                if (cell_count == 0) {
                    continue;
                }
                bool any_visible = false;
                for (size_t g = 0; g < cell_count && !any_visible; g++) {
                    any_visible = layout_visible(cell[g]);
                }
                if (!any_visible) {
                    mounted_empty = true;
                    continue;
                }
                layout_edges4 margins = layout_cell_margins(child);
                float extent;
                if ((status = layout_constrained_intrinsic_extent(
                         m, child, AXIS_VERTICAL, pam_maxf(row_cell_width - margins.left - margins.right, 0.0f),
                         inner.height, depth + 1, &extent)) != 0) {
                    goto done;
                }
                tallest = pam_maxf(tallest, extent + margins.top + margins.bottom);
            }
            if (tallest > 0.0f) {
                item_height = tallest;
            } else if (mounted_empty) {
                item_height = 0.0f;
            } else {
                int64_t placeholder_rows = 1;
                if (length == 1) {
                    placeholder_rows = layout_integer_or(row[0], PAM_PROP_LIST_PLACEHOLDER_ROWS, 1);
                    if (placeholder_rows < 1) {
                        placeholder_rows = 1;
                    }
                }
                item_height = pam_maxf(row_height, 1.0f) * (float)placeholder_rows;
            }
        }
        for (size_t column = 0; column < length; column++) {
            const pam_node *child = row[column];
            layout_edges4 margins = layout_cell_margins(child);
            pam_layout item_frame =
#if PAM_ENGINE_DESKTOP
                make_layout(inner.x + (float)column * (row_cell_width + column_gap) + margins.left, start + margins.top,
#else
                make_layout(inner.x + (float)column * row_cell_width + margins.left, start + margins.top,
#endif
                            pam_maxf(row_cell_width - margins.left - margins.right, 0.0f),
                            pam_maxf(item_height - margins.top - margins.bottom, 0.0f));
            if ((status = layout_node(context, child->id, item_frame, false, depth + 1, output)) != 0) {
                goto done;
            }
        }
        if (has_section) {
            section_flow_advance(&sections, section, start + item_height);
        } else {
            cursor = start + item_height;
        }
    }
done:
    layout_release(m, mark);
    return status;
}

static layout_status layout_flex(layout_context *context, const pam_node *node, const pam_node *const *node_children,
                                 size_t child_count, pam_layout inner, pam_layout padding_box, float gap,
                                 size_t depth, pam_u64_map *output) {
    const layout_measure *m = &context->m;
    int64_t direction;
    layout_axis axis = AXIS_VERTICAL;
    direction = layout_integer_or(node, PAM_PROP_FLEX_DIRECTION, node->kind == PAM_KIND_ROW ? 2 : 1);
    axis = direction == 2 || direction == 4 ? AXIS_HORIZONTAL : AXIS_VERTICAL;
    if (direction == 1) {
        inner = reserve_keyboard_space(context, node, node_children, child_count, inner);
    }
    float column_gap, row_gap;
    LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_GRID_COLUMN_GAP, gap), &column_gap));
    LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_GRID_ROW_GAP, gap), &row_gap));
    float main_gap = axis == AXIS_HORIZONTAL ? column_gap : row_gap;
    float cross_gap = axis == AXIS_HORIZONTAL ? row_gap : column_gap;

    layout_mark mark = layout_mark_get(m);
    layout_status status = 0;
    const pam_node **flow_children = layout_alloc(m, child_count, sizeof(*flow_children));
    const pam_node **ordered_children = layout_alloc(m, child_count, sizeof(*ordered_children));
    const pam_node **absolute_children = layout_alloc(m, child_count, sizeof(*absolute_children));
    float *resolved_main = layout_alloc(m, child_count, sizeof(float));
    size_t *ordered_index = layout_alloc(m, child_count, sizeof(size_t));
    if (flow_children == NULL || ordered_children == NULL || absolute_children == NULL || resolved_main == NULL ||
        ordered_index == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    size_t flow_count = 0, absolute_count = 0;
    for (size_t i = 0; i < child_count; i++) {
        const pam_node *child = node_children[i];
        if (!layout_visible(child) || child->kind == PAM_KIND_MODAL) {
            continue;
        }
        if (layout_out_of_flow(child)) {
            absolute_children[absolute_count++] = child;
        } else {
            flow_children[flow_count++] = child;
        }
    }
    if (!layout_sort_by_order(m, flow_children, flow_count)) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    bool reversed = direction == 3 || direction == 4;
    size_t ordered_count = flow_count;
    for (size_t i = 0; i < flow_count; i++) {
        size_t source = reversed ? flow_count - 1 - i : i;
        ordered_children[i] = flow_children[source];
        ordered_index[i] = source;
    }
    float available_main = axis == AXIS_VERTICAL ? inner.height : inner.width;
    float available_cross = axis == AXIS_VERTICAL ? inner.width : inner.height;
    int64_t wrap_value;
    if (layout_integer(node, PAM_PROP_FLEX_WRAP, &wrap_value) && (wrap_value == 2 || wrap_value == 3)) {
        if ((status = layout_wrapped_children(context, node, ordered_children, ordered_count, inner, axis,
                                              available_main, available_cross, main_gap, cross_gap, depth,
                                              output)) != 0) {
            goto done;
        }
        flow_count = 0;
        ordered_count = 0;
    }
#if PAM_ENGINE_DESKTOP
    if (layout_inline_establishes(m, node, flow_children, flow_count)) {
        if ((status = layout_inline_layout(context, node, inner, depth, output)) != 0) {
            goto done;
        }
        flow_count = 0;
        ordered_count = 0;
    }
#endif
    if ((status = layout_resolved_child_main_sizes(m, node, flow_children, flow_count, axis, available_main,
                                                   available_cross, main_gap, depth + 1, resolved_main)) != 0) {
        goto done;
    }
    float total_gap = main_gap * (float)(flow_count > 0 ? flow_count - 1 : 0);
    float sum = -0.0f;
    for (size_t i = 0; i < flow_count; i++) {
        layout_pair margins = layout_margin_main(flow_children[i], axis);
        sum += resolved_main[i] + margins.first + margins.second;
    }
    float consumed = total_gap + sum;
    size_t auto_count = auto_margin_count_of(flow_children, flow_count, axis);
#if PAM_ENGINE_DESKTOP
    /* Negative when the children overflow (justify-content keeps centring). */
    float free_space = available_main - consumed;
    float auto_margin = auto_count > 0 ? pam_maxf(free_space, 0.0f) / (float)auto_count : 0.0f;
    int64_t justify = layout_justify_content(node, axis);
#else
    float free_space = pam_maxf(available_main - consumed, 0.0f);
    float auto_margin = auto_count > 0 ? free_space / (float)auto_count : 0.0f;
    int64_t justify = layout_integer_or(node, PAM_PROP_JUSTIFY_CONTENT, 1);
#endif
    layout_pair offsets = layout_justify_offsets(justify, auto_count > 0 ? 0.0f : free_space, flow_count, main_gap);
    float cursor = offsets.first;
    float distributed_gap = offsets.second;
#if PAM_ENGINE_DESKTOP
    layout_cross_alignment parent_alignment = layout_cross_alignment_of(layout_align_items(node, axis));
#else
    layout_cross_alignment parent_alignment =
        layout_cross_alignment_of(layout_integer_or(node, PAM_PROP_ALIGN_ITEMS, 4));
#endif
    bool has_baseline_alignment =
        parent_alignment == ALIGN_BASELINE || has_baseline_child(flow_children, flow_count);
    float baseline_target = 0.0f;
    if (axis == AXIS_HORIZONTAL && has_baseline_alignment) {
        for (size_t i = 0; i < flow_count; i++) {
            const pam_node *child = flow_children[i];
            float main = resolved_main[i];
            layout_optf cross_value;
            float cross = 0.0f;
            if (layout_child_cross(child, axis, available_cross, main, &cross_value) == 0 && cross_value.some) {
                cross = cross_value.value;
            } else {
                float intrinsic;
                if (layout_intrinsic_cross(m, child, axis, available_main, available_cross, depth + 1, &intrinsic) ==
                    0) {
                    cross = intrinsic;
                }
            }
            baseline_target = pam_maxf(baseline_target, layout_baseline_from_top(m, child, cross));
        }
    }

    for (size_t k = 0; k < ordered_count; k++) {
        const pam_node *child = ordered_children[k];
        float main = resolved_main[ordered_index[k]];
        layout_pair main_margins = layout_margin_main(child, axis);
        bool auto_before, auto_after;
        layout_auto_margins(child, axis, &auto_before, &auto_after);
        if (auto_before) {
            main_margins.first += auto_margin;
        }
        if (auto_after) {
            main_margins.second += auto_margin;
        }
        layout_pair cross_margins = layout_margin_cross(child, axis);
        layout_cross_alignment alignment = child_alignment(child, axis, parent_alignment);
        layout_optf explicit_cross;
        if ((status = layout_child_cross(child, axis, available_cross, main, &explicit_cross)) != 0) {
            goto done;
        }
        float cross;
        if (explicit_cross.some) {
            cross = explicit_cross.value;
        } else if (alignment == ALIGN_STRETCH) {
            cross = layout_stretched_cross(
                child, axis, pam_maxf(available_cross - cross_margins.first - cross_margins.second, 0.0f),
                available_cross);
        } else {
            float intrinsic;
            if (layout_intrinsic_cross(m, child, axis, axis == AXIS_HORIZONTAL ? main : available_main,
                                       available_cross, depth + 1, &intrinsic) != 0) {
                intrinsic = 0.0f;
            }
            cross = pam_minf(intrinsic, pam_maxf(available_cross - cross_margins.first - cross_margins.second, 0.0f));
        }
        float cross_offset;
        switch (alignment) {
        case ALIGN_CENTER:
#if PAM_ENGINE_DESKTOP
            cross_offset =
                pam_maxf(layout_half(available_cross - cross + cross_margins.first - cross_margins.second), 0.0f);
#else
            cross_offset =
                pam_maxf((available_cross - cross + cross_margins.first - cross_margins.second) / 2.0f, 0.0f);
#endif
            break;
        case ALIGN_END: cross_offset = pam_maxf(available_cross - cross - cross_margins.second, 0.0f); break;
        case ALIGN_BASELINE:
            if (axis == AXIS_HORIZONTAL) {
                cross_offset =
                    pam_maxf(baseline_target - layout_baseline_from_top(m, child, cross) + cross_margins.first, 0.0f);
            } else {
                cross_offset = cross_margins.first;
            }
            break;
        default: cross_offset = cross_margins.first; break;
        }
        cursor += main_margins.first;
        pam_layout child_frame = axis_frame(axis, inner, cursor, cross_offset, main, cross);
        if ((status = layout_node(context, child->id, layout_relative_offset(child, child_frame, inner), false,
                                  depth + 1, output)) != 0) {
            goto done;
        }
        cursor += main + main_margins.second + distributed_gap;
    }

    for (size_t k = 0; k < absolute_count; k++) {
        const pam_node *child = absolute_children[k];
        int64_t position;
        bool fixed = layout_integer(child, PAM_PROP_POSITION_TYPE, &position) && position == 3;
        pam_layout containing = fixed ? context->viewport : padding_box;
        pam_layout content = fixed ? containing : inner;
        layout_optf left = layout_dimension(child, PAM_PROP_LEFT, PAM_PROP_LEFT_PERCENT, containing.width);
        layout_optf top = layout_dimension(child, PAM_PROP_TOP, PAM_PROP_TOP_PERCENT, containing.height);
        layout_optf right = layout_dimension(child, PAM_PROP_RIGHT, PAM_PROP_RIGHT_PERCENT, containing.width);
        layout_optf bottom = layout_dimension(child, PAM_PROP_BOTTOM, PAM_PROP_BOTTOM_PERCENT, containing.height);
        layout_optf explicit_width =
            layout_dimension(child, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, containing.width);
        layout_optf explicit_height =
            layout_dimension(child, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, containing.height);
        float width;
        if (explicit_width.some) {
            width = explicit_width.value;
        } else if (left.some && right.some) {
            width = pam_maxf(containing.width - left.value - right.value, 0.0f);
        } else if (layout_intrinsic_extent(m, child, AXIS_HORIZONTAL, containing.width, containing.height, depth + 1,
                                           &width) != 0) {
            width = 0.0f;
        }
        float height;
        if (explicit_height.some) {
            height = explicit_height.value;
        } else if (top.some && bottom.some) {
            height = pam_maxf(containing.height - top.value - bottom.value, 0.0f);
        } else if (layout_intrinsic_extent(m, child, AXIS_VERTICAL, width, containing.height, depth + 1, &height) !=
                   0) {
            height = 0.0f;
        }
        layout_optf ratio = layout_aspect_ratio(child);
        if (ratio.some) {
            bool width_definite = explicit_width.some || (left.some && right.some);
            bool height_definite = explicit_height.some || (top.some && bottom.some);
            if (width_definite && !height_definite) {
                height = width / ratio.value;
            } else if (height_definite && !width_definite) {
                width = height * ratio.value;
            }
        }
        if ((status = layout_constrained(
                 width, layout_dimension(child, PAM_PROP_MIN_WIDTH, PAM_PROP_MIN_WIDTH_PERCENT, containing.width),
                 layout_dimension(child, PAM_PROP_MAX_WIDTH, PAM_PROP_MAX_WIDTH_PERCENT, containing.width),
                 &width)) != 0) {
            goto done;
        }
        if ((status = layout_constrained(
                 height, layout_dimension(child, PAM_PROP_MIN_HEIGHT, PAM_PROP_MIN_HEIGHT_PERCENT, containing.height),
                 layout_dimension(child, PAM_PROP_MAX_HEIGHT, PAM_PROP_MAX_HEIGHT_PERCENT, containing.height),
                 &height)) != 0) {
            goto done;
        }
        float static_x = layout_absolute_static_offset(child, node, axis, AXIS_HORIZONTAL, content.width, width);
        float static_y = layout_absolute_static_offset(child, node, axis, AXIS_VERTICAL, content.height, height);
        pam_layout child_frame;
        if (left.some) {
            child_frame.x = containing.x + left.value;
        } else if (right.some) {
            child_frame.x = containing.x + containing.width - right.value - width;
        } else {
            child_frame.x = content.x + static_x;
        }
        if (top.some) {
            child_frame.y = containing.y + top.value;
        } else if (bottom.some) {
            child_frame.y = containing.y + containing.height - bottom.value - height;
        } else {
            child_frame.y = content.y + static_y;
        }
        child_frame.width = width;
        child_frame.height = height;
        bool anchored[4] = {left.some, top.some, right.some, bottom.some};
        child_frame = absolute_safe_frame(context, child, child_frame, containing, anchored);
        if ((status = layout_node(context, child->id, child_frame, false, depth + 1, output)) != 0) {
            goto done;
        }
    }
done:
    layout_release(m, mark);
    return status;
}

static layout_status layout_node(layout_context *context, uint64_t id, pam_layout bounds, bool resolve_dimensions,
                                 size_t depth, pam_u64_map *output) {
    context->visited_nodes = context->visited_nodes == SIZE_MAX ? SIZE_MAX : context->visited_nodes + 1;
    if (depth > LAYOUT_MAX_DEPTH) {
        return PAM_LAYOUT_DEPTH_EXCEEDED;
    }
    const pam_node *node = pam_tree_get(context->tree, id);
#if PAM_ENGINE_DESKTOP
    if (node == NULL) {
        node = layout_anonymous_node(context->m.children, id);
    }
#endif
    if (node == NULL) {
        context->m.shared->missing_node = id;
        return PAM_LAYOUT_MISSING_NODE;
    }
    pam_layout frame = bounds;
    if (resolve_dimensions) {
        layout_optf explicit_width = layout_dimension(node, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, bounds.width);
        layout_optf explicit_height = layout_dimension(node, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, bounds.height);
        layout_optf ratio = layout_number(node, PAM_PROP_ASPECT_RATIO);
        if (ratio.some && !(ratio.value > 0.0f)) {
            ratio = layout_none();
        }
        float width, height;
        if (!explicit_width.some && explicit_height.some && ratio.some) {
            width = explicit_height.value * ratio.value;
        } else if (explicit_width.some) {
            width = explicit_width.value;
        } else {
            width = bounds.width;
        }
        if (explicit_width.some && !explicit_height.some && ratio.some) {
            height = explicit_width.value / ratio.value;
        } else if (explicit_height.some) {
            height = explicit_height.value;
        } else {
            height = bounds.height;
        }
        layout_optf max_width = layout_dimension(node, PAM_PROP_MAX_WIDTH, PAM_PROP_MAX_WIDTH_PERCENT, bounds.width);
        layout_optf max_height =
            layout_dimension(node, PAM_PROP_MAX_HEIGHT, PAM_PROP_MAX_HEIGHT_PERCENT, bounds.height);
        LAYOUT_TRY(layout_constrained(
            width, layout_dimension(node, PAM_PROP_MIN_WIDTH, PAM_PROP_MIN_WIDTH_PERCENT, bounds.width), max_width,
            &frame.width));
        LAYOUT_TRY(layout_constrained(
            height, layout_dimension(node, PAM_PROP_MIN_HEIGHT, PAM_PROP_MIN_HEIGHT_PERCENT, bounds.height),
            max_height, &frame.height));
    }
    frame = pam_layout_sanitized(frame);
#if PAM_ENGINE_DESKTOP
    frame = pam_layout_layout_units(frame);
    /* A compositing layer (`will-change: transform`) sits on whole pixels:
     * Chromium snaps the layer origin and paints its content at the exact
     * offsets inside it. */
    if (layout_boolean(node, PAM_PROP_COMPOSITED_LAYER)) {
        frame.x = roundf(frame.x);
        frame.y = roundf(frame.y);
    }
#endif
    keyboard_avoidance keyboard = surface_keyboard_avoidance(node, frame);
    if (keyboard.kind == KEYBOARD_NONE) {
        keyboard = root_keyboard_avoidance(context, node, frame);
    }
    if (keyboard.kind == AVOID_RESIZE) {
        frame.height = frame.height - keyboard.overlap;
    } else if (keyboard.kind == AVOID_POSITION) {
        frame.y = frame.y - keyboard.overlap;
    }
    if (previous_frame_equals(context->previous, id, frame) && context->dirty_path != NULL &&
        pam_u64_map_get(context->dirty_path, id) == NULL) {
        /* Also restored when `output` has the node at another frame: a
         * pass that laid it out elsewhere first (a modal in its parent's
         * flow, before its surface pass) must not leave those frames
         * behind (#702). */
        const pam_map_value *current = pam_u64_map_get(output, id);
        if (current == NULL || !pam_layout_equal(current->layout, frame)) {
            LAYOUT_TRY(restore_previous_subtree(context, id, output));
        }
        return 0;
    }
    LAYOUT_TRY(output_insert(context, output, id, frame));

    size_t child_count;
    const pam_node *const *node_children = layout_children_of(context->m.children, id, &child_count);
    if (child_count == 0) {
        return 0;
    }
#if PAM_ENGINE_DESKTOP
    if (layout_table_role_of(node) == TABLE_ROLE_TABLE) {
        return layout_table_layout(context, node, frame, depth, output);
    }
#endif

    layout_edges4 padding;
    LAYOUT_TRY(layout_paddings(node, &padding));
    layout_edges4 border = layout_border_edges(node);
    pam_layout padding_box = make_layout(frame.x + border.left, frame.y + border.top,
                                         pam_maxf(frame.width - border.left - border.right, 0.0f),
                                         pam_maxf(frame.height - border.top - border.bottom, 0.0f));
    float padding_left = padding.left + border.left;
    float padding_top = padding.top + border.top;
    float padding_right = padding.right + border.right;
    float padding_bottom = padding.bottom + border.bottom;
    layout_edges4 safe = layout_safe_area_padding(node, frame, context->viewport);
    float automatic[4];
    pam_auto_padding(id, automatic);
    padding_left = padding_left + safe.left + automatic[0];
    padding_top = padding_top + safe.top + automatic[1];
    padding_right = padding_right + safe.right + automatic[2];
    padding_bottom = padding_bottom + safe.bottom + automatic[3] +
                     (keyboard.kind == AVOID_PADDING ? keyboard.overlap : 0.0f);
    float gap;
    LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_GAP, 0.0f), &gap));
    pam_layout inner = make_layout(frame.x + padding_left, frame.y + padding_top,
                                   pam_maxf(frame.width - padding_left - padding_right, 0.0f),
                                   pam_maxf(frame.height - padding_top - padding_bottom, 0.0f));
    switch (node->kind) {
    case PAM_KIND_SCROLL: return layout_scroll(context, node, node_children, child_count, inner, depth, output);
    case PAM_KIND_MODAL:
        return layout_modal_children(context, node, node_children, child_count, inner, depth, output);
    case PAM_KIND_REFRESH_CONTROL:
    case PAM_KIND_NAVIGATION_HOST:
    case PAM_KIND_TAB_HOST:
        return layout_host_children(context, node, node_children, child_count, inner, depth, output);
    case PAM_KIND_DRAWER_LAYOUT: return layout_drawer(context, node, node_children, child_count, inner, depth, output);
    case PAM_KIND_VIRTUAL_LIST:
        return layout_virtual_list(context, node, id, frame, node_children, child_count, inner, depth, output);
    default: break;
    }
    if (layout_is_grid(node)) {
        return layout_grid(context, node, node_children, child_count, inner, padding_box, gap, depth, output);
    }
    return layout_flex(context, node, node_children, child_count, inner, padding_box, gap, depth, output);
}

/* ---- presentation surfaces ----------------------------------------------------------- */

static layout_status layout_modal_surface(layout_context *context, const pam_node *modal, pam_layout window,
                                          const float *window_insets, uint32_t policy, pam_u64_map *output) {
    pam_surface surface = pam_modal_surface(modal, window, window_insets, policy);
    pam_surface_insets_scope insets_scope;
    pam_surface_insets_scope_enter(&insets_scope, surface.has_insets ? surface.insets : NULL);
    pam_surface_keyboard_scope keyboard_scope;
    pam_surface_keyboard_scope_enter(&keyboard_scope, modal->id, window.y + window.height);
    context->viewport = surface.viewport;
    context->window_top_inset = window_insets != NULL ? window_insets[1] : 0.0f;
    layout_status status = layout_node(context, modal->id, surface.viewport, false, 0, output);
    context->viewport = window;
    context->window_top_inset = 0.0f;
    pam_surface_keyboard_scope_exit(&keyboard_scope);
    pam_surface_insets_scope_exit(&insets_scope);
    return status;
}

static layout_status layout_modal_surfaces(layout_context *context, pam_u64_map *output) {
    pam_layout window = context->viewport;
    float insets[4];
    bool has_insets = pam_text_safe_area(insets);
    uint32_t policy = pam_text_surface_policy();
    for (uint32_t i = 0; i < context->tree->count; i++) {
        const pam_node *modal = &context->tree->nodes[i];
        if (modal->kind == PAM_KIND_MODAL && layout_visible(modal) && modal->id != context->tree->root) {
            LAYOUT_TRY(layout_modal_surface(context, modal, window, has_insets ? insets : NULL, policy, output));
        }
    }
    return 0;
}

static size_t node_depth(const pam_tree *tree, uint64_t id) {
    size_t depth = 0;
    const pam_node *current = pam_tree_get(tree, id);
    while (current != NULL) {
        if (current->id == tree->root || depth > LAYOUT_MAX_DEPTH) {
            break;
        }
        depth++;
        current = pam_tree_get(tree, current->parent);
    }
    return depth;
}

/* auto_surface_geometry: false when None. */
static bool auto_surface_geometry(const pam_tree *tree, const pam_auto_surface *surface, pam_layout window,
                                  const float window_insets[4], uint32_t policy, pam_layout *viewport,
                                  float insets[4]) {
    if (surface->kind == PAM_AUTO_SURFACE_ROOT) {
        *viewport = window;
        memcpy(insets, window_insets, 4 * sizeof(float));
        return true;
    }
    if (surface->kind == PAM_AUTO_SURFACE_MODAL) {
        const pam_node *modal = pam_tree_get(tree, surface->id);
        if (modal == NULL) {
            return false;
        }
        pam_surface geometry = pam_modal_surface(modal, window, window_insets, policy);
        *viewport = geometry.viewport;
        if (geometry.has_insets) {
            memcpy(insets, geometry.insets, 4 * sizeof(float));
        } else {
            memset(insets, 0, 4 * sizeof(float));
        }
        return true;
    }
    const pam_node *host = pam_tree_get(tree, surface->id);
    if (host == NULL) {
        return false;
    }
    uint64_t modal_id;
    const pam_node *modal = enclosing_modal(tree, host, &modal_id) ? pam_tree_get(tree, modal_id) : NULL;
    float base[4];
    if (modal != NULL) {
        pam_surface geometry = pam_modal_surface(modal, window, window_insets, policy);
        *viewport = geometry.viewport;
        if (geometry.has_insets) {
            memcpy(base, geometry.insets, sizeof(base));
        } else {
            memset(base, 0, sizeof(base));
        }
    } else {
        *viewport = window;
        memcpy(base, window_insets, sizeof(base));
    }
    float route[4];
    if (pam_navigation_route_insets(host, base, policy, route)) {
        memcpy(insets, route, sizeof(route));
    } else {
        memcpy(insets, base, sizeof(base));
    }
    return true;
}

static layout_status relayout_auto_surface(layout_context *context, const pam_auto_surface *surface,
                                           pam_layout window, const float window_insets[4], uint32_t policy,
                                           pam_u64_map *output) {
    const pam_tree *tree = context->tree;
    if (surface->kind == PAM_AUTO_SURFACE_ROOT) {
        return layout_node(context, tree->root, window, true, 0, output);
    }
    if (surface->kind == PAM_AUTO_SURFACE_MODAL) {
        const pam_node *modal = pam_tree_get(tree, surface->id);
        if (modal != NULL) {
            return layout_modal_surface(context, modal, window, window_insets, policy, output);
        }
        return 0;
    }
    const pam_map_value *value = pam_u64_map_get(output, surface->route);
    if (value == NULL) {
        return 0;
    }
    pam_layout frame = value->layout;
    const pam_node *host = pam_tree_get(tree, surface->id);
    if (host == NULL) {
        return 0;
    }
    uint64_t modal_id;
    const pam_node *modal = enclosing_modal(tree, host, &modal_id) ? pam_tree_get(tree, modal_id) : NULL;
    pam_surface geometry;
    const float *scope_insets = window_insets;
    if (modal != NULL) {
        geometry = pam_modal_surface(modal, window, window_insets, policy);
        scope_insets = geometry.has_insets ? geometry.insets : NULL;
    }
    float route[4];
    const float *route_insets = scope_insets;
    if (pam_navigation_route_insets(host, scope_insets, policy, route)) {
        route_insets = route;
    }
    pam_surface_insets_scope insets_scope;
    pam_surface_insets_scope_enter(&insets_scope, route_insets);
    pam_surface_keyboard_scope keyboard_scope;
    if (modal != NULL) {
        pam_surface_keyboard_scope_enter(&keyboard_scope, modal->id, window.y + window.height);
    }
    context->viewport = modal != NULL ? geometry.viewport : window;
    context->window_top_inset = modal != NULL ? window_insets[1] : 0.0f;
    size_t depth = node_depth(tree, surface->route);
    layout_status status = layout_node(context, surface->route, frame, false, depth, output);
    context->viewport = window;
    context->window_top_inset = 0.0f;
    if (modal != NULL) {
        pam_surface_keyboard_scope_exit(&keyboard_scope);
    }
    pam_surface_insets_scope_exit(&insets_scope);
    return status;
}

static layout_status settle_auto_safe_area(layout_context *context, pam_u64_map *output) {
    float window_insets[4];
    if (!pam_text_safe_area(window_insets) || !pam_auto_enabled()) {
        return 0;
    }
    pam_auto_surfaces surfaces;
    if (!pam_auto_surfaces_collect(context->tree, context->m.children, &surfaces)) {
        context->m.shared->out_of_memory = true;
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
    layout_status status = 0;
    uint64_t *containers = malloc((surfaces.count > 0 ? surfaces.count : 1) * sizeof(uint64_t));
    size_t *changed = malloc((surfaces.count > 0 ? surfaces.count : 1) * sizeof(size_t));
    pam_content_rects rects = {NULL, 0, 0};
    if (containers == NULL || changed == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    size_t container_count = 0;
    for (size_t i = 0; i < surfaces.count; i++) {
        if (surfaces.items[i].has_container) {
            containers[container_count++] = surfaces.items[i].container;
        }
    }
    pam_auto_retain(containers, container_count);
    if (container_count == 0) {
        goto done;
    }
    pam_layout window = context->viewport;
    uint32_t policy = pam_text_surface_policy();
    layout_context full = *context;
    full.previous = NULL;
    full.dirty_path = NULL;
    full.visited_nodes = 0;
    full.viewport = window;
    full.window_top_inset = 0.0f;
    for (int round = 0; round < 3; round++) {
        size_t changed_count = 0;
        for (size_t i = 0; i < surfaces.count; i++) {
            const pam_auto_surface *surface = &surfaces.items[i];
            if (!surface->has_container) {
                continue;
            }
            pam_layout viewport;
            float insets[4];
            if (!auto_surface_geometry(context->tree, surface, window, window_insets, policy, &viewport, insets)) {
                continue;
            }
            rects.count = 0;
            if (!pam_auto_content(context->tree, context->m.children, &surfaces, surface, output, viewport, false,
                                  &rects)) {
                status = PAM_LAYOUT_OUT_OF_MEMORY;
                goto done;
            }
            float current[4], clearance[4], next[4];
            pam_auto_padding(surface->container, current);
            pam_auto_clearance(&rects, viewport, clearance);
            pam_auto_settle_padding(current, insets, clearance, surface->edges, next);
            bool moved = false;
            for (int edge = 0; edge < 4; edge++) {
                if (fabsf(next[edge] - current[edge]) > 0.5f) {
                    moved = true;
                }
            }
            if (moved) {
                if (!pam_auto_set_padding(surface->container, next)) {
                    status = PAM_LAYOUT_OUT_OF_MEMORY;
                    goto done;
                }
                changed[changed_count++] = i;
            }
        }
        if (changed_count == 0) {
            break;
        }
        for (size_t k = 0; k < changed_count; k++) {
            if ((status = relayout_auto_surface(&full, &surfaces.items[changed[k]], window, window_insets, policy,
                                                output)) != 0) {
                goto done;
            }
        }
    }
    context->visited_nodes += full.visited_nodes;
done:
    if (status == PAM_LAYOUT_OUT_OF_MEMORY) {
        context->m.shared->out_of_memory = true;
    }
    free(rects.items);
    free(changed);
    free(containers);
    pam_auto_surfaces_free(&surfaces);
    return status;
}

/* ---- entry points ------------------------------------------------------------------------ */

static bool valid_viewport(float width, float height, float text_scale) {
    return pam_finitef(width) && pam_finitef(height) && width > 0.0f && height > 0.0f && pam_finitef(text_scale) &&
           text_scale > 0.0f;
}

static bool finish(layout_status status, layout_shared *shared, pam_layout_error *error) {
    if (shared->out_of_memory) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
    }
    if (error != NULL) {
        error->code = (pam_layout_error_code)status;
        error->node = status == PAM_LAYOUT_MISSING_NODE ? shared->missing_node : 0;
    }
    layout_shared_free(shared);
    return status == 0;
}

#if PAM_ENGINE_DESKTOP
layout_status layout_place(struct layout_context *context, uint64_t id, pam_layout frame, size_t depth,
                           pam_u64_map *output) {
    return layout_node(context, id, frame, false, depth, output);
}

const layout_measure *layout_context_measure(struct layout_context *context) {
    return &context->m;
}

layout_status layout_output_insert(struct layout_context *context, pam_u64_map *output, uint64_t id,
                                   pam_layout frame) {
    return output_insert(context, output, id, frame);
}

/* result.retain(|id, _| *id < inline::ANONYMOUS_BASE): every id from the
 * base up, a node's own included, as the Rust engine does. */
static layout_status drop_anonymous(pam_u64_map *output) {
    size_t count = 0;
    for (uint32_t slot = 0; slot < output->capacity; slot++) {
        count += output->used[slot] && output->keys[slot] >= LAYOUT_ANONYMOUS_BASE;
    }
    if (count == 0) {
        return 0;
    }
    uint64_t *keys = malloc(count * sizeof(uint64_t));
    if (keys == NULL) {
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
    size_t n = 0;
    for (uint32_t slot = 0; slot < output->capacity; slot++) {
        if (output->used[slot] && output->keys[slot] >= LAYOUT_ANONYMOUS_BASE) {
            keys[n++] = output->keys[slot];
        }
    }
    for (size_t i = 0; i < n; i++) {
        pam_u64_map_remove(output, keys[i]);
    }
    free(keys);
    return 0;
}
#endif

static layout_status run_passes(layout_context *context, float width, float height, pam_u64_map *output) {
    LAYOUT_TRY(layout_node(context, context->tree->root, make_layout(0.0f, 0.0f, width, height), true, 0, output));
    LAYOUT_TRY(layout_modal_surfaces(context, output));
#if PAM_ENGINE_DESKTOP
    LAYOUT_TRY(settle_auto_safe_area(context, output));
    return drop_anonymous(output);
#else
    return settle_auto_safe_area(context, output);
#endif
}

static void context_init(layout_context *context, const pam_tree *tree, const pam_children *children,
                         float text_scale, const pam_text_metrics *metrics, layout_shared *shared, float width,
                         float height) {
    memset(context, 0, sizeof(*context));
    context->tree = tree;
    context->m.children = children;
    context->m.text_scale = text_scale;
    context->m.text_metrics = metrics;
    context->m.shared = shared;
    context->viewport = make_layout(0.0f, 0.0f, width, height);
}

bool pam_layout_calculate(const pam_tree *tree, float viewport_width, float viewport_height, float text_scale,
                          const pam_text_metrics *text_metrics, pam_u64_map *out, pam_layout_error *error) {
    layout_shared shared;
    memset(&shared, 0, sizeof(shared));
    if (!valid_viewport(viewport_width, viewport_height, text_scale)) {
        return finish(PAM_LAYOUT_INVALID_DIMENSION, &shared, error);
    }
#if PAM_ENGINE_DESKTOP
    layout_set_window_height(viewport_height);
    layout_table_reset();
#endif
    pam_children children;
    if (!pam_children_build(&children, tree)) {
        shared.out_of_memory = true;
        return finish(PAM_LAYOUT_OUT_OF_MEMORY, &shared, error);
    }
#if PAM_ENGINE_DESKTOP
    bool anonymous_failed;
    struct pam_children_overlay *overlay = layout_anonymous_build(tree, &children, &anonymous_failed);
    if (anonymous_failed) {
        pam_children_free(&children);
        shared.out_of_memory = true;
        return finish(PAM_LAYOUT_OUT_OF_MEMORY, &shared, error);
    }
    children.overlay = overlay;
#endif
    layout_context context;
    context_init(&context, tree, &children, text_scale, text_metrics, &shared, viewport_width, viewport_height);
    layout_status status = run_passes(&context, viewport_width, viewport_height, out);
#if PAM_ENGINE_DESKTOP
    layout_anonymous_free(overlay);
#endif
    pam_children_free(&children);
    return finish(status, &shared, error);
}

bool pam_layout_calculate_incremental(const pam_tree *tree, float viewport_width, float viewport_height,
                                      float text_scale, const pam_text_metrics *text_metrics,
                                      const pam_u64_map *previous, const uint64_t *dirty, size_t dirty_count,
                                      pam_u64_map *out, size_t *visited_nodes, pam_layout_error *error) {
#ifdef PAM_LAYOUT_FULL_ORACLE
    /* Test build (tests/golden/incremental.py): every incremental layout is
     * a full one, the reference the incremental result must equal. */
    (void)previous;
    (void)dirty;
    (void)dirty_count;
    if (visited_nodes != NULL) {
        *visited_nodes = 0;
    }
    pam_u64_map_free(out);
    pam_u64_map_init(out);
    return pam_layout_calculate(tree, viewport_width, viewport_height, text_scale, text_metrics, out, error);
#else
    layout_shared shared;
    memset(&shared, 0, sizeof(shared));
    if (!valid_viewport(viewport_width, viewport_height, text_scale)) {
        return finish(PAM_LAYOUT_INVALID_DIMENSION, &shared, error);
    }
#if PAM_ENGINE_DESKTOP
    layout_set_window_height(viewport_height);
    layout_table_reset();
#endif
    pam_children children;
    if (!pam_children_build(&children, tree)) {
        shared.out_of_memory = true;
        return finish(PAM_LAYOUT_OUT_OF_MEMORY, &shared, error);
    }
#if PAM_ENGINE_DESKTOP
    bool anonymous_failed;
    struct pam_children_overlay *overlay = layout_anonymous_build(tree, &children, &anonymous_failed);
    if (anonymous_failed) {
        pam_children_free(&children);
        shared.out_of_memory = true;
        return finish(PAM_LAYOUT_OUT_OF_MEMORY, &shared, error);
    }
    children.overlay = overlay;
#endif
    layout_status status = 0;
    pam_u64_map dirty_path;
    pam_u64_map_init(&dirty_path);
    uint64_t *pending = NULL;
    pam_map_value marker;
    memset(&marker, 0, sizeof(marker));
    for (size_t i = 0; i < dirty_count && status == 0; i++) {
        uint64_t current = dirty[i];
        for (size_t step = 0; step <= LAYOUT_MAX_DEPTH; step++) {
            if (pam_u64_map_get(&dirty_path, current) != NULL) {
                break;
            }
            if (!pam_u64_map_put(&dirty_path, current, marker)) {
                shared.out_of_memory = true;
                status = PAM_LAYOUT_OUT_OF_MEMORY;
                break;
            }
            const pam_node *node = pam_tree_get(tree, current);
            if (node == NULL) {
                shared.missing_node = current;
                status = PAM_LAYOUT_MISSING_NODE;
                break;
            }
            if (node->parent == 0) {
                break;
            }
            current = node->parent;
        }
    }
    if (status != 0) {
        goto done;
    }
    pam_u64_map_free(out);
    if (!pam_u64_map_clone(out, previous)) {
        shared.out_of_memory = true;
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    size_t capacity = dirty_count + 64, count = 0;
    pending = malloc(capacity * sizeof(uint64_t));
    if (pending == NULL) {
        shared.out_of_memory = true;
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    for (size_t i = 0; i < dirty_count; i++) {
        pending[count++] = dirty[i];
    }
    while (count > 0) {
        uint64_t id = pending[--count];
        pam_u64_map_remove(out, id);
        size_t n;
        const pam_node *const *descendants = layout_children_of(&children, id, &n);
        if (count + n > capacity) {
            size_t next = capacity * 2;
            while (next < count + n) {
                next *= 2;
            }
            uint64_t *grown = realloc(pending, next * sizeof(uint64_t));
            if (grown == NULL) {
                shared.out_of_memory = true;
                status = PAM_LAYOUT_OUT_OF_MEMORY;
                goto done;
            }
            pending = grown;
            capacity = next;
        }
        for (size_t k = 0; k < n; k++) {
            pending[count++] = descendants[k]->id;
        }
    }
    layout_context context;
    context_init(&context, tree, &children, text_scale, text_metrics, &shared, viewport_width, viewport_height);
    context.previous = previous;
    context.dirty_path = &dirty_path;
    status = run_passes(&context, viewport_width, viewport_height, out);
    if (visited_nodes != NULL) {
        *visited_nodes = context.visited_nodes;
    }
done:
    free(pending);
    pam_u64_map_free(&dirty_path);
#if PAM_ENGINE_DESKTOP
    layout_anonymous_free(overlay);
#endif
    pam_children_free(&children);
    return finish(status, &shared, error);
#endif
}

/* ---- safe-area lint ------------------------------------------------------------------------ */

pam_safe_area_violation *pam_layout_safe_area_violations(const pam_tree *tree, const pam_u64_map *layouts,
                                                         float viewport_width, float viewport_height,
                                                         const float insets[4], uint32_t policy, size_t *count) {
    *count = 0;
    pam_children children;
    if (!pam_children_build(&children, tree)) {
        return NULL;
    }
    pam_auto_surfaces surfaces;
    if (!pam_auto_surfaces_collect(tree, &children, &surfaces)) {
        pam_children_free(&children);
        return NULL;
    }
    pam_layout window = make_layout(0.0f, 0.0f, viewport_width, viewport_height);
    pam_content_rects rects = {NULL, 0, 0};
    pam_violations violations = {NULL, 0, 0};
    bool failed = false;
    for (size_t i = 0; i < surfaces.count && !failed; i++) {
        const pam_auto_surface *surface = &surfaces.items[i];
        pam_layout viewport;
        float surface_insets[4];
        if (!auto_surface_geometry(tree, surface, window, insets, policy, &viewport, surface_insets)) {
            continue;
        }
        rects.count = 0;
        failed = !pam_auto_content(tree, &children, &surfaces, surface, layouts, viewport, true, &rects) ||
                 !pam_auto_violations_of(tree, &rects, viewport, surface_insets, surface->edges, &violations);
    }
    free(rects.items);
    pam_auto_surfaces_free(&surfaces);
    pam_children_free(&children);
    if (failed) {
        free(violations.items);
        return NULL;
    }
    /* Stable sort by (node, edge), then dedup. */
    pam_safe_area_violation *items = violations.items;
    for (size_t i = 1; i < violations.count; i++) {
        pam_safe_area_violation key = items[i];
        size_t j = i;
        while (j > 0 && (items[j - 1].node > key.node || (items[j - 1].node == key.node && items[j - 1].edge > key.edge))) {
            items[j] = items[j - 1];
            j--;
        }
        items[j] = key;
    }
    size_t unique = 0;
    for (size_t i = 0; i < violations.count; i++) {
        if (unique == 0 || items[unique - 1].node != items[i].node || items[unique - 1].edge != items[i].edge) {
            items[unique++] = items[i];
        }
    }
    *count = unique;
    if (items == NULL) {
        items = malloc(sizeof(*items));
    }
    return items;
}
