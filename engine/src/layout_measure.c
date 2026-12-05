/* Layout measurement (C port of layout.rs): property helpers, intrinsic
 * extents, flex items and resolution, baselines. Functions keep the Rust
 * names and evaluate every expression in the Rust order (text measurement
 * calls the host, so the order of measurements is observable). */
#include <math.h>
#include <stdlib.h>
#include <string.h>

#include "layout_internal.h"

/* ---- scratch memory --------------------------------------------------------- */

struct layout_block {
    layout_block *next;
    size_t capacity;
    size_t used;
    unsigned char *data;
};

#define LAYOUT_BLOCK_SIZE ((size_t)64 * 1024)

void *layout_alloc(const layout_measure *m, size_t count, size_t size) {
    layout_shared *shared = m->shared;
    if (count != 0 && size > SIZE_MAX / count) {
        shared->out_of_memory = true;
        return NULL;
    }
    size_t bytes = count * size;
    if (bytes > SIZE_MAX - 16) {
        shared->out_of_memory = true;
        return NULL;
    }
    bytes = bytes == 0 ? 16 : (bytes + 15) & ~(size_t)15;
    layout_block *block = shared->current;
    if (block != NULL && block->capacity - block->used >= bytes) {
        void *pointer = block->data + block->used;
        block->used += bytes;
        return pointer;
    }
    layout_block *next = block != NULL ? block->next : shared->head;
    if (next == NULL || next->capacity < bytes) {
        layout_block *fresh = malloc(sizeof(*fresh));
        size_t capacity = bytes > LAYOUT_BLOCK_SIZE ? bytes : LAYOUT_BLOCK_SIZE;
        unsigned char *data = fresh != NULL ? malloc(capacity) : NULL;
        if (data == NULL) {
            free(fresh);
            shared->out_of_memory = true;
            return NULL;
        }
        fresh->capacity = capacity;
        fresh->data = data;
        fresh->next = next;
        if (block != NULL) {
            block->next = fresh;
        } else {
            shared->head = fresh;
        }
        next = fresh;
    }
    next->used = bytes;
    shared->current = next;
    return next->data;
}

layout_mark layout_mark_get(const layout_measure *m) {
    layout_mark mark = {m->shared->current, m->shared->current != NULL ? m->shared->current->used : 0};
    return mark;
}

void layout_release(const layout_measure *m, layout_mark mark) {
    m->shared->current = mark.block;
    if (mark.block != NULL) {
        mark.block->used = mark.used;
    }
}

void layout_shared_free(layout_shared *shared) {
    layout_block *block = shared->head;
    while (block != NULL) {
        layout_block *next = block->next;
        free(block->data);
        free(block);
        block = next;
    }
    shared->head = NULL;
    shared->current = NULL;
}

/* Stable merge sort by (key, secondary). */
bool layout_stable_sort_nodes(const layout_measure *m, const pam_node **nodes, size_t count, const int64_t *keys,
                              const uint32_t *secondary) {
    if (count < 2) {
        return true;
    }
    layout_mark mark = layout_mark_get(m);
    size_t *order = layout_alloc(m, count, sizeof(size_t));
    size_t *buffer = layout_alloc(m, count, sizeof(size_t));
    const pam_node **copy = layout_alloc(m, count, sizeof(*copy));
    if (order == NULL || buffer == NULL || copy == NULL) {
        layout_release(m, mark);
        return false;
    }
    for (size_t i = 0; i < count; i++) {
        order[i] = i;
    }
    for (size_t width = 1; width < count; width *= 2) {
        for (size_t low = 0; low < count; low += 2 * width) {
            size_t middle = low + width < count ? low + width : count;
            size_t high = low + 2 * width < count ? low + 2 * width : count;
            size_t a = low, b = middle, k = low;
            while (a < middle && b < high) {
                size_t x = order[a], y = order[b];
                bool take_b = keys[y] < keys[x] ||
                              (keys[y] == keys[x] && secondary != NULL && secondary[y] < secondary[x]);
                buffer[k++] = take_b ? order[b++] : order[a++];
            }
            while (a < middle) {
                buffer[k++] = order[a++];
            }
            while (b < high) {
                buffer[k++] = order[b++];
            }
        }
        memcpy(order, buffer, count * sizeof(size_t));
    }
    for (size_t i = 0; i < count; i++) {
        copy[i] = nodes[order[i]];
    }
    memcpy(nodes, copy, count * sizeof(*copy));
    layout_release(m, mark);
    return true;
}

const pam_node **layout_flow_children(const layout_measure *m, uint64_t id, bool absolute, size_t *count) {
    size_t n;
    const pam_node *const *items = layout_children_of(m->children, id, &n);
    const pam_node **result = layout_alloc(m, n, sizeof(*result));
    *count = 0;
    if (result == NULL) {
        return NULL;
    }
    for (size_t i = 0; i < n; i++) {
        const pam_node *child = items[i];
        if (layout_visible(child) && child->kind != PAM_KIND_MODAL && layout_out_of_flow(child) == absolute) {
            result[(*count)++] = child;
        }
    }
    return result;
}

/* ---- property helpers ----------------------------------------------------- */

layout_optf layout_dimension(const pam_node *node, uint16_t points, uint16_t percent, float available) {
    layout_optf value = layout_number(node, points);
    if (value.some) {
        return value;
    }
    layout_optf fraction = layout_number(node, percent);
    if (fraction.some && pam_finitef(fraction.value)) {
        return layout_some(available * pam_clampf(fraction.value, 0.0f, 100.0f) / 100.0f);
    }
    return layout_none();
}

layout_status layout_finite_non_negative(float value, float *out) {
    if (pam_finitef(value) && value >= 0.0f) {
        *out = value;
        return 0;
    }
    return PAM_LAYOUT_INVALID_DIMENSION;
}

layout_status layout_finite(float value, float *out) {
    if (pam_finitef(value)) {
        *out = value;
        return 0;
    }
    return PAM_LAYOUT_INVALID_DIMENSION;
}

layout_status layout_constrained(float value, layout_optf minimum, layout_optf maximum, float *out) {
    float result;
    LAYOUT_TRY(layout_finite_non_negative(value, &result));
    if (minimum.some) {
        float bound;
        LAYOUT_TRY(layout_finite_non_negative(minimum.value, &bound));
        result = pam_maxf(result, bound);
    }
    if (maximum.some) {
        float bound;
        LAYOUT_TRY(layout_finite_non_negative(maximum.value, &bound));
        result = pam_minf(result, bound);
    }
    *out = result;
    return 0;
}

static float number_or(const pam_node *node, uint16_t key, float fallback) {
    return layout_unwrap_or(layout_number(node, key), fallback);
}

layout_status layout_paddings(const pam_node *node, layout_edges4 *out) {
    float padding, horizontal, vertical;
    LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_PADDING, 0.0f), &padding));
    LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_HORIZONTAL, padding), &horizontal));
    LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_VERTICAL, padding), &vertical));
    LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_LEFT, horizontal), &out->left));
    LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_TOP, vertical), &out->top));
    LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_RIGHT, horizontal), &out->right));
    LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_BOTTOM, vertical), &out->bottom));
    return 0;
}

static bool valid_border(float value) {
    return pam_finitef(value) && value > 0.0f;
}

static float border_side(const pam_node *node, uint16_t key, float all) {
    layout_optf value = layout_number(node, key);
    if (value.some) {
        return valid_border(value.value) ? value.value : 0.0f;
    }
    return all;
}

#if PAM_ENGINE_DESKTOP
/* In a collapsing table, cells hold half of each grid line and rows none
 * (CSS 2.1 §17.6.2). */
layout_edges4 layout_border_edges(const pam_node *node) {
    layout_edges4 edges;
    if (layout_table_collapsed_edges(node, &edges)) {
        return edges;
    }
    return layout_border_edges_raw(node);
}

