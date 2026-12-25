/* Text extent estimation of the layout (port of layout.rs: text_extent,
 * wrapped_text_lines_with_metrics, text widths and leaf_intrinsic). */
#include <math.h>
#include <stdatomic.h>
#include <stdlib.h>
#include <string.h>

#include "layout_internal.h"

#define DEFAULT_SWITCH_WIDTH 46.5f
#define DEFAULT_SWITCH_HEIGHT 27.0f

/* Host switch control size (bits of f32; 0 = the default above). */
static atomic_uint_least32_t host_switch_width;
static atomic_uint_least32_t host_switch_height;

static uint32_t f32_bits(float value) {
    uint32_t bits;
    memcpy(&bits, &value, sizeof(bits));
    return bits;
}

static float f32_from_bits(uint32_t bits) {
    float value;
    memcpy(&value, &bits, sizeof(value));
    return value;
}

void pam_layout_set_host_switch_size(float width, float height) {
    bool valid = pam_finitef(width) && width > 0.0f && pam_finitef(height) && height > 0.0f;
    if (!valid) {
        width = 0.0f;
        height = 0.0f;
    }
    atomic_store_explicit(&host_switch_width, f32_bits(width), memory_order_relaxed);
    atomic_store_explicit(&host_switch_height, f32_bits(height), memory_order_relaxed);
}

uint64_t pam_layout_host_switch_key(void) {
    return (uint64_t)atomic_load_explicit(&host_switch_width, memory_order_relaxed) << 32 |
           (uint64_t)atomic_load_explicit(&host_switch_height, memory_order_relaxed);
}

float layout_switch_extent(layout_axis axis) {
    float host;
    float fallback;
    if (axis == AXIS_HORIZONTAL) {
        host = f32_from_bits((uint32_t)atomic_load_explicit(&host_switch_width, memory_order_relaxed));
        fallback = DEFAULT_SWITCH_WIDTH;
    } else {
        host = f32_from_bits((uint32_t)atomic_load_explicit(&host_switch_height, memory_order_relaxed));
        fallback = DEFAULT_SWITCH_HEIGHT;
    }
    return host > 0.0f ? host : fallback;
}

const pam_glyph_advances *layout_glyph_advances(const layout_measure *m, uint64_t id) {
    if (m->text_metrics == NULL) {
        return NULL;
    }
    return pam_text_metrics_get(m->text_metrics, id);
}

#if PAM_ENGINE_DESKTOP
/* A Button with authored padding is a CSS box sized by its label; an
 * unstyled one keeps the platform control minimum. */
static float button_extent(const layout_measure *m, const pam_node *node, layout_axis axis,
                           const pam_glyph_advances *glyph_advances) {
    layout_edges4 border = layout_border_edges(node);
    if (axis == AXIS_HORIZONTAL) {
        float padding = layout_unwrap_or(
            layout_or(layout_number(node, PAM_PROP_PADDING_HORIZONTAL), layout_number(node, PAM_PROP_PADDING)), 0.0f);
        float left = pam_maxf(layout_unwrap_or(layout_number(node, PAM_PROP_PADDING_LEFT), padding), 0.0f);
        float right = pam_maxf(layout_unwrap_or(layout_number(node, PAM_PROP_PADDING_RIGHT), padding), 0.0f);
        float extent = layout_text_extent(m, node, axis, INFINITY, m->text_scale, glyph_advances) + left + right +
                       border.left + border.right;
        bool styled = layout_number(node, PAM_PROP_PADDING_HORIZONTAL).some || layout_number(node, PAM_PROP_PADDING).some ||
                      layout_number(node, PAM_PROP_PADDING_LEFT).some || layout_number(node, PAM_PROP_PADDING_RIGHT).some;
        return styled ? extent : pam_maxf(extent, 100.0f);
    }
    layout_optf padding =
        layout_or(layout_number(node, PAM_PROP_PADDING_VERTICAL), layout_number(node, PAM_PROP_PADDING));
    layout_optf top = layout_or(layout_number(node, PAM_PROP_PADDING_TOP), padding);
    layout_optf bottom = layout_or(layout_number(node, PAM_PROP_PADDING_BOTTOM), padding);
    if (!top.some && !bottom.some) {
        return LAYOUT_DEFAULT_CONTROL_HEIGHT;
    }
    return layout_text_extent(m, node, axis, INFINITY, m->text_scale, glyph_advances) +
           pam_maxf(layout_unwrap_or(top, 0.0f), 0.0f) + pam_maxf(layout_unwrap_or(bottom, 0.0f), 0.0f) + border.top +
           border.bottom;
}
#endif

