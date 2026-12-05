/* Host text measurement (C port of text_measure.rs): the host measurer with
 * its bounded cache, and the thread-local layout inputs (safe area, keyboard
 * inset, surface policy and per-surface IME insets). */
#include <stdlib.h>
#include <string.h>

#include "engine_internal.h"
#include "pam_native_keys.h"

#define CACHE_LIMIT 16384u

struct pam_host_text_measurer {
    PamTextMeasureCallback callback;
    void *context;
    pam_u64_map cache; /* request hash -> PamTextMeasureResult */
};

pam_host_text_measurer *pam_host_text_measurer_new(PamTextMeasureCallback callback, void *context) {
    pam_host_text_measurer *measurer = calloc(1, sizeof(*measurer));
    if (measurer == NULL) {
        return NULL;
    }
    measurer->callback = callback;
    measurer->context = context;
    pam_u64_map_init(&measurer->cache);
    return measurer;
}

void pam_host_text_measurer_free(pam_host_text_measurer *measurer) {
    if (measurer == NULL) {
        return;
    }
    pam_u64_map_free(&measurer->cache);
    free(measurer);
}

void pam_host_text_measurer_clear(pam_host_text_measurer *measurer) {
    if (measurer != NULL) {
        pam_u64_map_clear(&measurer->cache);
    }
}

/* ---- thread-local layout inputs ------------------------------------------- */

static _Thread_local const pam_host_text_measurer *active_measurer;
static _Thread_local bool active_has_safe_area;
static _Thread_local float active_safe_area[4];
static _Thread_local float active_keyboard_inset;
static _Thread_local uint32_t active_surface_policy;
static _Thread_local const pam_u64_map *active_surface_keyboard_insets;
static _Thread_local bool active_has_keyboard_top;
static _Thread_local float active_keyboard_top;

void pam_text_scope_enter(pam_text_scope *saved, const pam_host_text_measurer *measurer, const float *safe_area,
                          float keyboard_inset, uint32_t surface_policy, const pam_u64_map *surface_keyboard_insets) {
    saved->previous_measurer = active_measurer;
    saved->previous_has_safe_area = active_has_safe_area;
    memcpy(saved->previous_safe_area, active_safe_area, sizeof(active_safe_area));
    saved->previous_keyboard_inset = active_keyboard_inset;
    saved->previous_surface_policy = active_surface_policy;
    saved->previous_surface_keyboard_insets = active_surface_keyboard_insets;

    active_measurer = measurer;
    active_has_safe_area = safe_area != NULL;
    if (safe_area != NULL) {
        memcpy(active_safe_area, safe_area, sizeof(active_safe_area));
    }
    active_keyboard_inset = keyboard_inset;
    active_surface_policy = surface_policy;
    active_surface_keyboard_insets = surface_keyboard_insets;
}

void pam_text_scope_exit(const pam_text_scope *saved) {
    active_measurer = saved->previous_measurer;
    active_has_safe_area = saved->previous_has_safe_area;
    memcpy(active_safe_area, saved->previous_safe_area, sizeof(active_safe_area));
    active_keyboard_inset = saved->previous_keyboard_inset;
    active_surface_policy = saved->previous_surface_policy;
    active_surface_keyboard_insets = saved->previous_surface_keyboard_insets;
}

bool pam_text_safe_area(float out[4]) {
    if (!active_has_safe_area) {
        return false;
    }
    memcpy(out, active_safe_area, sizeof(active_safe_area));
    return true;
}

float pam_text_keyboard_inset(void) {
    return active_keyboard_inset;
}

uint32_t pam_text_surface_policy(void) {
    return active_surface_policy;
}

bool pam_text_surface_keyboard_top(float *out) {
    if (active_has_keyboard_top) {
        *out = active_keyboard_top;
    }
    return active_has_keyboard_top;
}

void pam_surface_keyboard_scope_enter(pam_surface_keyboard_scope *saved, uint64_t surface, float window_bottom) {
    saved->previous_has_top = active_has_keyboard_top;
    saved->previous_top = active_keyboard_top;
    const pam_map_value *inset =
        active_surface_keyboard_insets != NULL ? pam_u64_map_get(active_surface_keyboard_insets, surface) : NULL;
    if (inset != NULL && inset->f > 0.0f) {
        active_has_keyboard_top = true;
        active_keyboard_top = window_bottom - inset->f;
    } else {
        active_has_keyboard_top = false;
        active_keyboard_top = 0.0f;
    }
}

void pam_surface_keyboard_scope_exit(const pam_surface_keyboard_scope *saved) {
    active_has_keyboard_top = saved->previous_has_top;
    active_keyboard_top = saved->previous_top;
}

void pam_surface_insets_scope_enter(pam_surface_insets_scope *saved, const float *insets) {
    saved->previous_has_safe_area = active_has_safe_area;
    memcpy(saved->previous_safe_area, active_safe_area, sizeof(active_safe_area));
    active_has_safe_area = insets != NULL;
    if (insets != NULL) {
        memcpy(active_safe_area, insets, sizeof(active_safe_area));
    }
}