layout_edges4 layout_border_edges_raw(const pam_node *node) {
#else
layout_edges4 layout_border_edges(const pam_node *node) {
#endif
    layout_optf width = layout_number(node, PAM_PROP_BORDER_WIDTH);
    float all = width.some && valid_border(width.value) ? width.value : 0.0f;
    layout_edges4 edges = {border_side(node, PAM_PROP_BORDER_LEFT_WIDTH, all),
                           border_side(node, PAM_PROP_BORDER_TOP_WIDTH, all),
                           border_side(node, PAM_PROP_BORDER_RIGHT_WIDTH, all),
                           border_side(node, PAM_PROP_BORDER_BOTTOM_WIDTH, all)};
    return edges;
}

layout_pair layout_margin_main(const pam_node *node, layout_axis axis) {
    float all = number_or(node, PAM_PROP_MARGIN, 0.0f);
    float horizontal = number_or(node, PAM_PROP_MARGIN_HORIZONTAL, all);
    float vertical = number_or(node, PAM_PROP_MARGIN_VERTICAL, all);
    layout_pair pair;
    if (axis == AXIS_VERTICAL) {
        pair.first = number_or(node, PAM_PROP_MARGIN_TOP, vertical);
        pair.second = number_or(node, PAM_PROP_MARGIN_BOTTOM, vertical);
    } else {
        pair.first = number_or(node, PAM_PROP_MARGIN_LEFT, horizontal);
        pair.second = number_or(node, PAM_PROP_MARGIN_RIGHT, horizontal);
    }
    return pair;
}

layout_pair layout_margin_cross(const pam_node *node, layout_axis axis) {
    return layout_margin_main(node, axis == AXIS_VERTICAL ? AXIS_HORIZONTAL : AXIS_VERTICAL);
}

static float finite_or_zero(float value) {
    return pam_finitef(value) ? value : 0.0f;
}

layout_edges4 layout_cell_margins(const pam_node *node) {
    layout_pair vertical = layout_margin_main(node, AXIS_VERTICAL);
    layout_pair horizontal = layout_margin_cross(node, AXIS_VERTICAL);
    layout_edges4 margins = {finite_or_zero(horizontal.first), finite_or_zero(vertical.first),
                             finite_or_zero(horizontal.second), finite_or_zero(vertical.second)};
    return margins;
}

layout_cross_alignment layout_cross_alignment_of(int64_t value) {
    switch (value) {
    case 1: return ALIGN_START;
    case 2: return ALIGN_CENTER;
    case 3: return ALIGN_END;
    case 5: return ALIGN_BASELINE;
    default: return ALIGN_STRETCH;
    }
}

void layout_auto_margins(const pam_node *node, layout_axis axis, bool *before, bool *after) {
    if (axis == AXIS_HORIZONTAL) {
        *before = layout_boolean(node, PAM_PROP_MARGIN_LEFT_AUTO);
        *after = layout_boolean(node, PAM_PROP_MARGIN_RIGHT_AUTO);
    } else {
        *before = layout_boolean(node, PAM_PROP_MARGIN_TOP_AUTO);
        *after = layout_boolean(node, PAM_PROP_MARGIN_BOTTOM_AUTO);
    }
}

bool layout_auto_cross_alignment(const pam_node *node, layout_axis axis, layout_cross_alignment *out) {
    bool before, after;
    layout_auto_margins(node, axis == AXIS_HORIZONTAL ? AXIS_VERTICAL : AXIS_HORIZONTAL, &before, &after);
    if (before && after) {
        *out = ALIGN_CENTER;
    } else if (before) {
        *out = ALIGN_END;
    } else if (after) {
        *out = ALIGN_START;
    } else {
        return false;
    }
    return true;
}

/* auto_cross_alignment(child).unwrap_or_else(align_self or `fallback`) */
static layout_cross_alignment child_alignment(const pam_node *child, layout_axis axis,
                                              layout_cross_alignment fallback) {
    layout_cross_alignment alignment;
    if (layout_auto_cross_alignment(child, axis, &alignment)) {
        return alignment;
    }
    int64_t value;
    if (layout_integer(child, PAM_PROP_ALIGN_SELF, &value)) {
        return layout_cross_alignment_of(value);
    }
    return fallback;
}

layout_pair layout_justify_offsets(int64_t value, float free_space, size_t count, float gap) {
    layout_pair pair = {0.0f, gap};
#if PAM_ENGINE_DESKTOP
    /* CSS: overflowing content (negative free space) stays centred or
     * end-aligned (`center`, `flex-end` are unsafe); the distributed
     * alignments fall back to the start. */
    if (value != 2 && value != 3) {
        free_space = pam_maxf(free_space, 0.0f);
    }
    if (value == 2) {
        pair.first = layout_half(free_space);
#else
    if (value == 2) {
        pair.first = free_space / 2.0f;
#endif
    } else if (value == 3) {
        pair.first = free_space;
    } else if (value == 4 && count > 1) {
        pair.second = gap + free_space / (float)(count - 1);
    } else if (value == 5 && count > 0) {
        float space = free_space / (float)count;
        pair.first = space / 2.0f;
        pair.second = gap + space;
    } else if (value == 6 && count > 0) {
        float space = free_space / (float)(count + 1);
        pair.first = space;
        pair.second = gap + space;
    }
    return pair;
}

typedef enum flex_basis_kind { FLEX_BASIS_NONE = 0, FLEX_BASIS_POINTS, FLEX_BASIS_CONTENT } flex_basis_kind;

static flex_basis_kind explicit_flex_basis(const pam_node *node, float available_main, float *points) {
    layout_optf basis = layout_number(node, PAM_PROP_FLEX_BASIS);
    if (basis.some && pam_finitef(basis.value)) {
        *points = pam_maxf(basis.value, 0.0f);
        return FLEX_BASIS_POINTS;
    }
    layout_optf percent = layout_number(node, PAM_PROP_FLEX_BASIS_PERCENT);
    if (percent.some && pam_finitef(percent.value)) {
        if (pam_finitef(available_main)) {
            *points = pam_maxf(available_main * percent.value / 100.0f, 0.0f);
            return FLEX_BASIS_POINTS;
        }
        return FLEX_BASIS_CONTENT;
    }
    return layout_boolean(node, PAM_PROP_FLEX_BASIS_CONTENT) ? FLEX_BASIS_CONTENT : FLEX_BASIS_NONE;
}

float layout_flex_grow(const pam_node *node) {
    layout_optf grow = layout_number(node, PAM_PROP_FLEX_GROW);
    return pam_maxf(grow.some && pam_finitef(grow.value) ? grow.value : 0.0f, 0.0f);
}

float layout_flex_shrink(const pam_node *node) {
    layout_optf shrink = layout_number(node, PAM_PROP_FLEX_SHRINK);
#if PAM_ENGINE_DESKTOP
    /* A VirtualizedList shrinks by default (React Native ScrollView and
     * FlatList, CSS scroll containers). */
    float fallback = node->kind == PAM_KIND_VIRTUAL_LIST ? 1.0f : 0.0f;
#else
    float fallback = node->kind == PAM_KIND_SCROLL ? 1.0f : 0.0f;
#endif
    return pam_maxf(shrink.some && pam_finitef(shrink.value) ? shrink.value : fallback, 0.0f);
}

static int64_t node_order(const pam_node *node) {
    layout_optf order = layout_number(node, PAM_PROP_GRID_ORDER);
    return order.some && pam_finitef(order.value) ? pam_f32_to_i64(order.value) : 0;
}

bool layout_sort_by_order(const layout_measure *m, const pam_node **children, size_t count) {
    bool any = false;
    for (size_t i = 0; i < count && !any; i++) {
        any = node_order(children[i]) != 0;
    }
    if (!any) {
        return true;
    }
    layout_mark mark = layout_mark_get(m);
    int64_t *keys = layout_alloc(m, count, sizeof(int64_t));
    if (keys == NULL) {
        return false;
    }
    for (size_t i = 0; i < count; i++) {
        keys[i] = node_order(children[i]);
    }
    bool sorted = layout_stable_sort_nodes(m, children, count, keys, NULL);
    layout_release(m, mark);
    return sorted;
}

pam_layout layout_relative_offset(const pam_node *node, pam_layout frame, pam_layout containing) {
    if (layout_integer_or(node, PAM_PROP_POSITION_TYPE, 1) != 1) {
        return frame;
    }
    layout_optf horizontal = layout_dimension(node, PAM_PROP_LEFT, PAM_PROP_LEFT_PERCENT, containing.width);
    if (!horizontal.some) {
        layout_optf right = layout_dimension(node, PAM_PROP_RIGHT, PAM_PROP_RIGHT_PERCENT, containing.width);
        if (right.some) {
            horizontal = layout_some(-right.value);
        }
    }
    layout_optf vertical = layout_dimension(node, PAM_PROP_TOP, PAM_PROP_TOP_PERCENT, containing.height);
    if (!vertical.some) {
        layout_optf bottom = layout_dimension(node, PAM_PROP_BOTTOM, PAM_PROP_BOTTOM_PERCENT, containing.height);
        if (bottom.some) {
            vertical = layout_some(-bottom.value);
        }
    }
    float dx = horizontal.some && pam_finitef(horizontal.value) ? horizontal.value : 0.0f;
    float dy = vertical.some && pam_finitef(vertical.value) ? vertical.value : 0.0f;
    frame.x = frame.x + dx;
    frame.y = frame.y + dy;
    return frame;
}

layout_optf layout_aspect_ratio(const pam_node *node) {
    layout_optf ratio = layout_number(node, PAM_PROP_ASPECT_RATIO);
    if (ratio.some && pam_finitef(ratio.value) && ratio.value > 0.0f) {
        return ratio;
    }
    return layout_none();
}

static layout_optf stretched_aspect_main(const pam_node *parent, const pam_node *child, layout_axis axis,
                                         float available_main, float available_cross) {
    layout_optf ratio = layout_aspect_ratio(child);
    if (!ratio.some) {
        return layout_none();
    }
    layout_optf explicit_main, explicit_cross;
    if (axis == AXIS_VERTICAL) {
        explicit_main = layout_dimension(child, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, available_main);
        explicit_cross = layout_dimension(child, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, available_cross);
    } else {
        explicit_main = layout_dimension(child, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, available_main);
        explicit_cross = layout_dimension(child, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, available_cross);
    }
    if (explicit_main.some || explicit_cross.some || !pam_finitef(available_cross)) {
        return layout_none();
    }
    layout_cross_alignment alignment = child_alignment(
        child, axis, layout_cross_alignment_of(layout_integer_or(parent, PAM_PROP_ALIGN_ITEMS, 4)));
    if (alignment != ALIGN_STRETCH) {
        return layout_none();
    }
    layout_pair margins = layout_margin_cross(child, axis);
    float cross = pam_maxf(available_cross - margins.first - margins.second, 0.0f);
    return layout_some(axis == AXIS_VERTICAL ? cross / ratio.value : cross * ratio.value);
}

static layout_status flex_main_bounds(const pam_node *node, layout_axis axis, float available_main,
                                      float *minimum_out, float *maximum_out) {
    layout_optf raw_minimum, raw_maximum;
    if (axis == AXIS_VERTICAL) {
        raw_minimum = layout_dimension(node, PAM_PROP_MIN_HEIGHT, PAM_PROP_MIN_HEIGHT_PERCENT, available_main);
        raw_maximum = layout_dimension(node, PAM_PROP_MAX_HEIGHT, PAM_PROP_MAX_HEIGHT_PERCENT, available_main);
    } else {
        raw_minimum = layout_dimension(node, PAM_PROP_MIN_WIDTH, PAM_PROP_MIN_WIDTH_PERCENT, available_main);
        raw_maximum = layout_dimension(node, PAM_PROP_MAX_WIDTH, PAM_PROP_MAX_WIDTH_PERCENT, available_main);
    }
    float minimum = 0.0f, maximum = INFINITY;
    if (raw_minimum.some) {
        LAYOUT_TRY(layout_finite_non_negative(raw_minimum.value, &minimum));
    }
    if (raw_maximum.some) {
        LAYOUT_TRY(layout_finite_non_negative(raw_maximum.value, &maximum));
    }
    *minimum_out = minimum;
    *maximum_out = pam_maxf(maximum, minimum);
    return 0;
}

float layout_stretched_cross(const pam_node *child, layout_axis axis, float stretched, float available_cross) {
    layout_optf minimum, maximum;
    if (axis == AXIS_VERTICAL) {
        minimum = layout_dimension(child, PAM_PROP_MIN_WIDTH, PAM_PROP_MIN_WIDTH_PERCENT, available_cross);
        maximum = layout_dimension(child, PAM_PROP_MAX_WIDTH, PAM_PROP_MAX_WIDTH_PERCENT, available_cross);
    } else {
        minimum = layout_dimension(child, PAM_PROP_MIN_HEIGHT, PAM_PROP_MIN_HEIGHT_PERCENT, available_cross);
        maximum = layout_dimension(child, PAM_PROP_MAX_HEIGHT, PAM_PROP_MAX_HEIGHT_PERCENT, available_cross);
    }
    float cross = stretched;
    if (maximum.some && pam_finitef(maximum.value) && maximum.value >= 0.0f) {
        cross = pam_minf(cross, maximum.value);
    }
    if (minimum.some && pam_finitef(minimum.value) && minimum.value >= 0.0f) {
        cross = pam_maxf(cross, minimum.value);
    }
    return cross;
}

layout_status layout_child_cross(const pam_node *node, layout_axis axis, float available_cross, float resolved_main,
                                 layout_optf *out) {
    layout_optf explicit_cross =
        axis == AXIS_VERTICAL ? layout_dimension(node, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, available_cross)
                              : layout_dimension(node, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, available_cross);
    layout_optf ratio = layout_aspect_ratio(node);
    layout_optf resolved = explicit_cross;
    if (ratio.some) {
        resolved = layout_some(axis == AXIS_VERTICAL ? resolved_main * ratio.value : resolved_main / ratio.value);
    }
    if (!resolved.some) {
        *out = layout_none();
        return 0;
    }
    layout_optf minimum, maximum;
    if (axis == AXIS_VERTICAL) {
        minimum = layout_dimension(node, PAM_PROP_MIN_WIDTH, PAM_PROP_MIN_WIDTH_PERCENT, available_cross);
        maximum = layout_dimension(node, PAM_PROP_MAX_WIDTH, PAM_PROP_MAX_WIDTH_PERCENT, available_cross);
    } else {
        minimum = layout_dimension(node, PAM_PROP_MIN_HEIGHT, PAM_PROP_MIN_HEIGHT_PERCENT, available_cross);
        maximum = layout_dimension(node, PAM_PROP_MAX_HEIGHT, PAM_PROP_MAX_HEIGHT_PERCENT, available_cross);
    }
    float value;
    LAYOUT_TRY(layout_constrained(resolved.value, minimum, maximum, &value));
    *out = layout_some(value);
    return 0;
}

float layout_absolute_static_offset(const pam_node *child, const pam_node *parent, layout_axis parent_axis,
                                    layout_axis target_axis, float available, float child_size) {
    float free_space = pam_maxf(available - child_size, 0.0f);
    if (parent_axis == target_axis) {
        return layout_justify_offsets(layout_integer_or(parent, PAM_PROP_JUSTIFY_CONTENT, 1), free_space, 1, 0.0f)
            .first;
    }
    int64_t value;
    layout_cross_alignment alignment =
        layout_integer(child, PAM_PROP_ALIGN_SELF, &value)
            ? layout_cross_alignment_of(value)
            : layout_cross_alignment_of(layout_integer_or(parent, PAM_PROP_ALIGN_ITEMS, 4));
    switch (alignment) {
#if PAM_ENGINE_DESKTOP
    case ALIGN_CENTER: return layout_half(free_space);
#else
    case ALIGN_CENTER: return free_space / 2.0f;
#endif
    case ALIGN_END: return free_space;
    default: return 0.0f;
    }
}

bool layout_safe_area_edges(const pam_node *node, float window[4], bool enabled[4]) {
    if (node->kind != PAM_KIND_SAFE_AREA_VIEW) {
        return false;
    }
    if (!pam_text_safe_area(window)) {
        return false;
    }
    enabled[0] = !layout_boolean_false(node, PAM_PROP_SAFE_AREA_LEFT);
    enabled[1] = !layout_boolean_false(node, PAM_PROP_SAFE_AREA_TOP);
    enabled[2] = !layout_boolean_false(node, PAM_PROP_SAFE_AREA_RIGHT);
    enabled[3] = !layout_boolean_false(node, PAM_PROP_SAFE_AREA_BOTTOM_EDGE);
    return true;
}

static float overlap_of(float inset, float distance) {
    return pam_clampf(inset - pam_maxf(distance, 0.0f), 0.0f, inset);
}

layout_edges4 layout_safe_area_padding(const pam_node *node, pam_layout frame, pam_layout viewport) {
    layout_edges4 result = {0.0f, 0.0f, 0.0f, 0.0f};
    float window[4];
    bool enabled[4];
    if (!layout_safe_area_edges(node, window, enabled)) {
        return result;
    }
    float left = overlap_of(window[0], frame.x - viewport.x);
    float top = overlap_of(window[1], frame.y - viewport.y);
    float right = overlap_of(window[2], viewport.x + viewport.width - (frame.x + frame.width));
    float bottom = overlap_of(window[3], viewport.y + viewport.height - (frame.y + frame.height));
    result.left = enabled[0] ? left : 0.0f;
    result.top = enabled[1] ? top : 0.0f;
    result.right = enabled[2] ? right : 0.0f;
    result.bottom = enabled[3] ? bottom : 0.0f;
    return result;
}

bool layout_is_grid(const pam_node *node) {
    return layout_integer_or(node, PAM_PROP_GRID_COLUMNS, 0) > 0 || pam_node_get(node, PAM_PROP_GRID_TEMPLATE) != NULL
#if PAM_ENGINE_DESKTOP
           || pam_node_get(node, PAM_PROP_GRID_TRACKS) != NULL
#endif
        ;
}

#if PAM_ENGINE_DESKTOP
/* resolved_grid_widths: the column widths of a grid; GridTracks (when the
 * plan is not responsive) or equal columns. `widths` holds `columns`. */
layout_status layout_resolved_grid_widths(const pam_node *node, size_t columns, float available, bool responsive,
                                          float *widths) {
    const pam_value *value = pam_node_get(node, PAM_PROP_GRID_TRACKS);
    if (!responsive && value != NULL) {
        if (value->tag != PAM_VALUE_STRING) {
            return PAM_LAYOUT_INVALID_GRID_TEMPLATE;
        }
        layout_grid_tracks tracks;
        if (!layout_grid_tracks_parse(value->u.bytes, value->length, &tracks)) {
            return PAM_LAYOUT_INVALID_GRID_TEMPLATE;
        }
        if (tracks.count == columns) {
            layout_grid_tracks_widths(&tracks, available, widths);
            return 0;
        }
        /* GridMinColumnWidth may reduce the original count at a smaller
         * viewport. */
        if (number_or(node, PAM_PROP_GRID_MIN_COLUMN_WIDTH, 0.0f) <= 0.0f) {
            return PAM_LAYOUT_INVALID_GRID_TEMPLATE;
        }
    }
    float width = pam_maxf(available, 0.0f) / (float)columns;
    for (size_t i = 0; i < columns; i++) {
        widths[i] = width;
    }
    return 0;
}

/* track_widths[first..first + count].iter().sum::<f32>() */
float layout_track_sum(const float *widths, size_t first, size_t count) {
    float sum = -0.0f;
    for (size_t i = 0; i < count; i++) {
        sum += widths[first + i];
    }
    return sum;
}
#endif

static int64_t clamp_i64(int64_t value, int64_t minimum, int64_t maximum) {
    return value < minimum ? minimum : value > maximum ? maximum : value;
}

layout_status layout_resolved_grid_plan(const pam_node *node, float width, float fallback_gap,
                                        layout_grid_plan *out) {
    size_t maximum;
    float gap, row_gap;
    const pam_value *wire = pam_node_get(node, PAM_PROP_GRID_TEMPLATE);
    out->has_level = false;
    out->level = 0;
    if (wire != NULL && wire->tag == PAM_VALUE_STRING) {
        pam_grid_template tpl;
        if (pam_grid_template_parse(&tpl, wire->length > 0 ? wire->u.bytes : (const uint8_t *)"", wire->length) !=
            PAM_GRID_TEMPLATE_OK) {
            return PAM_LAYOUT_INVALID_GRID_TEMPLATE;
        }
        size_t level;
        pam_grid_breakpoint plan;
        if (pam_grid_template_resolve(&tpl, width, &level, &plan) != PAM_GRID_TEMPLATE_OK) {
            return PAM_LAYOUT_INVALID_GRID_TEMPLATE;
        }
        maximum = plan.columns;
        gap = plan.column_gap;
        row_gap = plan.row_gap;
        out->has_level = true;
        out->level = level;
    } else if (wire != NULL) {
        return PAM_LAYOUT_INVALID_GRID_TEMPLATE;
    } else {
#if PAM_ENGINE_DESKTOP
        const pam_value *tracks_value = pam_node_get(node, PAM_PROP_GRID_TRACKS);
        if (tracks_value != NULL) {
            layout_grid_tracks tracks;
            if (tracks_value->tag != PAM_VALUE_STRING ||
                !layout_grid_tracks_parse(tracks_value->u.bytes, tracks_value->length, &tracks)) {
                return PAM_LAYOUT_INVALID_GRID_TEMPLATE;
            }
            maximum = tracks.count;
        } else
#endif
        maximum = (size_t)clamp_i64(layout_integer_or(node, PAM_PROP_GRID_COLUMNS, 12), 1, 64);
        LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_GRID_COLUMN_GAP, fallback_gap), &gap));
        LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_GRID_ROW_GAP, fallback_gap), &row_gap));
    }
    float minimum;
    LAYOUT_TRY(layout_finite_non_negative(number_or(node, PAM_PROP_GRID_MIN_COLUMN_WIDTH, 0.0f), &minimum));
    out->column_gap = gap;
    out->row_gap = row_gap;
    if (minimum == 0.0f) {
        out->columns = maximum;
        return 0;
    }
    size_t fitting = pam_f32_to_usize(floorf((pam_maxf(width, 0.0f) + gap) / (minimum + gap)));
    out->columns = fitting < 1 ? 1 : fitting > maximum ? maximum : fitting;
    return 0;
}

