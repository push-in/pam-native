/* CSS inline formatting contexts (C port of pam-desktop-engine inline.rs:
 * CSS 2.1 §9.4.2, §10.6.1, §10.8 as Blink lays them out) and the anonymous
 * block boxes that wrap runs of inline-level children of a block. */
#include "layout_internal.h"

#if PAM_ENGINE_DESKTOP

#include <math.h>
#include <stdlib.h>
#include <string.h>

#define INLINE 1
#define INLINE_BLOCK 2

/* ---- probe nodes ---------------------------------------------------------------- */

typedef struct probe_node {
    pam_node node;
    pam_property properties[PAM_MAX_PROPERTIES_PER_NODE + 2];
} probe_node;

/* A clone of `source` (properties shared, not owned). */
static void probe_clone(probe_node *probe, const pam_node *source) {
    probe->node = *source;
    probe->node.owned_properties = 0;
    uint16_t count = source->property_count;
    if (count > PAM_MAX_PROPERTIES_PER_NODE) {
        count = (uint16_t)PAM_MAX_PROPERTIES_PER_NODE;
    }
    memcpy(probe->properties, source->properties, sizeof(pam_property) * count);
    probe->node.properties = probe->properties;
    probe->node.property_count = count;
    probe->node.property_capacity = count;
}

/* properties.insert(key, value), keys kept sorted. */
static void probe_set(probe_node *probe, uint16_t key, pam_value value) {
    uint16_t count = probe->node.property_count;
    uint16_t position = 0;
    while (position < count && probe->properties[position].key < key) {
        position++;
    }
    if (position < count && probe->properties[position].key == key) {
        probe->properties[position].value = value;
        return;
    }
    memmove(&probe->properties[position + 1], &probe->properties[position],
            sizeof(pam_property) * (size_t)(count - position));
    probe->properties[position].key = key;
    probe->properties[position].value = value;
    probe->node.property_count = (uint16_t)(count + 1);
    probe->node.property_capacity = probe->node.property_count;
}

static pam_value float_value(double number) {
    pam_value value;
    memset(&value, 0, sizeof(value));
    value.tag = PAM_VALUE_FLOAT;
    value.u.number = number;
    return value;
}

static pam_value string_value(const char *text, size_t length) {
    pam_value value;
    memset(&value, 0, sizeof(value));
    value.tag = PAM_VALUE_STRING;
    value.u.bytes = (const uint8_t *)text;
    value.length = (uint32_t)length;
    return value;
}

/* ---- inline-level boxes ---------------------------------------------------------- */

/* level: InlineLevel in 1..=3, 0 when None. */
static int64_t level(const pam_node *node) {
    int64_t value;
    return layout_integer(node, PAM_PROP_INLINE_LEVEL, &value) && value >= 1 && value <= 3 ? value : 0;
}

/* A box that can be a block container of line boxes. */
static bool container(const pam_node *node) {
    switch (node->kind) {
    case PAM_KIND_TEXT:
    case PAM_KIND_INPUT:
    case PAM_KIND_BUTTON:
    case PAM_KIND_SCROLL:
    case PAM_KIND_LIST:
    case PAM_KIND_SECTION_LIST:
    case PAM_KIND_VIRTUAL_LIST:
    case PAM_KIND_REFRESH_CONTROL:
    case PAM_KIND_TAB_HOST:
    case PAM_KIND_NAVIGATION_HOST:
    case PAM_KIND_DRAWER_LAYOUT: return false;
    default: break;
    }
    if (layout_is_grid(node)) {
        return false;
    }
    layout_table_role role = layout_table_role_of(node);
    return role != TABLE_ROLE_TABLE && role != TABLE_ROLE_GROUP && role != TABLE_ROLE_ROW;
}

static bool flows_horizontally(const pam_node *node) {
    int64_t direction;
    if (layout_integer(node, PAM_PROP_FLEX_DIRECTION, &direction)) {
        if (direction == 2 || direction == 4) {
            return true;
        }
        if (direction == 1 || direction == 3) {
            return false;
        }
    }
    return node->kind == PAM_KIND_ROW;
}

static bool in_flow(const pam_node *child) {
    return layout_visible(child) && child->kind != PAM_KIND_MODAL && !layout_out_of_flow(child);
}

