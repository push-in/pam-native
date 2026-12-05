/* Desktop-only helpers of layout.rs (pam-desktop-engine): CSS lengths
 * (`LengthUnits`, LayoutUnit truncation), Blink's centring, scrollbar
 * gutters, the tab bar area and the flex alignment of table cells. */
#include "layout_internal.h"

#if PAM_ENGINE_DESKTOP

#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "desktop_layout.h"

/* is_fixed_length: lengths Blink resolves with MinimumValueForLength /
 * ValueForLength become LayoutUnit(float), truncated toward zero on the
 * 1/64 px grid. Borders snap to device pixels instead. */
static bool is_fixed_length(uint16_t key) {
    switch (key) {
    case PAM_PROP_WIDTH:
    case PAM_PROP_HEIGHT:
    case PAM_PROP_MIN_WIDTH:
    case PAM_PROP_MIN_HEIGHT:
    case PAM_PROP_MAX_WIDTH:
    case PAM_PROP_MAX_HEIGHT:
    case PAM_PROP_PADDING:
    case PAM_PROP_PADDING_HORIZONTAL:
    case PAM_PROP_PADDING_VERTICAL:
    case PAM_PROP_PADDING_LEFT:
    case PAM_PROP_PADDING_TOP:
    case PAM_PROP_PADDING_RIGHT:
    case PAM_PROP_PADDING_BOTTOM:
    case PAM_PROP_MARGIN:
    case PAM_PROP_MARGIN_HORIZONTAL:
    case PAM_PROP_MARGIN_VERTICAL:
    case PAM_PROP_MARGIN_LEFT:
    case PAM_PROP_MARGIN_TOP:
    case PAM_PROP_MARGIN_RIGHT:
    case PAM_PROP_MARGIN_BOTTOM:
    case PAM_PROP_GAP:
    case PAM_PROP_GRID_COLUMN_GAP:
    case PAM_PROP_GRID_ROW_GAP:
    case PAM_PROP_LEFT:
    case PAM_PROP_TOP:
    case PAM_PROP_RIGHT:
    case PAM_PROP_BOTTOM: return true;
    default: return false;
    }
}

/* fixed_length: LayoutUnit(float), toward zero on the 1/64 px grid. */
static float fixed_length(float value) {
    return pam_finitef(value) ? truncf(value * 64.0f) / 64.0f : value;
}

/* str::trim on [*start, *end). */
static void trim_range(const uint8_t *text, size_t *start, size_t *end) {
    while (*start < *end) {
        uint32_t code_point;
        size_t next = pam_utf8_next(text, *end, *start, &code_point);
        if (!pam_char_is_whitespace(code_point)) {
            break;
        }
        *start = next;
    }
    while (*end > *start) {
        uint32_t code_point;
        size_t previous = pam_utf8_previous(text, *end, &code_point);
        if (!pam_char_is_whitespace(code_point)) {
            break;
        }
        *end = previous;
    }
}

/* length_unit(units, key) == Some("ch"): the first `property=unit` pair
 * whose trimmed property is the decimal key decides. */
static bool length_unit_is_ch(const uint8_t *units, size_t length, uint16_t key) {
    char id[8];
    int id_length = snprintf(id, sizeof(id), "%u", (unsigned)key);
    size_t start = 0;
    while (start <= length) {
        size_t end = start;
        while (end < length && units[end] != ';') {
            end++;
        }
        size_t equals = start;
        while (equals < end && units[equals] != '=') {
            equals++;
        }
        if (equals < end) {
            size_t property_start = start, property_end = equals;
            trim_range(units, &property_start, &property_end);
            if (property_end - property_start == (size_t)id_length &&
                memcmp(units + property_start, id, (size_t)id_length) == 0) {
                size_t unit_start = equals + 1, unit_end = end;
                trim_range(units, &unit_start, &unit_end);
                return unit_end - unit_start == 2 && units[unit_start] == 'c' && units[unit_start + 1] == 'h';
            }
        }
        start = end + 1;
    }
    return false;
}

static int compare_property(const void *a, const void *b) {
    uint16_t x = ((const pam_property *)a)->key, y = ((const pam_property *)b)->key;
    return (x > y) - (x < y);
}

#define CH_ZEROS 64

/* ch_width: the advance of "0" in the node's font, measured by the host over
 * 64 zeros; without a host measurer CSS's fallback of half an em. */