int64_t layout_responsive_grid_value(const pam_node *node, float width, layout_grid_value value, int64_t fallback,
                                     bool has_level, size_t level) {
    static const uint16_t span_keys[6] = {PAM_PROP_GRID_SPAN,    PAM_PROP_GRID_SPAN_SM, PAM_PROP_GRID_SPAN_MD,
                                          PAM_PROP_GRID_SPAN_LG, PAM_PROP_GRID_SPAN_XL, PAM_PROP_GRID_SPAN2XL};
    static const uint16_t offset_keys[6] = {PAM_PROP_GRID_OFFSET,    PAM_PROP_GRID_OFFSET_SM,
                                            PAM_PROP_GRID_OFFSET_MD, PAM_PROP_GRID_OFFSET_LG,
                                            PAM_PROP_GRID_OFFSET_XL, PAM_PROP_GRID_OFFSET2XL};
    static const uint16_t order_keys[6] = {PAM_PROP_GRID_ORDER,    PAM_PROP_GRID_ORDER_SM, PAM_PROP_GRID_ORDER_MD,
                                           PAM_PROP_GRID_ORDER_LG, PAM_PROP_GRID_ORDER_XL, PAM_PROP_GRID_ORDER2XL};
    const uint16_t *keys = value == GRID_SPAN ? span_keys : value == GRID_OFFSET ? offset_keys : order_keys;
    if (!has_level) {
        level = width >= 1600.0f ? 4 : width >= 1200.0f ? 3 : width >= 840.0f ? 2 : width >= 600.0f ? 1 : 0;
    }
    for (size_t index = level + 1; index > 0; index--) {
        int64_t found;
        if (layout_integer(node, keys[index - 1], &found)) {
            return found;
        }
    }
    return fallback;
}