bool layout_inline_establishes(const layout_measure *m, const pam_node *node, const pam_node *const *children,
                               size_t count) {
    (void)m;
    if (count == 0 || !container(node)) {
        return false;
    }
    for (size_t i = 0; i < count; i++) {
        if (level(children[i]) == 0) {
            return false;
        }
    }
    return true;
}

/* insets: padding plus border (left, top, right, bottom). */
static void insets_of(const pam_node *node, float out[4]) {
    float all = layout_unwrap_or(layout_number(node, PAM_PROP_PADDING), 0.0f);
    float horizontal = layout_unwrap_or(layout_number(node, PAM_PROP_PADDING_HORIZONTAL), all);
    float vertical = layout_unwrap_or(layout_number(node, PAM_PROP_PADDING_VERTICAL), all);
    layout_edges4 border = layout_border_edges(node);
    out[0] = pam_maxf(layout_unwrap_or(layout_number(node, PAM_PROP_PADDING_LEFT), horizontal), 0.0f) + border.left;
    out[1] = pam_maxf(layout_unwrap_or(layout_number(node, PAM_PROP_PADDING_TOP), vertical), 0.0f) + border.top;
    out[2] = pam_maxf(layout_unwrap_or(layout_number(node, PAM_PROP_PADDING_RIGHT), horizontal), 0.0f) + border.right;
    out[3] = pam_maxf(layout_unwrap_or(layout_number(node, PAM_PROP_PADDING_BOTTOM), vertical), 0.0f) + border.bottom;
}

static float finite_or_zero(float value) {
    return pam_finitef(value) ? value : 0.0f;
}

/* margins (auto margins are zero in a line): left, top, right, bottom. */
static void margins_of(const pam_node *node, float out[4]) {
    layout_pair horizontal = layout_margin_main(node, AXIS_HORIZONTAL);
    layout_pair vertical = layout_margin_main(node, AXIS_VERTICAL);
    out[0] = finite_or_zero(horizontal.first);
    out[1] = finite_or_zero(vertical.first);
    out[2] = finite_or_zero(horizontal.second);
    out[3] = finite_or_zero(vertical.second);
}

typedef struct lines {
    float height;
    float baseline;
    uint32_t count;
} lines;

/* text_lines: the text of `node` (its own line-height, or `normal`),
 * without insets. */
static lines text_lines(const pam_node *node, float width, float text_scale, bool normal) {
    float scale = layout_node_text_scale(node, text_scale);
    PamTextMeasureResult measured;
    bool some;
    if (normal) {
        probe_node probe;
        probe_clone(&probe, node);
        probe_set(&probe, PAM_PROP_LINE_HEIGHT, float_value(0.0));
        some = pam_text_measure(&probe.node, width, scale, &measured);
    } else {
        some = pam_text_measure(node, width, scale, &measured);
    }
    lines result;
    if (some) {
        result.height = measured.height;
        result.baseline = pam_minf(measured.first_baseline, measured.height);
        result.count = measured.line_count > 1 ? measured.line_count : 1;
        return result;
    }
    float size = pam_maxf(layout_unwrap_or(layout_number(node, PAM_PROP_FONT_SIZE), 14.0f), 1.0f);
    float line;
    if (normal) {
        line = size * 1.15f * scale;
    } else {
        layout_optf height = layout_number(node, PAM_PROP_LINE_HEIGHT);
        line = (height.some && height.value > 0.0f ? height.value : size * 1.4f) * scale;
    }
    size = size * scale;
    result.height = line;
    result.baseline = pam_maxf(line - size, 0.0f) / 2.0f + size * 0.8f;
    result.count = 1;
    return result;
}