float layout_leaf_intrinsic(const layout_measure *m, const pam_node *node, layout_axis axis,
                            const pam_glyph_advances *glyph_advances) {
#if PAM_ENGINE_DESKTOP
    if (node->kind == PAM_KIND_BUTTON) {
        return button_extent(m, node, axis, glyph_advances);
    }
#endif
    if (axis == AXIS_HORIZONTAL) {
        switch (node->kind) {
        case PAM_KIND_TEXT: return layout_text_extent(m, node, axis, INFINITY, m->text_scale, glyph_advances);
        case PAM_KIND_SWITCH: return layout_switch_extent(AXIS_HORIZONTAL);
        case PAM_KIND_ACTIVITY_INDICATOR: return LAYOUT_DEFAULT_CONTROL_HEIGHT;
        case PAM_KIND_IMAGE:
        case PAM_KIND_IMAGE_BACKGROUND: return LAYOUT_DEFAULT_IMAGE_HEIGHT;
        case PAM_KIND_SPACER: return 8.0f;
        case PAM_KIND_STATUS_BAR: return 0.0f;
        default: return 100.0f;
        }
    }
    switch (node->kind) {
    case PAM_KIND_BUTTON:
    case PAM_KIND_PRESSABLE:
    case PAM_KIND_ACTIVITY_INDICATOR: return LAYOUT_DEFAULT_CONTROL_HEIGHT;
    case PAM_KIND_SWITCH: return layout_switch_extent(AXIS_VERTICAL);
    case PAM_KIND_IMAGE:
    case PAM_KIND_IMAGE_BACKGROUND: return LAYOUT_DEFAULT_IMAGE_HEIGHT;
    case PAM_KIND_LIST:
    case PAM_KIND_SECTION_LIST:
    case PAM_KIND_VIRTUAL_LIST:
    case PAM_KIND_SCROLL:
    case PAM_KIND_REFRESH_CONTROL: return LAYOUT_DEFAULT_LIST_HEIGHT;
    case PAM_KIND_SPACER: return 8.0f;
    case PAM_KIND_STATUS_BAR: return 0.0f;
    default: return LAYOUT_DEFAULT_CONTROL_HEIGHT;
    }
}

static float estimated_character_width(uint32_t character, float font_size) {
    float em;
    switch (character) {
    case ' ':
    case '\t': em = 0.25f; break;
    case 'i':
    case '!':
    case '.':
    case ',':
    case ':':
    case ';':
    case '\'': em = 0.23f; break;
    case 'l':
    case '|': em = 0.21f; break;
    case 'r': em = 0.32f; break;
    case 'f':
    case 't': em = 0.42f; break;
    case 'm': em = 0.78f; break;
    case 'w': em = 0.74f; break;
    case 'A':
    case 'C':
    case 'U': em = 0.653f; break;
    case 'B':
    case 'K':
    case 'X': em = 0.628f; break;
    case 'D': em = 0.657f; break;
    case 'E': em = 0.569f; break;
    case 'F':
    case 'J': em = 0.553f; break;
    case 'G': em = 0.682f; break;
    case 'H':
    case 'N': em = 0.714f; break;
    case 'I': em = 0.272f; break;
    case 'L': em = 0.539f; break;
    case 'M': em = 0.874f; break;
    case 'O':
    case 'Q': em = 0.688f; break;
    case 'P': em = 0.631f; break;
    case 'R': em = 0.617f; break;
    case 'S': em = 0.594f; break;
    case 'T':
    case 'Y':
    case 'Z': em = 0.601f; break;
    case 'V': em = 0.637f; break;
    case 'W': em = 0.888f; break;
    case '@': em = 0.95f; break;
    case '%': em = 0.74f; break;
    case '&': em = 0.56f; break;
    default:
        if (character >= '0' && character <= '9') {
            em = 0.56f;
        } else if (character < 128) {
            em = 0.54f;
        } else {
            em = 1.0f;
        }
        break;
    }
    return font_size * em;
}