bool layout_sort_grid_children(const layout_measure *m, const pam_node **children, size_t count, float width,
                               const layout_grid_plan *plan) {
    if (count < 2) {
        return true;
    }
    layout_mark mark = layout_mark_get(m);
    int64_t *keys = layout_alloc(m, count, sizeof(int64_t));
    uint32_t *indices = layout_alloc(m, count, sizeof(uint32_t));
    if (keys == NULL || indices == NULL) {
        layout_release(m, mark);
        return false;
    }
    for (size_t i = 0; i < count; i++) {
        keys[i] = layout_responsive_grid_value(children[i], width, GRID_ORDER, 0, plan->has_level, plan->level);
        indices[i] = children[i]->index;
    }
    bool sorted = layout_stable_sort_nodes(m, children, count, keys, indices);
    layout_release(m, mark);
    return sorted;
}

/* ---- intrinsic measurement ------------------------------------------------- */

static bool empty_container_is_box(const pam_node *node) {
    switch (node->kind) {
    case PAM_KIND_COLUMN:
    case PAM_KIND_ROW:
    case PAM_KIND_VIEW:
    case PAM_KIND_PRESSABLE:
    case PAM_KIND_SAFE_AREA_VIEW:
    case PAM_KIND_KEYBOARD_AVOIDING_VIEW: return true;
    default: return false;
    }
}

static bool content_sized(const pam_node *node) {
    switch (node->kind) {
    case PAM_KIND_SCREEN:
    case PAM_KIND_COLUMN:
    case PAM_KIND_ROW:
    case PAM_KIND_VIEW:
    case PAM_KIND_PRESSABLE:
    case PAM_KIND_IMAGE_BACKGROUND:
    case PAM_KIND_KEYBOARD_AVOIDING_VIEW:
    case PAM_KIND_SAFE_AREA_VIEW:
    case PAM_KIND_INPUT_ACCESSORY_VIEW:
    case PAM_KIND_NAVIGATION_HOST:
    case PAM_KIND_TAB_HOST: return true;
    case PAM_KIND_CUSTOM_VIEW: {
        static const char grid[] = "pam.mobile_ui.grid";
        const pam_value *name = pam_node_get(node, PAM_PROP_HOST_NAME);
        return !(name != NULL && name->tag == PAM_VALUE_STRING && name->length == sizeof(grid) - 1 &&
                 memcmp(name->u.bytes, grid, sizeof(grid) - 1) == 0);
    }
    default: return false;
    }
}

static bool percent_sized_placeholder(const pam_node *node, layout_axis axis) {
    layout_optf percent = layout_number(node, axis == AXIS_VERTICAL ? PAM_PROP_HEIGHT_PERCENT : PAM_PROP_WIDTH_PERCENT);
    if (!(percent.some && pam_finitef(percent.value))) {
        return false;
    }
    switch (node->kind) {
    case PAM_KIND_IMAGE:
    case PAM_KIND_IMAGE_BACKGROUND:
    case PAM_KIND_VIEW:
    case PAM_KIND_COLUMN:
    case PAM_KIND_ROW:
    case PAM_KIND_PRESSABLE: return true;
    default: return false;
    }
}

static layout_axis flow_axis_of(const pam_node *node, int64_t *direction_out) {
    int64_t direction = layout_integer_or(node, PAM_PROP_FLEX_DIRECTION, node->kind == PAM_KIND_ROW ? 2 : 1);
    if (direction_out != NULL) {
        *direction_out = direction;
    }
    return direction == 2 || direction == 4 ? AXIS_HORIZONTAL : AXIS_VERTICAL;
}

static bool wraps(const pam_node *node) {
    int64_t wrap;
    return layout_integer(node, PAM_PROP_FLEX_WRAP, &wrap) && (wrap == 2 || wrap == 3);
}

static bool any_baseline(const pam_node *const *children, size_t count) {
    for (size_t i = 0; i < count; i++) {
        int64_t value;
        if (layout_integer(children[i], PAM_PROP_ALIGN_SELF, &value) &&
            layout_cross_alignment_of(value) == ALIGN_BASELINE) {
            return true;
        }
    }
    return false;
}

static layout_status wrapped_intrinsic_cross(const layout_measure *m, const pam_node *const *children, size_t count,
                                             const pam_node *parent, layout_axis flow_axis, float available_main,
                                             float available_width, float available_height, float main_gap,
                                             float cross_gap, size_t depth, float *out);

static layout_status grid_intrinsic_height(const layout_measure *m, const pam_node *node,
                                           const pam_node *const *node_children, size_t count, float width,
                                           float available_height, size_t depth, float *out);

static layout_status unconstrained_natural_scroll_extent(const layout_measure *m, const pam_node *node,
                                                         layout_axis axis, float available_main,
                                                         float available_cross, size_t depth, float *out) {
    if (depth > LAYOUT_MAX_DEPTH) {
        return PAM_LAYOUT_DEPTH_EXCEEDED;
    }
    layout_optf explicit_main = layout_number(node, axis == AXIS_VERTICAL ? PAM_PROP_HEIGHT : PAM_PROP_WIDTH);
    if (explicit_main.some) {
        return layout_finite_non_negative(explicit_main.value, out);
    }
    if (layout_is_grid(node)) {
        return layout_intrinsic_extent(m, node, axis, axis == AXIS_VERTICAL ? available_cross : available_main,
                                       axis == AXIS_VERTICAL ? available_main : available_cross, depth + 1, out);
    }
    layout_mark mark = layout_mark_get(m);
    layout_status status = 0;
    size_t count;
    const pam_node **visible_children = layout_flow_children(m, node->id, false, &count);
    if (visible_children == NULL) {
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
    if (count == 0) {
        status = layout_intrinsic_extent(m, node, axis, axis == AXIS_VERTICAL ? available_cross : INFINITY,
                                         axis == AXIS_VERTICAL ? available_main : available_cross, depth + 1, out);
        goto done;
    }
    layout_axis node_axis = flow_axis_of(node, NULL);
    float all_padding, horizontal_padding, vertical_padding, padding_before, padding_after;
    if ((status = layout_finite_non_negative(number_or(node, PAM_PROP_PADDING, 0.0f), &all_padding)) != 0 ||
        (status = layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_HORIZONTAL, all_padding),
                                             &horizontal_padding)) != 0 ||
        (status = layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_VERTICAL, all_padding),
                                             &vertical_padding)) != 0) {
        goto done;
    }
    if (axis == AXIS_VERTICAL) {
        status = layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_TOP, vertical_padding), &padding_before);
    } else {
        status =
            layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_LEFT, horizontal_padding), &padding_before);
    }
    if (status != 0) {
        goto done;
    }
    if (axis == AXIS_VERTICAL) {
        status = layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_BOTTOM, vertical_padding), &padding_after);
    } else {
        status =
            layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_RIGHT, horizontal_padding), &padding_after);
    }
    if (status != 0) {
        goto done;
    }
    layout_edges4 border = layout_border_edges(node);
    if (axis == AXIS_VERTICAL) {
        padding_before = padding_before + border.top;
        padding_after = padding_after + border.bottom;
    } else {
        padding_before = padding_before + border.left;
        padding_after = padding_after + border.right;
    }
    float cross_padding, first_cross, second_cross;
    if (axis == AXIS_VERTICAL) {
        if ((status = layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_LEFT, horizontal_padding),
                                                 &first_cross)) != 0 ||
            (status = layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_RIGHT, horizontal_padding),
                                                 &second_cross)) != 0) {
            goto done;
        }
        cross_padding = first_cross + second_cross + border.left + border.right;
    } else {
        if ((status = layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_TOP, vertical_padding),
                                                 &first_cross)) != 0 ||
            (status = layout_finite_non_negative(number_or(node, PAM_PROP_PADDING_BOTTOM, vertical_padding),
                                                 &second_cross)) != 0) {
            goto done;
        }
        cross_padding = first_cross + second_cross + border.top + border.bottom;
    }
    layout_optf own = layout_number(node, axis == AXIS_VERTICAL ? PAM_PROP_WIDTH : PAM_PROP_HEIGHT);
    float own_cross = own.some && pam_finitef(own.value) && own.value >= 0.0f ? own.value : available_cross;
    float inner_cross = pam_maxf(own_cross - cross_padding, 0.0f);
    if (wraps(node) && node_axis != axis) {
        float gap, column_gap, row_gap;
        if ((status = layout_finite_non_negative(number_or(node, PAM_PROP_GAP, 0.0f), &gap)) != 0 ||
            (status = layout_finite_non_negative(number_or(node, PAM_PROP_GRID_COLUMN_GAP, gap), &column_gap)) !=
                0 ||
            (status = layout_finite_non_negative(number_or(node, PAM_PROP_GRID_ROW_GAP, gap), &row_gap)) != 0) {
            goto done;
        }
        float main_gap = node_axis == AXIS_HORIZONTAL ? column_gap : row_gap;
        float cross_gap = node_axis == AXIS_HORIZONTAL ? row_gap : column_gap;
        float width = axis == AXIS_VERTICAL ? inner_cross : INFINITY;
        float height = axis == AXIS_VERTICAL ? INFINITY : inner_cross;
        float content;
        if ((status = wrapped_intrinsic_cross(m, visible_children, count, node, node_axis, inner_cross, width, height,
                                              main_gap, cross_gap, depth + 1, &content)) != 0) {
            goto done;
        }
        status = layout_finite_non_negative(padding_before + content + padding_after, out);
        goto done;
    }
    if (axis == AXIS_VERTICAL && node_axis == AXIS_HORIZONTAL) {
#if PAM_ENGINE_DESKTOP
        /* A row in a vertical scroller is as tall as its children at the
         * widths the row gives them (CSS block layout). */
        status = layout_intrinsic_extent(m, node, axis, available_cross, available_main, depth + 1, out);
#else
        status = layout_intrinsic_extent(m, node, axis, own_cross, available_main, depth, out);
#endif
        goto done;
    }
    float *extents = layout_alloc(m, count, sizeof(float));
    if (extents == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    float grow_total = 0.0f, grow_unit = 0.0f, fixed_extent = 0.0f;
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = visible_children[i];
        float child_cross;
#if PAM_ENGINE_DESKTOP
        if (false) {
#else
        if (axis == AXIS_VERTICAL) {
#endif
            layout_pair margins = layout_margin_cross(child, AXIS_VERTICAL);
            layout_optf width = layout_dimension(child, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, inner_cross);
            float resolved = width.some ? width.value : pam_maxf(inner_cross - margins.first - margins.second, 0.0f);
            layout_optf maximum = layout_dimension(child, PAM_PROP_MAX_WIDTH, PAM_PROP_MAX_WIDTH_PERCENT, inner_cross);
            if ((status = layout_constrained(resolved, layout_number(child, PAM_PROP_MIN_WIDTH), maximum,
                                             &child_cross)) != 0) {
                goto done;
            }
        } else {
            child_cross = inner_cross;
        }
        float extent;
        if ((status = layout_natural_scroll_extent(m, child, axis, available_main, child_cross, depth + 1,
                                                   &extent)) != 0) {
            goto done;
        }
        layout_pair margins = layout_margin_main(child, axis);
        extents[i] = extent + margins.first + margins.second;
        float grow = pam_maxf(number_or(child, PAM_PROP_FLEX_GROW, 0.0f), 0.0f);
        if (grow > 0.0f) {
            grow_total += grow;
            grow_unit = pam_maxf(grow_unit, (extent + margins.first + margins.second) / grow);
        } else {
            fixed_extent += extent + margins.first + margins.second;
        }
    }
    float content;
    if (node_axis == axis) {
        float gap;
        if ((status = layout_finite(number_or(node, PAM_PROP_GAP, 0.0f), &gap)) != 0) {
            goto done;
        }
        float main;
        if (axis == AXIS_HORIZONTAL && grow_total > 0.0f) {
            main = fixed_extent + grow_unit * grow_total;
        } else {
            main = -0.0f;
            for (size_t i = 0; i < count; i++) {
                main += extents[i];
            }
        }
        content = main + gap * (float)(count - 1);
    } else {
        content = 0.0f;
        for (size_t i = 0; i < count; i++) {
            content = pam_maxf(content, extents[i]);
        }
    }
    status = layout_finite_non_negative(padding_before + content + padding_after, out);
done:
    layout_release(m, mark);
    return status;
}