/* strut: the container's font and line height on a zero-width text. */
static lines strut(const pam_node *node, float text_scale, bool normal) {
    static const char zero_width_space[] = "\xE2\x80\x8B";
    probe_node probe;
    probe.node = *node;
    probe.node.owned_properties = 0;
    probe.node.kind = PAM_KIND_TEXT;
    probe.node.properties = probe.properties;
    uint16_t count = 0;
    for (uint16_t i = 0; i < node->property_count; i++) {
        switch (node->properties[i].key) {
        case PAM_PROP_FONT_SIZE:
        case PAM_PROP_FONT_FAMILY:
        case PAM_PROP_FONT_WEIGHT:
        case PAM_PROP_FONT_STYLE:
        case PAM_PROP_LINE_HEIGHT:
        case PAM_PROP_FONT_FEATURE_SETTINGS:
        case PAM_PROP_LENGTH_UNITS:
        case PAM_PROP_TEXT_ALLOW_FONT_SCALING:
        case PAM_PROP_TEXT_MAX_FONT_SIZE_MULTIPLIER: probe.properties[count++] = node->properties[i]; break;
        default: break;
        }
    }
    probe.node.property_count = count;
    probe.node.property_capacity = count;
    probe_set(&probe, PAM_PROP_TEXT, string_value(zero_width_space, 3));
    return text_lines(&probe.node, INFINITY, text_scale, normal);
}

typedef struct inline_item {
    const pam_node *node;
    float width; /* border box */
    float height;
    float margins[4];
    float above; /* line box height it needs above / below its baseline */
    float below;
    float baseline; /* below the top of its border box */
    int64_t align;
} inline_item;

static float outer_width(const inline_item *item) {
    return item->margins[0] + item->width + item->margins[2];
}

/* bound: min(maximum) then max(minimum), percentages of `containing`. */
static float bound(const pam_node *node, float value, uint16_t minimum, uint16_t minimum_percent, uint16_t maximum,
                   uint16_t maximum_percent, float containing) {
    layout_optf upper = layout_dimension(node, maximum, maximum_percent, containing);
    if (upper.some) {
        value = pam_minf(value, upper.value);
    }
    layout_optf lower = layout_dimension(node, minimum, minimum_percent, containing);
    if (lower.some) {
        value = pam_maxf(value, lower.value);
    }
    return value;
}

static bool content_baseline(const layout_measure *m, const pam_node *node, float height, size_t depth,
                             bool synthesize, float *out);

static inline_item atomic(const pam_node *node, float width, const float margins[4], int64_t align, float height,
                          float baseline) {
    inline_item item;
    item.node = node;
    item.width = width;
    item.height = height;
    memcpy(item.margins, margins, sizeof(item.margins));
    item.above = margins[1] + baseline;
    item.below = height - baseline + margins[3];
    item.baseline = baseline;
    item.align = align;
    return item;
}