static float ch_width(const pam_node *node) {
    float size;
    if (!pam_value_as_number(pam_node_get(node, PAM_PROP_FONT_SIZE), &size) || !pam_finitef(size) ||
        !(size > 0.0f)) {
        size = 14.0f;
    }
    static const char zeros[CH_ZEROS + 1] =
        "0000000000000000000000000000000000000000000000000000000000000000";
    pam_property properties[PAM_MAX_PROPERTIES_PER_NODE + 1];
    uint16_t count = 0;
    for (uint16_t i = 0; i < node->property_count && count < PAM_MAX_PROPERTIES_PER_NODE; i++) {
        uint16_t key = node->properties[i].key;
        if (key == PAM_PROP_TEXT_SPANS || key == PAM_PROP_TEXT_SPAN_BOXES || key == PAM_PROP_LENGTH_UNITS ||
            key == PAM_PROP_PADDING || key == PAM_PROP_TEXT) {
            continue;
        }
        properties[count++] = node->properties[i];
    }
    pam_property text;
    memset(&text, 0, sizeof(text));
    text.key = PAM_PROP_TEXT;
    text.value.tag = PAM_VALUE_STRING;
    text.value.u.bytes = (const uint8_t *)zeros;
    text.value.length = CH_ZEROS;
    properties[count++] = text;
    qsort(properties, count, sizeof(pam_property), compare_property);
    pam_node probe = *node;
    probe.id = node->id ^ ((uint64_t)1 << 62);
    probe.owned_properties = 0;
    probe.property_count = count;
    probe.property_capacity = count;
    probe.properties = properties;
    PamTextMeasureResult measured;
    if (pam_text_measure(&probe, INFINITY, 1.0f, &measured)) {
        float width = measured.width / (float)CH_ZEROS;
        if (pam_finitef(width) && width > 0.0f) {
            return width;
        }
    }
    return size / 2.0f;
}

layout_optf pam_desktop_layout_number(const pam_node *node, uint16_t key) {
    float value;
    if (!pam_value_as_number(pam_node_get(node, key), &value)) {
        return layout_none();
    }
    const pam_value *units = pam_node_get(node, PAM_PROP_LENGTH_UNITS);
    if (units != NULL && units->tag == PAM_VALUE_STRING && length_unit_is_ch(units->u.bytes, units->length, key)) {
        return layout_some(value * ch_width(node));
    }
    if (is_fixed_length(key)) {
        return layout_some(fixed_length(value));
    }
    return layout_some(value);
}

float layout_half(float free_space) {
    return truncf(roundf(free_space * 64.0f) / 2.0f) / 64.0f;
}

/* ---- scrollbar gutters ------------------------------------------------------ */

float layout_classic_bar_thickness(const pam_node *node) {
    layout_optf px = layout_number(node, PAM_PROP_SCROLLBAR_THICKNESS);
    if (px.some) {
        return pam_clampf(px.value, 0.0f, 64.0f);
    }
    int64_t width;
    bool has_width = layout_integer(node, PAM_PROP_SCROLLBAR_WIDTH, &width);
    if (has_width && width == 2) {
        return PAM_DESKTOP_SCROLLBAR_GUTTER_THIN;
    }
    if ((has_width ? width : 1) == 1 && pam_node_get(node, PAM_PROP_SCROLLBAR_COLOR) != NULL) {
        return LAYOUT_SCROLLBAR_GUTTER_AUTO;
    }
    return 0.0f;
}

bool layout_classic_auto_gutter(const pam_node *node) {
    return layout_integer_or(node, PAM_PROP_SCROLLBAR_GUTTER, 1) < 2 && !layout_boolean(node, PAM_PROP_LIST_HORIZONTAL) &&
           layout_classic_bar_thickness(node) > 0.0f;
}