void pam_surface_insets_scope_exit(const pam_surface_insets_scope *saved) {
    active_has_safe_area = saved->previous_has_safe_area;
    memcpy(active_safe_area, saved->previous_safe_area, sizeof(active_safe_area));
}

/* ---- measurement ------------------------------------------------------------ */

static const uint8_t empty_string[1] = {0};

static const uint8_t *string_of(const pam_node *node, uint16_t key, size_t *length) {
    const pam_value *value = pam_node_get(node, key);
    if (value != NULL && value->tag == PAM_VALUE_STRING && value->length > 0) {
        *length = value->length;
        return value->u.bytes;
    }
    *length = 0;
    return empty_string;
}

static bool number_of(const pam_node *node, uint16_t key, float *out) {
    return pam_value_as_number(pam_node_get(node, key), out);
}

/* text_measure::integer: integers, and finite floats cast with `as i64`. */
static bool integer_of(const pam_node *node, uint16_t key, int64_t *out) {
    const pam_value *value = pam_node_get(node, key);
    if (value == NULL) {
        return false;
    }
    if (value->tag == PAM_VALUE_INTEGER) {
        *out = value->u.integer;
        return true;
    }
    if (value->tag == PAM_VALUE_FLOAT && value->u.number - value->u.number == 0.0) {
        *out = pam_f64_to_i64(value->u.number);
        return true;
    }
    return false;
}

static int64_t clamp_i64(int64_t value, int64_t minimum, int64_t maximum) {
    return value < minimum ? minimum : value > maximum ? maximum : value;
}

/* 64-bit FNV-1a over every request field (the Rust key is a DefaultHasher
 * digest of the same fields; both are only cache keys). */
static uint64_t hash_bytes(uint64_t hash, const void *data, size_t length) {
    const uint8_t *bytes = data;
    for (size_t i = 0; i < length; i++) {
        hash = (hash ^ bytes[i]) * 1099511628211ULL;
    }
    return hash;
}

static uint64_t hash_str(uint64_t hash, const uint8_t *text, size_t length) {
    uint64_t prefix = length;
    hash = hash_bytes(hash, &prefix, sizeof(prefix));
    return hash_bytes(hash, text, length);
}

static uint64_t cache_key(const PamTextMeasureRequest *request) {
    uint64_t hash = 1469598103934665603ULL;
    hash = hash_str(hash, request->text, request->text_length);
    hash = hash_str(hash, request->spans, request->spans_length);
#if PAM_ENGINE_DESKTOP
    hash = hash_str(hash, request->span_boxes, request->span_boxes_length);
#endif
    hash = hash_str(hash, request->font_family, request->font_family_length);
    hash = hash_str(hash, request->font_features, request->font_features_length);
    const float values[5] = {request->font_size, request->font_scale, request->letter_spacing, request->line_height,
                             request->available_width};
    hash = hash_bytes(hash, values, sizeof(values));
    const uint8_t small[6] = {
        (uint8_t)(request->font_weight & 0xff), (uint8_t)(request->font_weight >> 8), request->italic,
        request->include_font_padding,           request->text_transform,             request->break_strategy};
    hash = hash_bytes(hash, small, sizeof(small));
    hash = hash_bytes(hash, &request->hyphenation, 1);
#if PAM_ENGINE_DESKTOP
    hash = hash_bytes(hash, &request->flags, 1);
#endif
    hash = hash_bytes(hash, &request->max_lines, sizeof(request->max_lines));
    return hash;
}

#if PAM_ENGINE_DESKTOP
/* measure_with(node, text_override, available_width, font_scale, flags):
 * `text_override` NULL is None (the node's text, spans and span boxes). */