static float measured_character_width(uint32_t character, float font_size, const pam_glyph_advances *glyph_advances) {
    float advance;
    if (glyph_advances != NULL && pam_glyph_advance(glyph_advances, character, &advance) && advance > 0.0f) {
        return advance * font_size;
    }
    return estimated_character_width(character, font_size);
}

static float raw_text_width(const uint8_t *text, size_t length, float font_size, float letter_spacing,
                            const pam_glyph_advances *glyph_advances) {
    float width = 0.0f;
    size_t i = 0;
    while (i < length) {
        uint32_t character;
        i = pam_utf8_next(text, length, i, &character);
        width += measured_character_width(character, font_size, glyph_advances);
        if (i < length) {
            width += letter_spacing;
        }
    }
    return width;
}

static float platform_text_width(float width, bool has_glyph_metrics) {
    if (has_glyph_metrics) {
        return width > 0.0f ? width * 1.02f + 0.5f : 0.0f;
    }
    return width > 0.0f ? width * 1.09f + 0.5f : 0.0f;
}

float layout_measured_text_width(const uint8_t *text, size_t length, float font_size, float letter_spacing,
                                 const pam_glyph_advances *glyph_advances) {
    return platform_text_width(raw_text_width(text, length, font_size, letter_spacing, glyph_advances),
                               glyph_advances != NULL);
}

static void sink_push(layout_line_sink *sink, const uint8_t *base, const uint8_t *line, size_t length) {
    if (sink->lines != NULL && sink->count < sink->capacity) {
        sink->lines[sink->count * 2] = (size_t)(line - base);
        sink->lines[sink->count * 2 + 1] = length;
    }
    sink->count++;
    if (sink->measure) {
        float width =
            layout_measured_text_width(line, length, sink->font_size, sink->letter_spacing, sink->glyph_advances);
        sink->max_width = pam_maxf(sink->max_width, width);
    }
}

/* str::trim_end: drops trailing char::is_whitespace code points. */
static size_t trim_end_length(const uint8_t *text, size_t length) {
    while (length > 0) {
        uint32_t character;
        size_t previous = pam_utf8_previous(text, length, &character);
        if (!pam_char_is_whitespace(character)) {
            break;
        }
        length = previous;
    }
    return length;
}