static layout_status item_of(const layout_measure *m, const pam_node *node, float available, float containing_width,
                             size_t depth, inline_item *out) {
    float margins[4];
    margins_of(node, margins);
    float room = pam_maxf(available - margins[0] - margins[2], 0.0f);
    layout_optf explicit_width = layout_dimension(node, PAM_PROP_WIDTH, PAM_PROP_WIDTH_PERCENT, containing_width);
    float width;
    if (explicit_width.some) {
        width = explicit_width.value;
    } else {
        /* Shrink-to-fit (CSS 2.1 §10.3.9). */
        float preferred;
        LAYOUT_TRY(layout_intrinsic_extent(m, node, AXIS_HORIZONTAL, INFINITY, INFINITY, depth, &preferred));
        if (preferred <= room) {
            width = preferred;
        } else {
            bool previous = layout_min_content_enter();
            float minimum;
            layout_status status = layout_intrinsic_extent(m, node, AXIS_HORIZONTAL, 1.0f, INFINITY, depth, &minimum);
            layout_min_content_exit(previous);
            LAYOUT_TRY(status);
            width = pam_minf(pam_maxf(room, minimum), preferred);
        }
    }
    width = pam_maxf(bound(node, width, PAM_PROP_MIN_WIDTH, PAM_PROP_MIN_WIDTH_PERCENT, PAM_PROP_MAX_WIDTH,
                           PAM_PROP_MAX_WIDTH_PERCENT, containing_width),
                     0.0f);
    float insets[4];
    insets_of(node, insets);
    float inner = pam_maxf(width - insets[0] - insets[2], 0.0f);
    int64_t node_level = level(node);
    if (node_level == 0) {
        node_level = INLINE;
    }
    int64_t align = layout_integer_or(node, PAM_PROP_VERTICAL_ALIGN, 1);
    layout_optf explicit_height = layout_number(node, PAM_PROP_HEIGHT);
    float scale = m->text_scale;
#define CONTENT_HEIGHT(result)                                                                                     \
    do {                                                                                                           \
        float height_;                                                                                             \
        if (explicit_height.some) {                                                                                \
            height_ = explicit_height.value;                                                                       \
        } else {                                                                                                   \
            LAYOUT_TRY(layout_intrinsic_extent(m, node, AXIS_VERTICAL, width, INFINITY, depth, &height_));         \
        }                                                                                                          \
        (result) = pam_maxf(bound(node, height_, PAM_PROP_MIN_HEIGHT, PAM_PROP_MIN_HEIGHT_PERCENT,                 \
                                  PAM_PROP_MAX_HEIGHT, PAM_PROP_MAX_HEIGHT_PERCENT, containing_width),             \
                            0.0f);                                                                                 \
    } while (0)
    if (node->kind == PAM_KIND_TEXT) {
        lines text = text_lines(node, inner, scale, false);
        if (node_level == INLINE && text.count == 1 && !explicit_height.some) {
            /* A non-replaced inline box: the line holds its line height
             * around the baseline; the box is the font's content area plus
             * its padding and border. */
            lines content = text_lines(node, inner, scale, true);
            out->node = node;
            out->width = width;
            out->height = insets[1] + content.height + insets[3];
            memcpy(out->margins, margins, sizeof(margins));
            out->above = text.baseline;
            out->below = text.height - text.baseline;
            out->baseline = insets[1] + content.baseline;
            out->align = align;
            return 0;
        }
        float height;
        CONTENT_HEIGHT(height);
        /* An inline-block's baseline is that of its last line. */
        float last = node_level == INLINE_BLOCK && text.count > 1
                         ? text.height / (float)text.count * (float)(text.count - 1)
                         : 0.0f;
        float baseline = pam_minf(insets[1] + text.baseline + last, height);
        *out = atomic(node, width, margins, align, height, baseline);
        return 0;
    }
    float height;
    CONTENT_HEIGHT(height);
#undef CONTENT_HEIGHT
    if (node->kind == PAM_KIND_INPUT) {
        if (layout_boolean(node, PAM_PROP_MULTILINE)) {
            /* A textarea scrolls its text: its baseline is the bottom margin
             * edge. */
            *out = atomic(node, width, margins, align, height, height + margins[3]);
            return 0;
        }
        lines text = text_lines(node, inner, scale, false);
        float field = pam_maxf(height - insets[1] - insets[3], 0.0f);
        float baseline = insets[1] + pam_maxf((field - text.height) / 2.0f, 0.0f) + text.baseline;
        *out = atomic(node, width, margins, align, height, pam_minf(baseline, height));
        return 0;
    }
    bool clips = layout_integer_or(node, PAM_PROP_OVERFLOW, 0) == 2;
    float baseline;
    if (!clips && content_baseline(m, node, height, depth, node_level != INLINE_BLOCK, &baseline)) {
        *out = atomic(node, width, margins, align, height, pam_minf(baseline, height));
    } else {
        *out = atomic(node, width, margins, align, height, height + margins[3]);
    }
    return 0;
}

/* content_baseline: the baseline of the first line inside `node`, `height`
 * tall, below its border-box top; false when None. */
static bool content_baseline(const layout_measure *m, const pam_node *node, float height, size_t depth,
                             bool synthesize, float *out) {
    if (depth > LAYOUT_MAX_DEPTH) {
        return false;
    }
    float insets[4];
    insets_of(node, insets);
    if (node->kind == PAM_KIND_TEXT || node->kind == PAM_KIND_INPUT || node->kind == PAM_KIND_BUTTON) {
        lines text = text_lines(node, INFINITY, m->text_scale, false);
        *out = insets[1] + text.baseline;
        return true;
    }
    size_t count;
    const pam_node *const *kids = layout_children_of(m->children, node->id, &count);
    const pam_node *first = NULL;
    for (size_t i = 0; i < count && first == NULL; i++) {
        if (in_flow(kids[i])) {
            first = kids[i];
        }
    }
    if (first == NULL) {
        return false;
    }
    float margins[4];
    margins_of(first, margins);
    float child_height;
    layout_optf explicit_height = layout_number(first, PAM_PROP_HEIGHT);
    if (explicit_height.some) {
        child_height = explicit_height.value;
    } else if (layout_intrinsic_extent(m, first, AXIS_VERTICAL, INFINITY, INFINITY, depth + 1, &child_height) != 0) {
        return false;
    }
    bool horizontal = flows_horizontally(node);
    float room = height - insets[1] - insets[3] - margins[1] - margins[3] - child_height;
    int64_t alignment;
    if (!layout_integer(first, PAM_PROP_ALIGN_SELF, &alignment) || alignment == 0) {
        alignment = layout_align_items(node, AXIS_HORIZONTAL);
    }
    int64_t placement = horizontal ? alignment : layout_justify_content(node, AXIS_VERTICAL);
    float offset = placement == 2 ? layout_half(room) : placement == 3 ? room : 0.0f;
    float baseline;
    if (!content_baseline(m, first, child_height, depth + 1, synthesize, &baseline)) {
        if (!synthesize) {
            return false;
        }
        baseline = child_height;
    }
    *out = insets[1] + margins[1] + offset + baseline;
    return true;
}