static bool measure_with(const pam_node *node, const uint8_t *text_override, size_t override_length,
                         float available_width, float font_scale, uint8_t flags, PamTextMeasureResult *out) {
    const pam_host_text_measurer *measurer = active_measurer;
    if (measurer == NULL) {
        return false;
    }
    PamTextMeasureRequest request;
    memset(&request, 0, sizeof(request));
    request.node_id = node->id;
    if (text_override != NULL) {
        request.text = text_override;
        request.text_length = override_length;
        request.spans = empty_string;
        request.span_boxes = empty_string;
    } else {
        request.text = string_of(node, PAM_PROP_TEXT, &request.text_length);
        request.spans = string_of(node, PAM_PROP_TEXT_SPANS, &request.spans_length);
        request.span_boxes = string_of(node, PAM_PROP_TEXT_SPAN_BOXES, &request.span_boxes_length);
    }
#else
bool pam_text_measure(const pam_node *node, float available_width, float font_scale, PamTextMeasureResult *out) {
    const pam_host_text_measurer *measurer = active_measurer;
    if (measurer == NULL) {
        return false;
    }
    PamTextMeasureRequest request;
    memset(&request, 0, sizeof(request));
    request.node_id = node->id;
    request.text = string_of(node, PAM_PROP_TEXT, &request.text_length);
    request.spans = string_of(node, PAM_PROP_TEXT_SPANS, &request.spans_length);
#endif
    request.font_family = string_of(node, PAM_PROP_FONT_FAMILY, &request.font_family_length);
    request.font_features = string_of(node, PAM_PROP_FONT_FEATURE_SETTINGS, &request.font_features_length);
    if (!(pam_finitef(available_width) && available_width > 0.0f)) {
        available_width = INFINITY;
    }
    float number;
    request.font_size = pam_maxf(number_of(node, PAM_PROP_FONT_SIZE, &number) ? number : 14.0f, 1.0f);
    request.font_scale = font_scale;
    request.letter_spacing = number_of(node, PAM_PROP_LETTER_SPACING, &number) ? number : 0.0f;
    request.line_height = pam_maxf(number_of(node, PAM_PROP_LINE_HEIGHT, &number) ? number : 0.0f, 0.0f);
    request.available_width = available_width;
    int64_t integer;
    request.font_weight =
        (uint16_t)clamp_i64(integer_of(node, PAM_PROP_FONT_WEIGHT, &integer) ? integer : 400, 1, 1000);
    request.italic = (uint8_t)(integer_of(node, PAM_PROP_FONT_STYLE, &integer) && integer == 2);
    const pam_value *padding = pam_node_get(node, PAM_PROP_INCLUDE_FONT_PADDING);
    request.include_font_padding = (uint8_t)!(padding != NULL && padding->tag == PAM_VALUE_BOOLEAN && !padding->boolean);
    request.text_transform =
        (uint8_t)clamp_i64(integer_of(node, PAM_PROP_TEXT_TRANSFORM, &integer) ? integer : 1, 0, 255);
    request.break_strategy =
        (uint8_t)clamp_i64(integer_of(node, PAM_PROP_TEXT_BREAK_STRATEGY, &integer) ? integer : 0, 0, 255);
    request.hyphenation =
        (uint8_t)clamp_i64(integer_of(node, PAM_PROP_TEXT_HYPHENATION_FREQUENCY, &integer) ? integer : 0, 0, 255);
#if PAM_ENGINE_DESKTOP
    request.flags = flags;
#else
    request.reserved = 0;
#endif
    const pam_value *multiline = pam_node_get(node, PAM_PROP_MULTILINE);
    if (node->kind == PAM_KIND_INPUT &&
        !(multiline != NULL && multiline->tag == PAM_VALUE_BOOLEAN && multiline->boolean)) {
        request.max_lines = 1;
    } else if (integer_of(node, PAM_PROP_NUMBER_OF_LINES, &integer) && integer > 0) {
        request.max_lines = (uint32_t)(integer < (int64_t)UINT32_MAX ? integer : (int64_t)UINT32_MAX);
    } else {
        request.max_lines = 0;
    }

    uint64_t key = cache_key(&request);
    pam_host_text_measurer *mutable_measurer = (pam_host_text_measurer *)measurer;
    const pam_map_value *hit = pam_u64_map_get(&mutable_measurer->cache, key);
    if (hit != NULL) {
        memcpy(out, hit, sizeof(*out));
        return true;
    }
    PamTextMeasureResult result;
    memset(&result, 0, sizeof(result));
    int32_t written = measurer->callback(measurer->context, &request, &result);
    if (written == 0 || !pam_finitef(result.width) || !pam_finitef(result.height) || result.width < 0.0f ||
        result.height < 0.0f) {
        return false;
    }
    if (!pam_finitef(result.first_baseline)) {
        result.first_baseline = result.height;
    }
    if (mutable_measurer->cache.count >= CACHE_LIMIT) {
        pam_u64_map_clear(&mutable_measurer->cache);
    }
    pam_map_value value;
    memset(&value, 0, sizeof(value));
    memcpy(&value, &result, sizeof(result));
    (void)pam_u64_map_put(&mutable_measurer->cache, key, value); /* a failed insert only skips caching */
    *out = result;
    return true;
}

#if PAM_ENGINE_DESKTOP
bool pam_text_measure(const pam_node *node, float available_width, float font_scale, PamTextMeasureResult *out) {
    return measure_with(node, NULL, 0, available_width, font_scale, 0, out);
}

bool pam_text_control_metrics(const pam_node *node, float font_scale, float out[3]) {
    static const uint8_t zero[1] = {'0'};
    PamTextMeasureResult result;
    if (!measure_with(node, zero, 1, INFINITY, font_scale, PAM_DESKTOP_MEASURE_TEXT_CONTROL, &result)) {
        return false;
    }
    if (!(pam_finitef(result.avg_char_width) && pam_finitef(result.max_char_width) && result.avg_char_width > 0.0f)) {
        return false;
    }
    out[0] = result.avg_char_width;
    out[1] = pam_maxf(result.max_char_width, 0.0f);
    out[2] = result.width;
    return true;
}

bool pam_text_measure_string(const pam_node *node, const uint8_t *text, size_t length, float font_scale, float *out) {
    PamTextMeasureResult result;
    if (!measure_with(node, length > 0 ? text : empty_string, length, INFINITY, font_scale, 0, &result)) {
        return false;
    }
    *out = result.width;
    return true;
}
#endif