layout_pair layout_scrollbar_gutter_when(const pam_node *node, bool overflowing) {
    layout_pair none = {0.0f, 0.0f};
    int64_t mode = layout_integer_or(node, PAM_PROP_SCROLLBAR_GUTTER, 1);
    if (mode < 2 && overflowing && layout_classic_auto_gutter(node)) {
        mode = 2;
    }
    if (mode < 2 || layout_boolean(node, PAM_PROP_SCROLL_HORIZONTAL) || layout_boolean(node, PAM_PROP_LIST_HORIZONTAL)) {
        return none;
    }
    float thickness;
    layout_optf px = layout_number(node, PAM_PROP_SCROLLBAR_THICKNESS);
    if (px.some) {
        thickness = pam_clampf(px.value, 0.0f, 64.0f);
    } else {
        switch (layout_integer_or(node, PAM_PROP_SCROLLBAR_WIDTH, 1)) {
        case 2: thickness = PAM_DESKTOP_SCROLLBAR_GUTTER_THIN; break;
        case 3: thickness = 0.0f; break;
        default: thickness = LAYOUT_SCROLLBAR_GUTTER_AUTO; break;
        }
    }
    layout_pair gutter = {mode == 3 ? thickness : 0.0f, thickness};
    return gutter;
}

layout_pair layout_scrollbar_gutter(const pam_node *node) {
    return layout_scrollbar_gutter_when(node, false);
}

/* ---- window height and content-sized lists --------------------------------- */

static _Thread_local float window_height = INFINITY;

void layout_set_window_height(float height) {
    window_height = height;
}

float layout_window_height(void) {
    return window_height;
}

bool layout_content_sized_list(const pam_node *node, layout_axis axis) {
    return axis == AXIS_VERTICAL && node->kind == PAM_KIND_VIRTUAL_LIST && !layout_boolean(node, PAM_PROP_LIST_HORIZONTAL);
}

/* ---- text fields -------------------------------------------------------------- */

/* kFontFamiliesWithInvalidCharWidth: a text field in them is sized by the
 * width of a `0`. */
static const char *const families_with_invalid_char_width[34] = {
    "American Typewriter", "Arial Hebrew", "Chalkboard", "Cochin", "Corsiva Hebrew", "Courier",
    "Euphemia UCAS", "Geneva", "Gill Sans", "Hei", "Helvetica", "Hoefler Text", "InaiMathi", "Kai",
    "Lucida Grande", "Marker Felt", "Monaco", "Mshtakan", "New Peninim MT", "Osaka", "Raanana", "STHeiti",
    "Symbol", "Times", "Apple Braille", "Apple LiGothic", "Apple LiSung", "Apple Symbols", "AppleGothic",
    "AppleMyungjo", "#GungSeo", "#HeadLineA", "#PCMyungjo", "#PilGi"};

/* entry.trim().trim_matches(['"', '\'']).trim() */
static void trim_family_entry(const uint8_t *text, size_t *start, size_t *end) {
    trim_range(text, start, end);
    while (*start < *end && (text[*start] == '"' || text[*start] == '\'')) {
        (*start)++;
    }
    while (*end > *start && (text[*end - 1] == '"' || text[*end - 1] == '\'')) {
        (*end)--;
    }
    trim_range(text, start, end);
}

/* text_field_width: Blink's TextFieldIntrinsicInlineSize from the host's
 * text-control metrics; false without them. */
bool layout_text_field_width(const pam_node *node, float device_text_scale, float *out) {
    float text_scale = layout_node_text_scale(node, device_text_scale);
    float metrics[3];
    if (!pam_text_control_metrics(node, text_scale, metrics)) {
        return false;
    }
    float average = metrics[0], maximum = metrics[1], zero = metrics[2];
    int64_t size;
    float factor = layout_integer(node, PAM_PROP_INPUT_SIZE, &size) && size > 0 ? (float)size : 20.0f;
    /* Blink checks the first family of the authored list, as written. */
    const uint8_t *family = (const uint8_t *)"";
    size_t family_length = 0;
    const pam_value *list = pam_node_get(node, PAM_PROP_FONT_FAMILY);
    if (list != NULL && list->tag == PAM_VALUE_STRING) {
        size_t start = 0, length = list->length;
        while (start <= length) {
            size_t end = start;
            while (end < length && list->u.bytes[end] != ',') {
                end++;
            }
            size_t entry_start = start, entry_end = end;
            trim_family_entry(list->u.bytes, &entry_start, &entry_end);
            if (entry_end > entry_start) {
                family = list->u.bytes + entry_start;
                family_length = entry_end - entry_start;
                break;
            }
            start = end + 1;
        }
    }
    float letter_spacing = layout_unwrap_or(layout_number(node, PAM_PROP_LETTER_SPACING), 0.0f) * text_scale;
    float zero_glyph = zero - letter_spacing;
    bool listed = false;
    for (size_t i = 0; i < 34 && !listed; i++) {
        size_t n = strlen(families_with_invalid_char_width[i]);
        listed = n == family_length && memcmp(family, families_with_invalid_char_width[i], n) == 0;
    }
    bool trusted = !(family_length > 0 && family[0] == '.') && !listed &&
                   !(zero_glyph > 0.0f && average > zero_glyph * 1.7f);
    float width;
    if (trusted) {
        /* GetAvgCharWidth: rounded only when that makes it wider. */
        float character = pam_maxf(average, roundf(average));
        width = character * factor;
        if (maximum > character) {
            width += maximum - character;
        }
    } else {
        width = zero * factor;
    }
    *out = ceilf(width);
    return true;
}