layout_status layout_natural_scroll_extent(const layout_measure *m, const pam_node *node, layout_axis axis,
                                           float available_main, float available_cross, size_t depth, float *out) {
    float extent;
    LAYOUT_TRY(unconstrained_natural_scroll_extent(m, node, axis, available_main, available_cross, depth, &extent));
    layout_optf minimum = layout_number(node, axis == AXIS_VERTICAL ? PAM_PROP_MIN_HEIGHT : PAM_PROP_MIN_WIDTH);
    layout_optf maximum = layout_number(node, axis == AXIS_VERTICAL ? PAM_PROP_MAX_HEIGHT : PAM_PROP_MAX_WIDTH);
    return layout_constrained(extent, minimum, maximum, out);
}

static float padding_extent_of(layout_axis axis, layout_edges4 padding) {
    return axis == AXIS_VERTICAL ? padding.top + padding.bottom : padding.left + padding.right;
}

#if PAM_ENGINE_DESKTOP
/* The `max_height_scroller` branch of intrinsic_extent: a vertical scroller
 * with a CSS max-height (or a content-sized list, capped by the window)
 * follows its content. */
static layout_status max_height_scroller_extent(const layout_measure *m, const pam_node *node,
                                                const pam_node *const *node_children, size_t count,
                                                bool window_capped_list, float inner_width, float padding_top,
                                                float padding_bottom, size_t depth, float *out) {
    bool list = node->kind == PAM_KIND_VIRTUAL_LIST;
    int64_t columns_value = list ? layout_integer_or(node, PAM_PROP_LIST_NUM_COLUMNS, 1) : 1;
    size_t columns = (size_t)(columns_value < 1 ? 1 : columns_value > 64 ? 64 : columns_value);
    float estimate = number_or(node, PAM_PROP_LIST_ROW_HEIGHT, LAYOUT_DEFAULT_CONTROL_HEIGHT);
    float row_gap = list ? pam_maxf(number_or(node, PAM_PROP_GRID_ROW_GAP, 0.0f), 0.0f) : 0.0f;
    layout_pair gutter = layout_scrollbar_gutter(node);
    float width = pam_maxf((inner_width - gutter.first - gutter.second) / (float)columns, 0.0f);
    float window = layout_window_height();
    float content = 0.0f;
    size_t index = 0;
    for (size_t start = 0; start < count; start += columns, index++) {
        size_t end = start + columns < count ? start + columns : count;
        float tallest = 0.0f;
        for (size_t i = start; i < end; i++) {
            const pam_node *child = node_children[i];
            size_t cells;
            float extent;
            if (list && (layout_children_of(m->children, child->id, &cells) == NULL || cells == 0) &&
                !layout_number(child, PAM_PROP_HEIGHT).some) {
                extent = estimate;
            } else {
                LAYOUT_TRY(layout_constrained_intrinsic_extent(m, child, AXIS_VERTICAL, width, INFINITY, depth + 1,
                                                               &extent));
            }
            tallest = pam_maxf(tallest, extent);
        }
        content += tallest + (index > 0 ? row_gap : 0.0f);
        if (window_capped_list && content >= window) {
            break; /* rows past the window cannot change the height */
        }
    }
    float extent = content + padding_top + padding_bottom;
    if (window_capped_list) {
        extent = pam_minf(extent, window);
    }
    return layout_finite_non_negative(extent, out);
}
#endif