void layout_wrapped_text_lines_with_metrics(const uint8_t *text, size_t length, float font_size, float letter_spacing,
                                            float available_width, const pam_glyph_advances *glyph_advances,
                                            layout_line_sink *sink) {
    bool wrap = pam_finitef(available_width) && !(available_width <= 0.0f);
    size_t line_start = 0;
    for (;;) {
        size_t line_end = line_start;
        while (line_end < length && text[line_end] != '\n') {
            line_end++;
        }
        const uint8_t *hard_line = text + line_start;
        size_t hard_length = line_end - line_start;
        if (!wrap || hard_length == 0) {
            sink_push(sink, text, hard_line, hard_length);
        } else {
            size_t start = 0;
            bool has_break = false;
            size_t last_break = 0;
            float width = 0.0f;
            size_t offset = 0;
            while (offset < hard_length) {
                uint32_t character;
                size_t next = pam_utf8_next(hard_line, hard_length, offset, &character);
                float glyph_width = measured_character_width(character, font_size, glyph_advances);
                float advance = glyph_width + (offset > start ? letter_spacing : 0.0f);
                if (pam_char_is_whitespace(character)) {
                    has_break = true;
                    last_break = offset;
                }
                float fit_tolerance = pam_maxf(0.5f, font_size * 0.02f);
                if (platform_text_width(width + advance, glyph_advances != NULL) > available_width + fit_tolerance &&
                    offset > start) {
                    size_t end = has_break && last_break > start ? last_break : offset;
                    sink_push(sink, text, hard_line + start, trim_end_length(hard_line + start, end - start));
                    if (end < offset) {
                        size_t position = end;
                        bool found = false;
                        while (position < hard_length) {
                            uint32_t c;
                            size_t after = pam_utf8_next(hard_line, hard_length, position, &c);
                            if (!pam_char_is_whitespace(c)) {
                                found = true;
                                break;
                            }
                            position = after;
                        }
                        start = found ? position : offset;
                    } else {
                        start = offset;
                    }
                    has_break = false;
                    width = raw_text_width(hard_line + start, offset - start, font_size, letter_spacing,
                                           glyph_advances);
                }
                width += glyph_width + (offset > start ? letter_spacing : 0.0f);
                offset = next;
            }
            sink_push(sink, text, hard_line + start, trim_end_length(hard_line + start, hard_length - start));
        }
        if (line_end >= length) {
            break;
        }
        line_start = line_end + 1;
    }
}

bool layout_transformed_text_for_measurement(const uint8_t *text, size_t length, int64_t transform, pam_bytes *out) {
    switch (transform) {
    case 2: return pam_str_to_upper(text, length, out);
    case 3: return pam_str_to_lower(text, length, out);
    case 4: {
        if (!pam_bytes_reserve(out, length)) {
            return false;
        }
        bool capitalize_next = true;
        size_t i = 0;
        while (i < length) {
            uint32_t character;
            size_t next = pam_utf8_next(text, length, i, &character);
            uint32_t mapped[3];
            size_t mapped_count = 1;
            mapped[0] = character;
            if (pam_char_is_whitespace(character)) {
                capitalize_next = true;
            } else if (capitalize_next && pam_char_is_alphabetic(character)) {
                capitalize_next = false;
                mapped_count = pam_char_to_upper(character, mapped);
            } else {
                capitalize_next = false;
            }
            for (size_t k = 0; k < mapped_count; k++) {
                uint8_t encoded[4];
                size_t n = pam_utf8_encode(mapped[k], encoded);
                if (!pam_bytes_reserve(out, n)) {
                    return false;
                }
                memcpy(out->data + out->length, encoded, n);
                out->length += n;
            }
            i = next;
        }
        return true;
    }
    default:
        if (!pam_bytes_reserve(out, length)) {
            return false;
        }
        if (length > 0) {
            memcpy(out->data + out->length, text, length);
        }
        out->length += length;
        return true;
    }
}

/* node_text_scale: the device scale, unless `allowFontScaling: false` or
 * capped by `maxFontSizeMultiplier`. */
float layout_node_text_scale(const pam_node *node, float device_text_scale) {
    bool allow_scaling = !layout_boolean_false(node, PAM_PROP_TEXT_ALLOW_FONT_SCALING);
    float maximum_scale = layout_unwrap_or(layout_number(node, PAM_PROP_TEXT_MAX_FONT_SIZE_MULTIPLIER), 0.0f);
    if (!allow_scaling) {
        return 1.0f;
    }
    if (maximum_scale > 0.0f) {
        return pam_minf(device_text_scale, pam_maxf(maximum_scale, 1.0f));
    }
    return device_text_scale;
}

#if PAM_ENGINE_DESKTOP
/* menu_list_width: a <select>'s widest option in its own font, rounded up;
 * false without options or a host measurer. */