/* ---- line boxes ------------------------------------------------------------------ */

typedef struct line_box {
    size_t first; /* items[first .. first + count] */
    size_t count;
    float width;
    float above;
    float below;
} line_box;

static float inline_gap(const pam_node *node) {
    layout_optf gap = layout_or(layout_number(node, PAM_PROP_GRID_COLUMN_GAP), layout_number(node, PAM_PROP_GAP));
    float value = gap.some && pam_finitef(gap.value) ? gap.value : 0.0f;
    return pam_maxf(value, 0.0f);
}

/* line_boxes: breaks `items` into lines `width` wide; `shifts` (one per item)
 * receives each box's baseline relative to its line's. */
static size_t line_boxes(const pam_node *node, const inline_item *items, size_t count, float width, float gap,
                         float text_scale, line_box *out, float *shifts) {
    lines line_strut = strut(node, text_scale, false);
    bool has_content = false;
    lines content = {0.0f, 0.0f, 0};
    float font_size = pam_maxf(layout_unwrap_or(layout_number(node, PAM_PROP_FONT_SIZE), 14.0f), 1.0f) *
                      layout_node_text_scale(node, text_scale);
    size_t groups = 0;
    float used = 0.0f;
    for (size_t i = 0; i < count; i++) {
        float outer = outer_width(&items[i]);
        if (groups > 0 && used + gap + outer <= width + 0.01f) {
            used += gap + outer;
            out[groups - 1].count++;
        } else {
            used = outer;
            out[groups].first = i;
            out[groups].count = 1;
            groups++;
        }
    }
    for (size_t g = 0; g < groups; g++) {
        line_box *line = &out[g];
        float above = line_strut.baseline;
        float below = line_strut.height - line_strut.baseline;
        for (size_t k = line->first; k < line->first + line->count; k++) {
            const inline_item *item = &items[k];
            float shift;
            switch (item->align) {
            case 3: shift = -font_size * 0.25f - (item->below - item->above) / 2.0f; break;
            case 5:
            case 6:
                if (!has_content) {
                    content = strut(node, text_scale, true);
                    has_content = true;
                }
                shift = item->align == 5 ? item->above - content.baseline
                                         : (content.height - content.baseline) - item->below;
                break;
            default: shift = 0.0f; break;
            }
            shifts[k] = shift;
            if (item->align != 2 && item->align != 4) {
                above = pam_maxf(above, item->above - shift);
                below = pam_maxf(below, item->below + shift);
            }
        }
        /* `top` and `bottom` boxes align with the line box edges and grow it
         * on the other side when taller. */
        for (size_t k = line->first; k < line->first + line->count; k++) {
            const inline_item *item = &items[k];
            if (item->align != 2 && item->align != 4) {
                continue;
            }
            float extent = item->above + item->below;
            if (extent > above + below) {
                if (item->align == 2) {
                    below = extent - above;
                } else {
                    above = extent - below;
                }
            }
        }
        float sum = -0.0f;
        for (size_t k = line->first; k < line->first + line->count; k++) {
            const inline_item *item = &items[k];
            if (item->align == 2) {
                shifts[k] = item->above - above;
            } else if (item->align == 4) {
                shifts[k] = below - item->below;
            }
            sum += outer_width(item);
        }
        line->width = sum + gap * (float)(line->count - 1);
        line->above = above;
        line->below = below;
    }
    return groups;
}