layout_status layout_intrinsic_extent(const layout_measure *m, const pam_node *node, layout_axis requested_axis,
                                      float available_width, float available_height, size_t depth, float *out) {
    if (depth > LAYOUT_MAX_DEPTH) {
        return PAM_LAYOUT_DEPTH_EXCEEDED;
    }
    layout_optf explicit_size =
        layout_number(node, requested_axis == AXIS_VERTICAL ? PAM_PROP_HEIGHT : PAM_PROP_WIDTH);
    if (explicit_size.some) {
        return layout_finite_non_negative(explicit_size.value, out);
    }
#if PAM_ENGINE_DESKTOP
    if (layout_table_role_of(node) == TABLE_ROLE_TABLE) {
        return layout_table_intrinsic(m, node, requested_axis, available_width, depth, out);
    }
#endif
    layout_optf ratio = layout_aspect_ratio(node);
    if (ratio.some) {
        layout_optf derived = layout_none();
        if (requested_axis == AXIS_VERTICAL) {
            layout_optf width = layout_number(node, PAM_PROP_WIDTH);
            if (!width.some) {
                layout_optf percent = layout_number(node, PAM_PROP_WIDTH_PERCENT);
                if (percent.some && pam_finitef(percent.value)) {
                    width = layout_some(available_width);
                }
            }
            if (width.some) {
                derived = layout_some(width.value / ratio.value);
            }
        } else {
            layout_optf height = layout_number(node, PAM_PROP_HEIGHT);
            if (height.some) {
                derived = layout_some(height.value * ratio.value);
            }
        }
        if (derived.some && pam_finitef(derived.value)) {
            return layout_finite_non_negative(derived.value, out);
        }
    }
#if PAM_ENGINE_DESKTOP
    /* A single-line input is as wide as Chromium's text field: `size`
     * characters of the font's average width, plus padding and border. */
    float field;
    if (node->kind == PAM_KIND_INPUT && requested_axis == AXIS_HORIZONTAL && !layout_boolean(node, PAM_PROP_MULTILINE) &&
        layout_text_field_width(node, m->text_scale, &field)) {
        float padding = number_or(node, PAM_PROP_PADDING, 0.0f);
        float horizontal = number_or(node, PAM_PROP_PADDING_HORIZONTAL, padding);
        float left = pam_maxf(number_or(node, PAM_PROP_PADDING_LEFT, horizontal), 0.0f);
        float right = pam_maxf(number_or(node, PAM_PROP_PADDING_RIGHT, horizontal), 0.0f);
        layout_edges4 border = layout_border_edges(node);
        return layout_finite_non_negative(field + left + right + border.left + border.right, out);
    }
#endif

    if (node->kind == PAM_KIND_TEXT || (node->kind == PAM_KIND_INPUT && requested_axis == AXIS_VERTICAL)) {
        layout_edges4 padding;
        LAYOUT_TRY(layout_paddings(node, &padding));
        layout_edges4 border = layout_border_edges(node);
        padding.left = padding.left + border.left;
        padding.top = padding.top + border.top;
        padding.right = padding.right + border.right;
        padding.bottom = padding.bottom + border.bottom;
        float inner_width = pam_maxf(available_width - padding.left - padding.right, 0.0f);
        float text = layout_text_extent(m, node, requested_axis, inner_width, m->text_scale,
                                        layout_glyph_advances(m, node->id));
        return layout_finite_non_negative(text + padding_extent_of(requested_axis, padding), out);
    }

    layout_mark mark = layout_mark_get(m);
    layout_status status = 0;
    size_t count;
    const pam_node **node_children = layout_flow_children(m, node->id, false, &count);
    if (node_children == NULL) {
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
#if PAM_ENGINE_DESKTOP
    if (layout_inline_establishes(m, node, node_children, count)) {
        status = layout_inline_intrinsic(m, node, requested_axis, available_width, depth, out);
        goto done;
    }
#endif
    bool horizontal_scroll_height = node->kind == PAM_KIND_SCROLL &&
                                    layout_boolean(node, PAM_PROP_SCROLL_HORIZONTAL) &&
                                    requested_axis == AXIS_VERTICAL;
#if PAM_ENGINE_DESKTOP
    /* CSS `max-height` on a vertical scroller (ScrollView,
     * VirtualizedList): the box follows its content and only scrolls past
     * the maximum. */
    bool window_capped_list =
        layout_content_sized_list(node, requested_axis) && !layout_number(node, PAM_PROP_MAX_HEIGHT).some;
    bool vertical_scroll_height =
        window_capped_list ||
        (requested_axis == AXIS_VERTICAL && layout_number(node, PAM_PROP_MAX_HEIGHT).some &&
         ((node->kind == PAM_KIND_SCROLL && !layout_boolean(node, PAM_PROP_SCROLL_HORIZONTAL)) ||
          (node->kind == PAM_KIND_VIRTUAL_LIST && !layout_boolean(node, PAM_PROP_LIST_HORIZONTAL))));
#else
    bool vertical_scroll_height = node->kind == PAM_KIND_SCROLL &&
                                  !layout_boolean(node, PAM_PROP_SCROLL_HORIZONTAL) &&
                                  requested_axis == AXIS_VERTICAL;
#endif
    if (count == 0 && percent_sized_placeholder(node, requested_axis)) {
        *out = 0.0f;
        goto done;
    }
#if PAM_ENGINE_DESKTOP
    if (count == 0 && (empty_container_is_box(node) || layout_content_sized_list(node, requested_axis))) {
#else
    if (count == 0 && empty_container_is_box(node)) {
#endif
        float padding;
        if ((status = layout_finite_non_negative(number_or(node, PAM_PROP_PADDING, 0.0f), &padding)) != 0) {
            goto done;
        }
        layout_edges4 border = layout_border_edges(node);
        float extent;
        if (requested_axis == AXIS_VERTICAL) {
            float vertical = number_or(node, PAM_PROP_PADDING_VERTICAL, padding);
            extent = number_or(node, PAM_PROP_PADDING_TOP, vertical) + number_or(node, PAM_PROP_PADDING_BOTTOM, vertical) +
                     border.top + border.bottom;
        } else {
            float horizontal = number_or(node, PAM_PROP_PADDING_HORIZONTAL, padding);
            extent = number_or(node, PAM_PROP_PADDING_LEFT, horizontal) +
                     number_or(node, PAM_PROP_PADDING_RIGHT, horizontal) + border.left + border.right;
        }
        status = layout_finite_non_negative(extent, out);
        goto done;
    }
    if (count == 0 || (!content_sized(node) && !horizontal_scroll_height && !vertical_scroll_height)) {
        status = layout_finite_non_negative(
            layout_leaf_intrinsic(m, node, requested_axis, layout_glyph_advances(m, node->id)), out);
        goto done;
    }

    layout_edges4 padding;
    if ((status = layout_paddings(node, &padding)) != 0) {
        goto done;
    }
    layout_edges4 border = layout_border_edges(node);
    padding.left = padding.left + border.left;
    padding.top = padding.top + border.top;
    padding.right = padding.right + border.right;
    padding.bottom = padding.bottom + border.bottom;
    float window[4];
    bool enabled[4];
    if (layout_safe_area_edges(node, window, enabled)) {
        padding.left = padding.left + (enabled[0] ? window[0] : 0.0f);
        padding.top = padding.top + (enabled[1] ? window[1] : 0.0f);
        padding.right = padding.right + (enabled[2] ? window[2] : 0.0f);
        padding.bottom = padding.bottom + (enabled[3] ? window[3] : 0.0f);
    }
    float automatic[4];
    pam_auto_padding(node->id, automatic);
    padding.left = padding.left + automatic[0];
    padding.top = padding.top + automatic[1];
    padding.right = padding.right + automatic[2];
    padding.bottom = padding.bottom + automatic[3];
    float inner_width = pam_maxf(available_width - padding.left - padding.right, 0.0f);
    float inner_height = pam_maxf(available_height - padding.top - padding.bottom, 0.0f);
#if !PAM_ENGINE_DESKTOP
    if (vertical_scroll_height) {
        float height = 0.0f;
        for (size_t i = 0; i < count; i++) {
            float extent;
            if ((status = layout_natural_scroll_extent(m, node_children[i], AXIS_VERTICAL, inner_height, inner_width,
                                                       depth + 1, &extent)) != 0) {
                goto done;
            }
            height = pam_maxf(height, extent);
        }
        status = layout_finite_non_negative(height + padding.top + padding.bottom, out);
        goto done;
    }
#endif
    if (horizontal_scroll_height) {
        bool fill_viewport = !layout_boolean_false(node, PAM_PROP_SCROLL_FILL_VIEWPORT);
        float height = 0.0f;
        for (size_t i = 0; i < count; i++) {
            float natural_width;
            if ((status = layout_natural_scroll_extent(m, node_children[i], AXIS_HORIZONTAL, inner_width,
                                                       inner_height, depth + 1, &natural_width)) != 0) {
                goto done;
            }
            float width = fill_viewport ? pam_maxf(natural_width, inner_width) : natural_width;
            float extent;
            if ((status = layout_constrained_intrinsic_extent(m, node_children[i], AXIS_VERTICAL, width, inner_height,
                                                              depth + 1, &extent)) != 0) {
                goto done;
            }
            height = pam_maxf(height, extent);
        }
        status = layout_finite_non_negative(height + padding.top + padding.bottom, out);
        goto done;
    }
#if PAM_ENGINE_DESKTOP
    if (vertical_scroll_height) { /* max_height_scroller */
        status = max_height_scroller_extent(m, node, node_children, count, window_capped_list, inner_width,
                                            padding.top, padding.bottom, depth, out);
        goto done;
    }
#endif
    if (layout_is_grid(node)) {
        float content;
        if (requested_axis == AXIS_HORIZONTAL) {
            content = inner_width;
        } else if ((status = grid_intrinsic_height(m, node, node_children, count, inner_width, inner_height,
                                                   depth + 1, &content)) != 0) {
            goto done;
        }
        status = layout_finite_non_negative(content + padding_extent_of(requested_axis, padding), out);
        goto done;
    }
    layout_axis flow_axis = flow_axis_of(node, NULL);
    float gap, column_gap, row_gap;
    if ((status = layout_finite_non_negative(number_or(node, PAM_PROP_GAP, 0.0f), &gap)) != 0 ||
        (status = layout_finite_non_negative(number_or(node, PAM_PROP_GRID_COLUMN_GAP, gap), &column_gap)) != 0 ||
        (status = layout_finite_non_negative(number_or(node, PAM_PROP_GRID_ROW_GAP, gap), &row_gap)) != 0) {
        goto done;
    }
    float main_gap = flow_axis == AXIS_HORIZONTAL ? column_gap : row_gap;
    float cross_gap = flow_axis == AXIS_HORIZONTAL ? row_gap : column_gap;
    if (wraps(node) && requested_axis != flow_axis) {
        float available_main = flow_axis == AXIS_HORIZONTAL ? inner_width : inner_height;
        float content;
        if ((status = wrapped_intrinsic_cross(m, node_children, count, node, flow_axis, available_main, inner_width,
                                              inner_height, main_gap, cross_gap, depth + 1, &content)) != 0) {
            goto done;
        }
        status = layout_finite_non_negative(content + padding_extent_of(requested_axis, padding), out);
        goto done;
    }
    float *allocated_widths = NULL;
    if (flow_axis == AXIS_HORIZONTAL && requested_axis == AXIS_VERTICAL) {
        allocated_widths = layout_alloc(m, count, sizeof(float));
        if (allocated_widths == NULL) {
            status = PAM_LAYOUT_OUT_OF_MEMORY;
            goto done;
        }
        if ((status = layout_resolved_child_main_sizes(m, node, node_children, count, flow_axis, inner_width,
                                                       inner_height, main_gap, depth + 1, allocated_widths)) != 0) {
            goto done;
        }
    }
    float *extents = layout_alloc(m, count, sizeof(float));
    float *befores = layout_alloc(m, count, sizeof(float));
    float *afters = layout_alloc(m, count, sizeof(float));
    if (extents == NULL || befores == NULL || afters == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = node_children[i];
        float child_available_width;
        if (allocated_widths != NULL) {
            child_available_width = allocated_widths[i];
        } else if (requested_axis == AXIS_VERTICAL) {
            layout_pair margins = layout_margin_cross(child, AXIS_VERTICAL);
            layout_optf width = layout_dimension(child, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, inner_width);
            float resolved = width.some ? width.value : pam_maxf(inner_width - margins.first - margins.second, 0.0f);
            layout_optf maximum = layout_dimension(child, PAM_PROP_MAX_WIDTH, PAM_PROP_MAX_WIDTH_PERCENT, inner_width);
            if ((status = layout_constrained(resolved, layout_number(child, PAM_PROP_MIN_WIDTH), maximum,
                                             &child_available_width)) != 0) {
                goto done;
            }
        } else {
            child_available_width = inner_width;
        }
        float child_extent;
        if ((status = layout_constrained_intrinsic_extent(m, child, requested_axis, child_available_width, inner_height,
                                                          depth + 1, &child_extent)) != 0) {
            goto done;
        }
        if (requested_axis == flow_axis) {
            layout_optf basis = layout_number(child, PAM_PROP_FLEX_BASIS);
            if (basis.some && pam_finitef(basis.value)) {
                float minimum, maximum;
                if ((status = flex_main_bounds(child, flow_axis,
                                               flow_axis == AXIS_HORIZONTAL ? inner_width : inner_height, &minimum,
                                               &maximum)) != 0) {
                    goto done;
                }
                child_extent = pam_maxf(pam_minf(pam_maxf(basis.value, 0.0f), maximum), minimum);
            }
        }
        layout_pair margins = requested_axis == flow_axis ? layout_margin_main(child, flow_axis)
                                                          : layout_margin_cross(child, flow_axis);
        extents[i] = child_extent;
        befores[i] = margins.first;
        afters[i] = margins.second;
    }
    float content;
    if (requested_axis == flow_axis) {
        float sum = -0.0f;
        for (size_t i = 0; i < count; i++) {
            sum += extents[i] + befores[i] + afters[i];
        }
        content = sum + main_gap * (float)(count - 1);
    } else if (flow_axis == AXIS_HORIZONTAL &&
               (layout_cross_alignment_of(layout_integer_or(node, PAM_PROP_ALIGN_ITEMS, 4)) == ALIGN_BASELINE ||
                any_baseline(node_children, count))) {
        float ascent = 0.0f, descent = 0.0f;
        for (size_t i = 0; i < count; i++) {
            float baseline = layout_baseline_from_top(m, node_children[i], extents[i]);
            ascent = pam_maxf(ascent, befores[i] + baseline);
            descent = pam_maxf(descent, afters[i] + extents[i] - baseline);
        }
        content = ascent + descent;
    } else {
        content = 0.0f;
        for (size_t i = 0; i < count; i++) {
            content = pam_maxf(content, extents[i] + befores[i] + afters[i]);
        }
    }
    status = layout_finite_non_negative(content + padding_extent_of(requested_axis, padding), out);
done:
    layout_release(m, mark);
    return status;
}

static layout_status wrapped_intrinsic_cross(const layout_measure *m, const pam_node *const *children, size_t count,
                                             const pam_node *parent, layout_axis flow_axis, float available_main,
                                             float available_width, float available_height, float main_gap,
                                             float cross_gap, size_t depth, float *out) {
    layout_axis cross_axis = flow_axis == AXIS_HORIZONTAL ? AXIS_VERTICAL : AXIS_HORIZONTAL;
    float total_cross = 0.0f, line_main = 0.0f, line_cross = 0.0f, line_ascent = 0.0f, line_descent = 0.0f;
    size_t line_count = 0, line_total = 0;
    layout_cross_alignment parent_alignment =
        layout_cross_alignment_of(layout_integer_or(parent, PAM_PROP_ALIGN_ITEMS, 4));
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = children[i];
        layout_optf basis = layout_none();
        float points;
        if (explicit_flex_basis(child, available_main, &points) == FLEX_BASIS_POINTS) {
            float minimum, maximum;
            LAYOUT_TRY(flex_main_bounds(child, flow_axis, available_main, &minimum, &maximum));
            basis = layout_some(pam_maxf(pam_minf(points, maximum), minimum));
        }
#if PAM_ENGINE_DESKTOP
        layout_optf preset = basis;
#else
        layout_optf percent_main = layout_none();
        if (flow_axis == AXIS_HORIZONTAL && !layout_number(child, PAM_PROP_WIDTH).some) {
            percent_main = layout_dimension(child, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, available_main);
        } else if (flow_axis == AXIS_VERTICAL && !layout_number(child, PAM_PROP_HEIGHT).some) {
            percent_main = layout_dimension(child, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, available_main);
        }
        if (percent_main.some) {
            float minimum, maximum;
            LAYOUT_TRY(flex_main_bounds(child, flow_axis, available_main, &minimum, &maximum));
            percent_main = layout_some(pam_maxf(pam_minf(percent_main.value, maximum), minimum));
        }
        layout_optf preset = layout_or(basis, percent_main);
#endif
        float main;
        if (preset.some) {
            main = preset.value;
        } else {
            LAYOUT_TRY(layout_constrained_intrinsic_extent(m, child, flow_axis, available_width, available_height,
                                                           depth + 1, &main));
        }
        float resolved_main = layout_unwrap_or(preset, main);
        float measure_width = flow_axis == AXIS_HORIZONTAL ? resolved_main : available_width;
        float measure_height = flow_axis == AXIS_HORIZONTAL ? available_height : resolved_main;
        float cross;
        LAYOUT_TRY(layout_constrained_intrinsic_extent(m, child, cross_axis, measure_width, measure_height, depth + 1,
                                                       &cross));
        layout_pair main_margins = layout_margin_main(child, flow_axis);
        layout_pair cross_margins = layout_margin_cross(child, flow_axis);
        int64_t align_self;
        bool baseline_aligned =
            flow_axis == AXIS_HORIZONTAL &&
            (layout_integer(child, PAM_PROP_ALIGN_SELF, &align_self) ? layout_cross_alignment_of(align_self)
                                                                     : parent_alignment) == ALIGN_BASELINE;
        float baseline = layout_baseline_from_top(m, child, cross);
        float outer_main = main + main_margins.first + main_margins.second;
        float candidate = line_count == 0 ? outer_main : line_main + main_gap + outer_main;
        if (line_count > 0 && candidate > available_main) {
            total_cross += (line_total == 0 ? 0.0f : cross_gap) + line_cross;
            line_total++;
            line_main = outer_main;
            line_cross = cross + cross_margins.first + cross_margins.second;
            line_ascent = baseline_aligned ? cross_margins.first + baseline : 0.0f;
            line_descent = baseline_aligned ? cross_margins.second + cross - baseline : 0.0f;
            line_count = 1;
        } else {
            line_main = candidate;
            line_cross = pam_maxf(line_cross, cross + cross_margins.first + cross_margins.second);
            if (baseline_aligned) {
                line_ascent = pam_maxf(line_ascent, cross_margins.first + baseline);
                line_descent = pam_maxf(line_descent, cross_margins.second + cross - baseline);
                line_cross = pam_maxf(line_cross, line_ascent + line_descent);
            }
            line_count++;
        }
    }
    if (line_count > 0) {
        total_cross += (line_total == 0 ? 0.0f : cross_gap) + line_cross;
    }
    return layout_finite_non_negative(total_cross, out);
}

static layout_status grid_intrinsic_height(const layout_measure *m, const pam_node *node,
                                           const pam_node *const *node_children, size_t count, float width,
                                           float available_height, size_t depth, float *out) {
    float fallback_gap;
    LAYOUT_TRY(layout_finite(number_or(node, PAM_PROP_GAP, 0.0f), &fallback_gap));
    layout_grid_plan plan;
    LAYOUT_TRY(layout_resolved_grid_plan(node, width, fallback_gap, &plan));
    size_t columns = plan.columns;
#if PAM_ENGINE_DESKTOP
    layout_mark mark = layout_mark_get(m);
    layout_status status = 0;
    float *track_widths = layout_alloc(m, columns, sizeof(float));
    if (track_widths == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    if ((status = layout_resolved_grid_widths(node, columns, width - plan.column_gap * (float)(columns - 1),
                                              plan.has_level, track_widths)) != 0) {
        goto done;
    }
#else
    float unit = pam_maxf(width - plan.column_gap * (float)(columns - 1), 0.0f) / (float)columns;
    layout_mark mark = layout_mark_get(m);
    layout_status status = 0;
#endif
    const pam_node **flow = layout_alloc(m, count, sizeof(*flow));
    float *row_heights = layout_alloc(m, count, sizeof(float));
    if (flow == NULL || row_heights == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    size_t flow_count = 0;
    for (size_t i = 0; i < count; i++) {
        const pam_node *child = node_children[i];
        if (layout_visible(child) && child->kind != PAM_KIND_MODAL && !layout_out_of_flow(child)) {
            flow[flow_count++] = child;
        }
    }
    if (!layout_sort_grid_children(m, flow, flow_count, width, &plan)) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    size_t rows = 0, row = 0, cursor = 0;
    for (size_t i = 0; i < flow_count; i++) {
        const pam_node *child = flow[i];
        size_t span = (size_t)clamp_i64(
            layout_responsive_grid_value(child, width, GRID_SPAN, (int64_t)columns, plan.has_level, plan.level), 1,
            (int64_t)columns);
        size_t offset = (size_t)clamp_i64(
            layout_responsive_grid_value(child, width, GRID_OFFSET, 0, plan.has_level, plan.level), 0,
            (int64_t)(columns - 1));
        if (cursor > 0 && cursor + offset + span > columns) {
            row++;
            cursor = 0;
        }
        size_t last = columns - span;
        size_t column = cursor + offset < last ? cursor + offset : last;
#if PAM_ENGINE_DESKTOP
        float cell_width = layout_track_sum(track_widths, column, span) + plan.column_gap * (float)(span - 1);
#else
        float cell_width = unit * (float)span + plan.column_gap * (float)(span - 1);
#endif
        layout_pair horizontal = layout_margin_cross(child, AXIS_VERTICAL);
        layout_pair vertical = layout_margin_main(child, AXIS_VERTICAL);
        float child_height;
        if ((status = layout_child_main(m, child, AXIS_VERTICAL, available_height,
                                        pam_maxf(cell_width - horizontal.first - horizontal.second, 0.0f), depth + 1,
                                        &child_height)) != 0) {
            goto done;
        }
        if (rows <= row) {
            row_heights[rows++] = 0.0f;
        }
        row_heights[row] = pam_maxf(row_heights[row], child_height + vertical.first + vertical.second);
        cursor = column + span;
        if (cursor >= columns) {
            row++;
            cursor = 0;
        }
    }
    float sum = -0.0f;
    for (size_t i = 0; i < rows; i++) {
        sum += row_heights[i];
    }
    *out = sum + plan.row_gap * (float)(rows > 0 ? rows - 1 : 0);
done:
    layout_release(m, mark);
    return status;
}

layout_status layout_constrained_intrinsic_extent(const layout_measure *m, const pam_node *node, layout_axis axis,
                                                  float available_width, float available_height, size_t depth,
                                                  float *out) {
    float extent;
    LAYOUT_TRY(layout_intrinsic_extent(m, node, axis, available_width, available_height, depth, &extent));
    layout_optf minimum = layout_number(node, axis == AXIS_VERTICAL ? PAM_PROP_MIN_HEIGHT : PAM_PROP_MIN_WIDTH);
    layout_optf maximum = layout_number(node, axis == AXIS_VERTICAL ? PAM_PROP_MAX_HEIGHT : PAM_PROP_MAX_WIDTH);
    return layout_constrained(extent, minimum, maximum, out);
}

layout_status layout_intrinsic_cross(const layout_measure *m, const pam_node *node, layout_axis parent_axis,
                                     float available_main, float available_cross, size_t depth, float *out) {
    if (parent_axis == AXIS_VERTICAL) {
        return layout_constrained_intrinsic_extent(m, node, AXIS_HORIZONTAL, available_cross, available_main, depth,
                                                   out);
    }
    return layout_constrained_intrinsic_extent(m, node, AXIS_VERTICAL, available_main, available_cross, depth, out);
}

/* ---- flex ---------------------------------------------------------------------- */

layout_status layout_child_main(const layout_measure *m, const pam_node *node, layout_axis axis,
                                float available_main, float available_cross, size_t depth, float *out) {
    layout_optf explicit_main, explicit_cross;
    if (axis == AXIS_VERTICAL) {
        explicit_main = layout_dimension(node, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, available_main);
        explicit_cross = layout_dimension(node, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, available_cross);
    } else {
        explicit_main = layout_dimension(node, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, available_main);
        explicit_cross = layout_dimension(node, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, available_cross);
    }
    layout_optf ratio = layout_aspect_ratio(node);
    float main;
    if (explicit_main.some) {
        main = explicit_main.value;
    } else if (axis == AXIS_VERTICAL && explicit_cross.some && ratio.some) {
        main = explicit_cross.value / ratio.value;
    } else if (axis == AXIS_HORIZONTAL && explicit_cross.some && ratio.some) {
        main = explicit_cross.value * ratio.value;
    } else {
        float available_width, available_height;
        if (axis == AXIS_VERTICAL) {
            layout_pair margins = layout_margin_cross(node, AXIS_VERTICAL);
            float width = explicit_cross.some ? explicit_cross.value
                                              : pam_maxf(available_cross - margins.first - margins.second, 0.0f);
            layout_optf maximum =
                layout_dimension(node, PAM_PROP_MAX_WIDTH, PAM_PROP_MAX_WIDTH_PERCENT, available_cross);
            float bounded;
            if (layout_constrained(width, layout_number(node, PAM_PROP_MIN_WIDTH), maximum, &bounded) == 0) {
                width = bounded;
            }
            available_width = width;
            available_height = available_main;
        } else {
            available_width = available_main;
            available_height = explicit_cross.some ? explicit_cross.value : available_cross;
        }
        if (layout_intrinsic_extent(m, node, axis, available_width, available_height, depth, &main) != 0) {
            main = 0.0f;
        }
    }
    layout_optf minimum, maximum;
    if (axis == AXIS_VERTICAL) {
        minimum = layout_dimension(node, PAM_PROP_MIN_HEIGHT, PAM_PROP_MIN_HEIGHT_PERCENT, available_main);
        maximum = layout_dimension(node, PAM_PROP_MAX_HEIGHT, PAM_PROP_MAX_HEIGHT_PERCENT, available_main);
    } else {
        minimum = layout_dimension(node, PAM_PROP_MIN_WIDTH, PAM_PROP_MIN_WIDTH_PERCENT, available_main);
        maximum = layout_dimension(node, PAM_PROP_MAX_WIDTH, PAM_PROP_MAX_WIDTH_PERCENT, available_main);
    }
    return layout_constrained(main, minimum, maximum, out);
}

layout_status layout_flex_item_of(const layout_measure *m, const pam_node *parent, const pam_node *child,
                                  layout_axis axis, float available_main, float available_cross,
                                  bool growing_starts_at_zero, size_t depth, layout_flex_item *out) {
    float minimum, maximum;
    LAYOUT_TRY(flex_main_bounds(child, axis, available_main, &minimum, &maximum));
#if PAM_ENGINE_DESKTOP
    if (axis == AXIS_HORIZONTAL && layout_boolean(child, PAM_PROP_MIN_WIDTH_AUTO)) {
        /* CSS automatic minimum size of a flex item: its min-content width,
         * capped by its specified width and its maximum. */
        bool previous = layout_min_content_enter();
        float content;
        layout_status status =
            layout_intrinsic_extent(m, child, AXIS_HORIZONTAL, 1.0f, INFINITY, depth + 1, &content);
        layout_min_content_exit(previous);
        LAYOUT_TRY(status);
        float specified = layout_unwrap_or(
            layout_dimension(child, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, available_main), INFINITY);
        minimum = pam_maxf(minimum, pam_minf(pam_minf(content, specified), maximum));
    }
    maximum = pam_maxf(maximum, minimum);
#endif
    float grow = layout_flex_grow(child);
    float points = 0.0f;
    flex_basis_kind basis = explicit_flex_basis(child, available_main, &points);
    float base;
    if (basis == FLEX_BASIS_POINTS) {
        base = points;
    } else if (basis == FLEX_BASIS_NONE && growing_starts_at_zero && grow > 0.0f) {
        base = 0.0f;
    } else {
        layout_optf stretched = stretched_aspect_main(parent, child, axis, available_main, available_cross);
        if (stretched.some) {
            base = stretched.value;
        } else {
            LAYOUT_TRY(layout_child_main(m, child, axis, available_main, available_cross, depth, &base));
        }
    }
    layout_pair margins = layout_margin_main(child, axis);
    out->base = base;
    out->hypothetical = pam_minf(pam_maxf(base, minimum), maximum);
    out->minimum = minimum;
    out->maximum = maximum;
    out->grow = grow;
    out->shrink = layout_flex_shrink(child);
    out->margins = margins.first + margins.second;
#if PAM_ENGINE_DESKTOP
    out->inner_base = pam_maxf(base - layout_padding_border_main(child, axis), 0.0f);
#endif
    return 0;
}

static float used_space(const layout_flex_item *items, size_t count, const bool *frozen, const float *target,
                        float margins) {
    float sum = -0.0f;
    for (size_t i = 0; i < count; i++) {
        sum += frozen[i] ? target[i] : items[i].base;
    }
    return sum + margins;
}

bool layout_resolve_flexible_lengths(const layout_measure *m, const layout_flex_item *items, size_t count,
                                     float space, float *out) {
    layout_mark mark = layout_mark_get(m);
    bool *frozen = layout_alloc(m, count, sizeof(bool));
    float *clamped = layout_alloc(m, count, sizeof(float));
    if (frozen == NULL || clamped == NULL) {
        layout_release(m, mark);
        return false;
    }
    float *target = out;
    float margins = -0.0f, hypothetical = -0.0f;
    for (size_t i = 0; i < count; i++) {
        margins += items[i].margins;
    }
    for (size_t i = 0; i < count; i++) {
        hypothetical += items[i].hypothetical;
    }
    float outer_hypothetical = hypothetical + margins;
    bool growing = outer_hypothetical < space;
    for (size_t i = 0; i < count; i++) {
        target[i] = items[i].hypothetical;
        float factor = growing ? items[i].grow : items[i].shrink;
        frozen[i] = factor <= 0.0f || (growing && items[i].base > items[i].hypothetical) ||
                    (!growing && items[i].base < items[i].hypothetical);
    }
    float initial_free = space - used_space(items, count, frozen, target, margins);
    for (size_t round = 0; round <= count; round++) {
        bool all = true;
        for (size_t i = 0; i < count && all; i++) {
            all = frozen[i];
        }
        if (all) {
            break;
        }
        float free_space = space - used_space(items, count, frozen, target, margins);
        float factors = -0.0f;
        for (size_t i = 0; i < count; i++) {
            if (!frozen[i]) {
                factors += growing ? items[i].grow : items[i].shrink;
            }
        }
        if (factors < 1.0f) {
            float scaled = initial_free * factors;
            if (fabsf(scaled) < fabsf(free_space)) {
                free_space = scaled;
            }
        }
        float scaled_shrink = -0.0f;
        for (size_t i = 0; i < count; i++) {
            if (!frozen[i]) {
#if PAM_ENGINE_DESKTOP
                scaled_shrink += items[i].shrink * items[i].inner_base;
#else
                scaled_shrink += items[i].shrink * items[i].base;
#endif
            }
        }
        float violation = 0.0f;
        memcpy(clamped, target, count * sizeof(float));
        for (size_t i = 0; i < count; i++) {
            if (frozen[i]) {
                continue;
            }
            const layout_flex_item *item = &items[i];
            float candidate;
            if (growing) {
                candidate = factors > 0.0f ? item->base + free_space * item->grow / factors : item->base;
            } else if (scaled_shrink > 0.0f) {
#if PAM_ENGINE_DESKTOP
                /* CSS §9.7: the scaled flex shrink factor uses the inner
                 * (content-box) base size. */
                candidate = item->base + free_space * (item->shrink * item->inner_base) / scaled_shrink;
#else
                candidate = item->base + free_space * (item->shrink * item->base) / scaled_shrink;
#endif
            } else {
                candidate = item->base;
            }
            float bounded = pam_maxf(pam_maxf(pam_minf(candidate, item->maximum), item->minimum), 0.0f);
            violation += bounded - candidate;
            target[i] = candidate;
            clamped[i] = bounded;
        }
        const float epsilon = 0.001f;
        for (size_t i = 0; i < count; i++) {
            if (frozen[i]) {
                continue;
            }
            bool freeze;
            if (fabsf(violation) <= epsilon) {
                freeze = true;
            } else if (violation > 0.0f) {
                freeze = clamped[i] > target[i];
            } else {
                freeze = clamped[i] < target[i];
            }
            if (freeze) {
                frozen[i] = true;
            }
            target[i] = clamped[i];
        }
    }
    for (size_t i = 0; i < count; i++) {
        out[i] = pam_maxf(target[i], 0.0f);
    }
    layout_release(m, mark);
    return true;
}

layout_status layout_resolved_child_main_sizes(const layout_measure *m, const pam_node *parent,
                                               const pam_node *const *children, size_t count, layout_axis axis,
                                               float available_main, float available_cross, float main_gap,
                                               size_t depth, float *out) {
    float total_gap = main_gap * (float)(count > 0 ? count - 1 : 0);
    layout_mark mark = layout_mark_get(m);
    layout_flex_item *items = layout_alloc(m, count, sizeof(*items));
    if (items == NULL) {
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
    for (size_t i = 0; i < count; i++) {
        layout_status status = layout_flex_item_of(m, parent, children[i], axis, available_main, available_cross,
                                                   true, depth, &items[i]);
        if (status != 0) {
            layout_release(m, mark);
            return status;
        }
    }
    bool resolved = layout_resolve_flexible_lengths(m, items, count, available_main - total_gap, out);
    layout_release(m, mark);
    return resolved ? 0 : PAM_LAYOUT_OUT_OF_MEMORY;
}

/* ---- baselines ------------------------------------------------------------------ */

static float text_baseline(const pam_node *node, float height, float text_scale) {
    if (node->kind == PAM_KIND_TEXT || node->kind == PAM_KIND_INPUT || node->kind == PAM_KIND_BUTTON) {
        bool allow_scaling = !layout_boolean_false(node, PAM_PROP_TEXT_ALLOW_FONT_SCALING);
        float scale = allow_scaling ? text_scale : 1.0f;
        if (node->kind == PAM_KIND_TEXT) {
            float maximum_scale = number_or(node, PAM_PROP_TEXT_MAX_FONT_SIZE_MULTIPLIER, 0.0f);
            float effective =
                allow_scaling && maximum_scale > 0.0f ? pam_minf(text_scale, pam_maxf(maximum_scale, 1.0f)) : scale;
            PamTextMeasureResult measured;
            if (pam_text_measure(node, INFINITY, effective, &measured)) {
                return pam_minf(measured.first_baseline, pam_maxf(height, 0.0f));
            }
        }
        float font_size = pam_maxf(number_or(node, PAM_PROP_FONT_SIZE, 14.0f), 1.0f) * scale;
        float base_font_size = pam_maxf(number_or(node, PAM_PROP_FONT_SIZE, 14.0f), 1.0f);
        float line_height =
            number_or(node, PAM_PROP_LINE_HEIGHT, pam_maxf(base_font_size * 1.4f, LAYOUT_DEFAULT_TEXT_HEIGHT / 2.0f)) *
            scale;
        float content_baseline = (pam_maxf(line_height - font_size, 0.0f) / 2.0f) + font_size * 0.8f;
        return pam_minf(content_baseline, pam_maxf(height, 0.0f));
    }
    return pam_maxf(height, 0.0f);
}

static float baseline_at_depth(const layout_measure *m, const pam_node *node, float height, size_t depth) {
    if (!(node->kind == PAM_KIND_TEXT || node->kind == PAM_KIND_INPUT || node->kind == PAM_KIND_BUTTON) &&
        depth < 32) {
        size_t n;
        const pam_node *const *items = layout_children_of(m->children, node->id, &n);
        const pam_node *first = NULL;
        for (size_t i = 0; i < n; i++) {
            const pam_node *child = items[i];
            if (!(layout_visible(child) && child->kind != PAM_KIND_MODAL && !layout_out_of_flow(child))) {
                continue;
            }
            int64_t value;
            if (layout_integer(child, PAM_PROP_ALIGN_SELF, &value) &&
                layout_cross_alignment_of(value) == ALIGN_BASELINE) {
                first = child;
                break;
            }
            if (first == NULL) {
                first = child;
            }
        }
        if (first != NULL) {
            float padding = number_or(node, PAM_PROP_PADDING, 0.0f);
            layout_optf top_value = layout_number(node, PAM_PROP_PADDING_TOP);
            if (!top_value.some) {
                top_value = layout_number(node, PAM_PROP_PADDING_VERTICAL);
            }
            float top = pam_maxf(layout_unwrap_or(top_value, padding), 0.0f) + layout_border_edges(node).top;
            float margin = number_or(first, PAM_PROP_MARGIN, 0.0f);
            layout_optf margin_value = layout_number(first, PAM_PROP_MARGIN_TOP);
            if (!margin_value.some) {
                margin_value = layout_number(first, PAM_PROP_MARGIN_VERTICAL);
            }
            float margin_top = layout_unwrap_or(margin_value, margin);
            float child_height = number_or(first, PAM_PROP_HEIGHT, INFINITY);
            float baseline = top + margin_top + baseline_at_depth(m, first, child_height, depth + 1);
            return pam_minf(baseline, pam_maxf(height, 0.0f));
        }
        return pam_maxf(height, 0.0f);
    }
    return text_baseline(node, height, m->text_scale);
}

float layout_baseline_from_top(const layout_measure *m, const pam_node *node, float height) {
    return baseline_at_depth(m, node, height, 0);
}