static bool menu_list_width(const layout_measure *m, const pam_node *node, float text_scale, float *out) {
    const pam_value *options = pam_node_get(node, PAM_PROP_MENU_LIST_OPTIONS);
    if (options == NULL || options->tag != PAM_VALUE_STRING) {
        return false;
    }
    int64_t transform = layout_integer_or(node, PAM_PROP_TEXT_TRANSFORM, 1);
    const uint8_t *list = options->u.bytes;
    size_t length = options->length;
    bool any = false;
    float widest = 0.0f;
    size_t start = 0;
    while (start <= length) {
        size_t end = start;
        while (end < length && list[end] != '\n') {
            end++;
        }
        const uint8_t *text = list + start;
        size_t text_length = end - start;
        pam_bytes transformed = {NULL, 0, 0};
        if (transform == 2 || transform == 3 || transform == 4) {
            if (!layout_transformed_text_for_measurement(text, text_length, transform, &transformed)) {
                m->shared->out_of_memory = true;
            }
            text = transformed.data != NULL ? transformed.data : (const uint8_t *)"";
            text_length = transformed.length;
        }
        float width;
        bool measured = pam_text_measure_string(node, text, text_length, text_scale, &width);
        pam_bytes_free(&transformed);
        if (!measured) {
            return false;
        }
        widest = any ? pam_maxf(widest, width) : width;
        any = true;
        start = end + 1;
    }
    *out = ceilf(widest);
    return true;
}

/* longest_word: the widest ' '/'\t'/'\n'-separated word of a plain text,
 * measured on one line; false for rich text or without a host measurer. */
static bool longest_word(const pam_node *node, float text_scale, float *out) {
    if (pam_node_get(node, PAM_PROP_TEXT_SPANS) != NULL || pam_node_get(node, PAM_PROP_TEXT_SPAN_BOXES) != NULL) {
        return false;
    }
    const pam_value *text = pam_node_get(node, PAM_PROP_TEXT);
    if (text == NULL || text->tag != PAM_VALUE_STRING) {
        return false;
    }
    pam_property properties[PAM_MAX_PROPERTIES_PER_NODE + 1];
    uint16_t count = 0, text_index = 0;
    bool placed = false;
    for (uint16_t i = 0; i < node->property_count && count < PAM_MAX_PROPERTIES_PER_NODE; i++) {
        if (!placed && node->properties[i].key >= PAM_PROP_TEXT) {
            text_index = count++;
            placed = true;
            if (node->properties[i].key == PAM_PROP_TEXT) {
                continue;
            }
        }
        properties[count++] = node->properties[i];
    }
    if (!placed) {
        text_index = count++;
    }
    pam_node probe = *node;
    probe.owned_properties = 0;
    probe.property_count = count;
    probe.property_capacity = count;
    probe.properties = properties;
    properties[text_index].key = PAM_PROP_TEXT;
    properties[text_index].value = *text;
    const uint8_t *bytes = text->u.bytes;
    size_t length = text->length;
    float widest = 0.0f;
    size_t start = 0;
    while (start <= length) {
        size_t end = start;
        while (end < length && bytes[end] != ' ' && bytes[end] != '\t' && bytes[end] != '\n') {
            end++;
        }
        if (end > start) {
            properties[text_index].value.u.bytes = bytes + start;
            properties[text_index].value.length = (uint32_t)(end - start);
            PamTextMeasureResult measured;
            if (!pam_text_measure(&probe, INFINITY, text_scale, &measured)) {
                return false;
            }
            widest = pam_maxf(widest, measured.width);
        }
        start = end + 1;
    }
    *out = widest;
    return true;
}
#endif