/* ---- min-content measurement ------------------------------------------------ */

static _Thread_local bool min_content_flag;

bool layout_min_content_enter(void) {
    bool previous = min_content_flag;
    min_content_flag = true;
    return previous;
}

void layout_min_content_exit(bool previous) {
    min_content_flag = previous;
}

bool layout_in_min_content(void) {
    return min_content_flag;
}

/* ---- tab bar ----------------------------------------------------------------- */

pam_layout layout_tab_scene_area(const pam_node *node, pam_layout inner) {
    switch (layout_integer_or(node, PAM_PROP_TAB_POSITION, 1)) {
    case 2:
        inner.y = inner.y + pam_minf(PAM_DESKTOP_TAB_BAR_TOP_HEIGHT, inner.height);
        inner.height = pam_maxf(inner.height - PAM_DESKTOP_TAB_BAR_TOP_HEIGHT, 0.0f);
        return inner;
    case 3:
        inner.x = inner.x + pam_minf(PAM_DESKTOP_TAB_BAR_RAIL_WIDTH, inner.width);
        inner.width = pam_maxf(inner.width - PAM_DESKTOP_TAB_BAR_RAIL_WIDTH, 0.0f);
        return inner;
    default: inner.height = pam_maxf(inner.height - PAM_DESKTOP_TAB_BAR_BOTTOM_HEIGHT, 0.0f); return inner;
    }
}

/* ---- flex alignment ---------------------------------------------------------- */

int64_t layout_justify_content(const pam_node *node, layout_axis axis) {
    int64_t value;
    if (layout_integer(node, PAM_PROP_JUSTIFY_CONTENT, &value)) {
        return value;
    }
    if (axis == AXIS_VERTICAL && layout_table_cell_alignment(node, &value)) {
        return value;
    }
    return 1;
}

int64_t layout_align_items(const pam_node *node, layout_axis axis) {
    int64_t value;
    if (layout_integer(node, PAM_PROP_ALIGN_ITEMS, &value)) {
        return value;
    }
    if (axis == AXIS_HORIZONTAL && layout_table_cell_alignment(node, &value)) {
        return value;
    }
    return 4;
}

/* padding_border_main: padding plus border of `node` along `axis`. */
float layout_padding_border_main(const pam_node *node, layout_axis axis) {
    layout_optf all_value = layout_number(node, PAM_PROP_PADDING);
    float all = all_value.some && pam_finitef(all_value.value) && all_value.value >= 0.0f ? all_value.value : 0.0f;
    layout_edges4 border = layout_border_edges(node);
    uint16_t side_key = axis == AXIS_HORIZONTAL ? PAM_PROP_PADDING_HORIZONTAL : PAM_PROP_PADDING_VERTICAL;
    uint16_t start_key = axis == AXIS_HORIZONTAL ? PAM_PROP_PADDING_LEFT : PAM_PROP_PADDING_TOP;
    uint16_t end_key = axis == AXIS_HORIZONTAL ? PAM_PROP_PADDING_RIGHT : PAM_PROP_PADDING_BOTTOM;
    layout_optf v = layout_number(node, side_key);
    float side = v.some && pam_finitef(v.value) && v.value >= 0.0f ? v.value : all;
    v = layout_number(node, start_key);
    float start = v.some && pam_finitef(v.value) && v.value >= 0.0f ? v.value : side;
    v = layout_number(node, end_key);
    float end = v.some && pam_finitef(v.value) && v.value >= 0.0f ? v.value : side;
    if (axis == AXIS_HORIZONTAL) {
        return start + end + border.left + border.right;
    }
    return start + end + border.top + border.bottom;
}

#endif