/* items: one box per in-flow child, `width` the line width. */
static layout_status items_of(const layout_measure *m, const pam_node *const *flow, size_t count, float width,
                              size_t depth, inline_item *out) {
    for (size_t i = 0; i < count; i++) {
        LAYOUT_TRY(item_of(m, flow[i], width, pam_finitef(width) ? width : 0.0f, depth + 1, &out[i]));
    }
    return 0;
}

layout_status layout_inline_intrinsic(const layout_measure *m, const pam_node *node, layout_axis axis,
                                      float available_width, size_t depth, float *out) {
    float insets[4];
    insets_of(node, insets);
    float width = pam_finitef(available_width) ? pam_maxf(available_width - insets[0] - insets[2], 0.0f) : INFINITY;
    layout_mark mark = layout_mark_get(m);
    layout_status status = 0;
    size_t count;
    const pam_node **flow = layout_flow_children(m, node->id, false, &count);
    inline_item *items = layout_alloc(m, count ? count : 1, sizeof(inline_item));
    float *shifts = layout_alloc(m, count ? count : 1, sizeof(float));
    line_box *lines_out = layout_alloc(m, count ? count : 1, sizeof(line_box));
    if (flow == NULL || items == NULL || shifts == NULL || lines_out == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    if ((status = items_of(m, flow, count, width, depth, items)) != 0) {
        goto done;
    }
    size_t line_count = line_boxes(node, items, count, width, inline_gap(node), m->text_scale, lines_out, shifts);
    if (axis == AXIS_HORIZONTAL) {
        float widest = 0.0f;
        for (size_t i = 0; i < line_count; i++) {
            widest = pam_maxf(widest, lines_out[i].width);
        }
        *out = widest + insets[0] + insets[2];
    } else {
        float total = -0.0f;
        for (size_t i = 0; i < line_count; i++) {
            total += lines_out[i].above + lines_out[i].below;
        }
        *out = total + insets[1] + insets[3];
    }
done:
    layout_release(m, mark);
    return status;
}

layout_status layout_inline_layout(struct layout_context *context, const pam_node *node, pam_layout inner,
                                   size_t depth, pam_u64_map *output) {
    const layout_measure *m = layout_context_measure(context);
    float gap = inline_gap(node);
    layout_mark mark = layout_mark_get(m);
    layout_status status = 0;
    size_t count;
    const pam_node **flow = layout_flow_children(m, node->id, false, &count);
    inline_item *items = layout_alloc(m, count ? count : 1, sizeof(inline_item));
    float *shifts = layout_alloc(m, count ? count : 1, sizeof(float));
    line_box *lines_out = layout_alloc(m, count ? count : 1, sizeof(line_box));
    if (flow == NULL || items == NULL || shifts == NULL || lines_out == NULL) {
        status = PAM_LAYOUT_OUT_OF_MEMORY;
        goto done;
    }
    if ((status = items_of(m, flow, count, inner.width, depth, items)) != 0) {
        goto done;
    }
    size_t line_count = line_boxes(node, items, count, inner.width, gap, m->text_scale, lines_out, shifts);
    float total = -0.0f;
    for (size_t i = 0; i < line_count; i++) {
        total += lines_out[i].above + lines_out[i].below;
    }
    int64_t placement = flows_horizontally(node) ? layout_align_items(node, AXIS_HORIZONTAL)
                                                 : layout_justify_content(node, AXIS_VERTICAL);
    float free_space = inner.height - total;
    float top = inner.y + (placement == 2 ? free_space / 2.0f : placement == 3 ? free_space : 0.0f);
    int64_t text_align = layout_integer_or(node, PAM_PROP_TEXT_ALIGN, 1);
    for (size_t l = 0; l < line_count; l++) {
        const line_box *line = &lines_out[l];
        float line_free = inner.width - line->width;
        float x = inner.x + (text_align == 2 ? line_free / 2.0f : text_align == 3 ? line_free : 0.0f);
        float baseline = top + line->above;
        for (size_t k = line->first; k < line->first + line->count; k++) {
            const inline_item *item = &items[k];
            pam_layout frame = {x + item->margins[0], baseline + shifts[k] - item->baseline, item->width,
                                item->height};
            if ((status = layout_place(context, item->node->id, frame, depth + 1, output)) != 0) {
                goto done;
            }
            x += outer_width(item) + gap;
        }
        top += line->above + line->below;
    }
done:
    layout_release(m, mark);
    return status;
}

/* ---- anonymous block boxes ------------------------------------------------------- */

typedef struct overlay_entry {
    const pam_node **items;
    size_t count;
} overlay_entry;

struct pam_children_overlay {
    pam_node *nodes; /* anonymous blocks: id ANONYMOUS_BASE + i */
    size_t node_count;
    pam_property *properties;
    const pam_node **items;
    overlay_entry *entries;
    size_t entry_count;
    pam_u64_map index; /* parent or anonymous id -> entry */
};

const pam_node *const *pam_children_overlay_of(const struct pam_children_overlay *overlay, uint64_t parent,
                                               size_t *count, bool *found) {
    const pam_map_value *value = pam_u64_map_get(&overlay->index, parent);
    *found = value != NULL;
    if (value == NULL) {
        *count = 0;
        return NULL;
    }
    const overlay_entry *entry = &overlay->entries[value->u];
    *count = entry->count;
    return entry->count > 0 ? entry->items : NULL;
}

const pam_node *layout_anonymous_node(const pam_children *children, uint64_t id) {
    const struct pam_children_overlay *overlay = children->overlay;
    if (overlay == NULL || id < LAYOUT_ANONYMOUS_BASE || id - LAYOUT_ANONYMOUS_BASE >= overlay->node_count) {
        return NULL;
    }
    return &overlay->nodes[id - LAYOUT_ANONYMOUS_BASE];
}

static bool inherited(uint16_t key) {
    switch (key) {
    case PAM_PROP_FONT_SIZE:
    case PAM_PROP_FONT_FAMILY:
    case PAM_PROP_FONT_WEIGHT:
    case PAM_PROP_FONT_STYLE:
    case PAM_PROP_LINE_HEIGHT:
    case PAM_PROP_FONT_FEATURE_SETTINGS:
    case PAM_PROP_LENGTH_UNITS:
    case PAM_PROP_TEXT_ALLOW_FONT_SCALING:
    case PAM_PROP_TEXT_MAX_FONT_SIZE_MULTIPLIER:
    case PAM_PROP_TEXT_ALIGN: return true;
    default: return false;
    }
}

/* A parent whose in-flow children mix inline-level and block boxes. */
static bool mixes(const pam_node *parent, const pam_node *const *kids, size_t count) {
    if (flows_horizontally(parent) || !container(parent)) {
        return false;
    }
    bool any_inline = false, any_block = false;
    for (size_t i = 0; i < count; i++) {
        if (!in_flow(kids[i])) {
            continue;
        }
        if (level(kids[i]) != 0) {
            any_inline = true;
        } else {
            any_block = true;
        }
    }
    return any_inline && any_block;
}

void layout_anonymous_free(struct pam_children_overlay *overlay) {
    if (overlay == NULL) {
        return;
    }
    free(overlay->nodes);
    free(overlay->properties);
    free(overlay->items);
    free(overlay->entries);
    pam_u64_map_free(&overlay->index);
    free(overlay);
}

/* anonymous_blocks + regroup: NULL with *failed false when the tree needs
 * none. */
struct pam_children_overlay *layout_anonymous_build(const pam_tree *tree, const pam_children *children,
                                                    bool *failed) {
    *failed = false;
    bool any = false;
    for (uint32_t i = 0; i < tree->count && !any; i++) {
        any = pam_node_get(&tree->nodes[i], PAM_PROP_INLINE_LEVEL) != NULL;
    }
    if (!any) {
        return NULL;
    }
    /* Pass 1: count the runs and the parents that have some. */
    size_t runs = 0, parents = 0, slots = 0;
    for (uint32_t p = 0; p < tree->count; p++) {
        const pam_node *parent = &tree->nodes[p];
        size_t count;
        const pam_node *const *kids = pam_children_of(children, parent->id, &count);
        if (count == 0 || !mixes(parent, kids, count)) {
            continue;
        }
        parents++;
        slots += count;
        bool open = false;
        for (size_t i = 0; i < count; i++) {
            if (!in_flow(kids[i])) {
                continue;
            }
            if (level(kids[i]) != 0) {
                if (!open) {
                    runs++;
                    open = true;
                }
            } else {
                open = false;
            }
        }
    }
    if (runs == 0) {
        return NULL;
    }
    struct pam_children_overlay *overlay = calloc(1, sizeof(*overlay));
    if (overlay == NULL) {
        *failed = true;
        return NULL;
    }
    pam_u64_map_init(&overlay->index);
    overlay->nodes = calloc(runs, sizeof(pam_node));
    overlay->properties = calloc(runs * 10, sizeof(pam_property));
    overlay->items = calloc(2 * slots, sizeof(pam_node *));
    overlay->entries = calloc(parents + runs, sizeof(overlay_entry));
    if (overlay->nodes == NULL || overlay->properties == NULL || overlay->items == NULL || overlay->entries == NULL) {
        layout_anonymous_free(overlay);
        *failed = true;
        return NULL;
    }
    /* Pass 2: the blocks (ids in ascending parent order, then run order) and
     * the regrouped lists: each block takes the place of its first member. */
    size_t used = 0;
    for (uint32_t p = 0; p < tree->count; p++) {
        const pam_node *parent = &tree->nodes[p];
        size_t count;
        const pam_node *const *kids = pam_children_of(children, parent->id, &count);
        if (count == 0 || !mixes(parent, kids, count)) {
            continue;
        }
        overlay_entry *siblings = &overlay->entries[overlay->entry_count];
        pam_map_value value;
        memset(&value, 0, sizeof(value));
        value.u = overlay->entry_count++;
        if (!pam_u64_map_put(&overlay->index, parent->id, value)) {
            layout_anonymous_free(overlay);
            *failed = true;
            return NULL;
        }
        siblings->items = &overlay->items[used];
        used += count;
        /* Members of the open run, in sibling order, are appended to the
         * block's own list after the sibling list is complete. */
        bool open = false;
        for (size_t i = 0; i < count; i++) {
            const pam_node *kid = kids[i];
            bool flow_member = in_flow(kid) && level(kid) != 0;
            if (in_flow(kid) && level(kid) == 0) {
                open = false;
            }
            if (!flow_member) {
                siblings->items[siblings->count++] = kid;
                continue;
            }
            if (!open) {
                size_t n = overlay->node_count++;
                pam_node *block = &overlay->nodes[n];
                block->id = LAYOUT_ANONYMOUS_BASE + n;
                block->parent = parent->id;
                block->index = kid->index;
                block->kind = PAM_KIND_COLUMN;
                block->owned_properties = 0;
                block->properties = &overlay->properties[n * 10];
                for (uint16_t k = 0; k < parent->property_count && block->property_count < 10; k++) {
                    if (inherited(parent->properties[k].key)) {
                        block->properties[block->property_count++] = parent->properties[k];
                    }
                }
                block->property_capacity = block->property_count;
                siblings->items[siblings->count++] = block;
                overlay_entry *block_entry = &overlay->entries[overlay->entry_count];
                memset(&value, 0, sizeof(value));
                value.u = overlay->entry_count++;
                if (!pam_u64_map_put(&overlay->index, block->id, value)) {
                    layout_anonymous_free(overlay);
                    *failed = true;
                    return NULL;
                }
                block_entry->items = NULL;
                open = true;
            }
        }
        /* The blocks' member lists: a second walk in sibling order. */
        size_t block_index = overlay->node_count;
        for (size_t i = 0; i < siblings->count; i++) {
            if (siblings->items[i]->id >= LAYOUT_ANONYMOUS_BASE) {
                block_index--;
            }
        }
        open = false;
        overlay_entry *members = NULL;
        for (size_t i = 0; i < count; i++) {
            const pam_node *kid = kids[i];
            if (in_flow(kid) && level(kid) == 0) {
                open = false;
                continue;
            }
            if (!(in_flow(kid) && level(kid) != 0)) {
                continue;
            }
            if (!open) {
                const pam_map_value *entry =
                    pam_u64_map_get(&overlay->index, LAYOUT_ANONYMOUS_BASE + block_index++);
                members = &overlay->entries[entry->u];
                members->items = &overlay->items[used];
                members->count = 0;
                open = true;
            }
            members->items[members->count++] = kid;
            used++;
        }
    }
    return overlay;
}

#endif