float layout_text_extent(const layout_measure *m, const pam_node *node, layout_axis axis, float available_width,
                         float device_text_scale, const pam_glyph_advances *glyph_advances) {
#if PAM_ENGINE_DESKTOP
    bool min_content = layout_in_min_content();
    if (axis == AXIS_HORIZONTAL && node->kind == PAM_KIND_TEXT &&
        layout_integer_or(node, PAM_PROP_NUMBER_OF_LINES, 0) == 1 && min_content) {
        available_width = INFINITY;
    }
#endif
    float text_scale = layout_node_text_scale(node, device_text_scale);
#if PAM_ENGINE_DESKTOP
    float special;
    if (axis == AXIS_HORIZONTAL && menu_list_width(m, node, text_scale, &special)) {
        return special;
    }
    if (axis == AXIS_HORIZONTAL && node->kind == PAM_KIND_TEXT && min_content && pam_finitef(available_width) &&
        longest_word(node, text_scale, &special)) {
        /* CSS min-content: the widest unbreakable run. */
        return special;
    }
#endif
    PamTextMeasureResult measured;
    if (pam_text_measure(node, available_width, text_scale, &measured)) {
        if (axis == AXIS_VERTICAL) {
            return measured.height;
        }
#if PAM_ENGINE_DESKTOP
        if (min_content) {
            return measured.width;
        }
#endif
        return pam_minf(measured.width, pam_maxf(available_width, 0.0f));
    }
    float base_font_size = pam_maxf(layout_unwrap_or(layout_number(node, PAM_PROP_FONT_SIZE), 14.0f), 1.0f);
    float font_size = base_font_size * text_scale;
    float line_height =
        layout_unwrap_or(layout_number(node, PAM_PROP_LINE_HEIGHT),
                         pam_maxf(base_font_size * 1.4f, LAYOUT_DEFAULT_TEXT_HEIGHT / 2.0f)) *
        text_scale;
    float letter_spacing = layout_unwrap_or(layout_number(node, PAM_PROP_LETTER_SPACING), 0.0f) * text_scale;
    const uint8_t *source_text = (const uint8_t *)"";
    size_t source_length = 0;
    const pam_value *text_value = pam_node_get(node, PAM_PROP_TEXT);
    if (text_value != NULL && text_value->tag == PAM_VALUE_STRING) {
        source_text = text_value->u.bytes;
        source_length = text_value->length;
    }
    int64_t transform = layout_integer_or(node, PAM_PROP_TEXT_TRANSFORM, 1);
    pam_bytes transformed = {NULL, 0, 0};
    const uint8_t *text = source_text;
    size_t length = source_length;
    if (transform == 2 || transform == 3 || transform == 4) {
        if (layout_transformed_text_for_measurement(source_text, source_length, transform, &transformed)) {
            text = transformed.data != NULL ? transformed.data : (const uint8_t *)"";
            length = transformed.length;
        } else {
            m->shared->out_of_memory = true;
        }
    }
    bool single_line_input = node->kind == PAM_KIND_INPUT && !layout_boolean(node, PAM_PROP_MULTILINE);
    layout_line_sink sink;
    memset(&sink, 0, sizeof(sink));
    sink.measure = axis == AXIS_HORIZONTAL;
    sink.font_size = font_size;
    sink.letter_spacing = letter_spacing;
    sink.glyph_advances = glyph_advances;
    sink.max_width = 0.0f;
    layout_wrapped_text_lines_with_metrics(text, length, font_size, letter_spacing,
                                           single_line_input ? INFINITY : available_width, glyph_advances, &sink);
    pam_bytes_free(&transformed);
    if (axis == AXIS_VERTICAL) {
        size_t maximum_lines;
        int64_t lines;
        if (single_line_input) {
            maximum_lines = 1;
        } else if (layout_integer(node, PAM_PROP_NUMBER_OF_LINES, &lines) && lines > 0) {
            maximum_lines = (size_t)lines;
        } else {
            maximum_lines = sink.count;
        }
        size_t shown = sink.count < maximum_lines ? sink.count : maximum_lines;
        if (shown < 1) {
            shown = 1;
        }
        return line_height * (float)shown;
    }
    return pam_minf(sink.max_width, pam_maxf(available_width, 0.0f));
}
