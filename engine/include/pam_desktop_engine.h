/* PAM Desktop engine C ABI: the desktop profile of the shared C engine
 * (engine/ built with -DPAM_ENGINE_DESKTOP=1).
 *
 * It mirrors the C ABI of the Rust pam-desktop-engine crate (`ffi` feature,
 * the `pam_desktop_engine_*` rename of pam-native's ABI) with the desktop
 * text measurer (span boxes, text-control metrics) and the entry points the
 * desktop render core uses through the Rust API: per-surface window sizes,
 * text measurement invalidation, CSS font-family lists and the layout
 * constants. Ownership, threading and buffer leases are those of
 * native/pam_native_engine.h. */
#ifndef PAM_DESKTOP_ENGINE_H
#define PAM_DESKTOP_ENGINE_H

#include <stddef.h>
#include <stdint.h>

#define PAM_DESKTOP_PROTOCOL_VERSION 1

#ifdef __cplusplus
extern "C" {
#endif

typedef struct PamDesktopEngineHandle PamDesktopEngineHandle;

typedef enum PamDesktopStatus {
    PAM_DESKTOP_STATUS_SUCCESS = 1,
    PAM_DESKTOP_STATUS_INVALID_ARGUMENT = 2,
    PAM_DESKTOP_STATUS_INVALID_FRAME = 3,
    PAM_DESKTOP_STATUS_PANIC = 4,
} PamDesktopStatus;

typedef struct PamDesktopBuffer {
    uint8_t *data;
    size_t length;
    uint64_t lease;
} PamDesktopBuffer;

typedef struct PamDesktopStats {
    uint64_t commits;
    uint64_t nodes;
    uint64_t created;
    uint64_t removed;
    uint64_t updated;
    uint64_t retained_bytes;
    uint64_t full_commits;
    uint64_t patch_commits;
    uint64_t input_bytes;
    uint64_t output_bytes;
    uint64_t decode_p95_micros;
    uint64_t reconcile_p95_micros;
    uint64_t layout_p95_micros;
    uint64_t encode_p95_micros;
    uint64_t coalesced_commands;
    uint64_t buffer_reuses;
    uint64_t reused_buffer_bytes;
    uint64_t measured_frames;
    uint64_t deadline_misses;
} PamDesktopStats;

/* PamDesktopTextMeasureRequest::flags bit 0: also report the text-control
 * metrics of the primary font (avg_char_width, max_char_width). */
#define PAM_DESKTOP_MEASURE_TEXT_CONTROL 1u

/* Layout of the Rust `PamTextMeasureRequest` of pam-desktop-engine. */
typedef struct PamDesktopTextMeasureRequest {
    uint64_t node_id;
    const uint8_t *text;
    size_t text_length;
    const uint8_t *spans;
    size_t spans_length;
    /* `TextSpanBoxes`: inline boxes whose edges take horizontal space. */
    const uint8_t *span_boxes;
    size_t span_boxes_length;
    const uint8_t *font_family;
    size_t font_family_length;
    const uint8_t *font_features;
    size_t font_features_length;
    float font_size;
    float font_scale;
    float letter_spacing;
    float line_height;
    float available_width; /* non-finite or <= 0: unbounded */
    uint16_t font_weight;
    uint8_t italic;
    uint8_t include_font_padding;
    uint8_t text_transform;
    uint8_t break_strategy;
    uint8_t hyphenation;
    uint8_t flags;
    uint32_t max_lines; /* 0: unlimited */
} PamDesktopTextMeasureRequest;

typedef struct PamDesktopTextMeasureResult {
    float width;
    float height;
    float first_baseline;
    uint32_t line_count;
    /* Blink SimpleFontData::AvgCharWidth() / MaxCharWidth() of the primary
     * font (0 when not requested or unknown). */
    float avg_char_width;
    float max_char_width;
} PamDesktopTextMeasureResult;

/* Returns non-zero when `result` was written. */
typedef int32_t (*PamDesktopTextMeasureCallback)(
    void *context,
    const PamDesktopTextMeasureRequest *request,
    PamDesktopTextMeasureResult *result
);

PamDesktopEngineHandle *pam_desktop_engine_new(void);
PamDesktopStatus pam_desktop_engine_set_text_measurer(
    PamDesktopEngineHandle *handle,
    PamDesktopTextMeasureCallback callback,
    void *context
);
PamDesktopStatus pam_desktop_engine_set_asset_root(
    PamDesktopEngineHandle *handle,
    const uint8_t *data,
    size_t length
);
void pam_desktop_engine_free(PamDesktopEngineHandle *handle);
PamDesktopStatus pam_desktop_engine_set_viewport(
    PamDesktopEngineHandle *handle,
    float width,
    float height
);
PamDesktopStatus pam_desktop_engine_set_safe_area_insets(
    PamDesktopEngineHandle *handle,
    float left,
    float top,
    float right,
    float bottom
);
PamDesktopStatus pam_desktop_engine_set_surface_policy(
    PamDesktopEngineHandle *handle,
    uint32_t policy,
    uint8_t *changed
);
PamDesktopStatus pam_desktop_engine_set_keyboard_inset(
    PamDesktopEngineHandle *handle,
    float bottom,
    uint8_t *changed
);
PamDesktopStatus pam_desktop_engine_set_surface_keyboard_inset(
    PamDesktopEngineHandle *handle,
    uint64_t surface,
    float bottom,
    uint8_t *changed
);
PamDesktopStatus pam_desktop_engine_set_refresh_rate(
    PamDesktopEngineHandle *handle,
    double refresh_rate_hz
);
/* Process wide, like the Rust `set_host_switch_size`. */
PamDesktopStatus pam_desktop_engine_set_switch_size(float width, float height);
/* The Rust free function `set_surface_size(surface, Some((width, height)))`:
 * the `Modal` `surface` is shown in a window of its own of that size; a
 * non-positive or non-finite size returns it to the main window (`None`).
 * Thread local, like the Rust state. `changed` (may be NULL) receives whether
 * anything changed. */
PamDesktopStatus pam_desktop_engine_set_surface_size(
    uint64_t surface,
    float width,
    float height,
    uint8_t *changed
);
PamDesktopStatus pam_desktop_engine_set_text_scale(
    PamDesktopEngineHandle *handle,
    float text_scale
);
PamDesktopStatus pam_desktop_engine_relayout(
    PamDesktopEngineHandle *handle,
    float width,
    float height,
    PamDesktopBuffer *output
);
PamDesktopStatus pam_desktop_engine_relayout_with_metrics(
    PamDesktopEngineHandle *handle,
    float width,
    float height,
    float text_scale,
    PamDesktopBuffer *output
);
/* Drops cached host text measurements; the next relayout measures again. */
PamDesktopStatus pam_desktop_engine_invalidate_text_measurements(
    PamDesktopEngineHandle *handle
);
PamDesktopStatus pam_desktop_engine_remount(
    PamDesktopEngineHandle *handle,
    PamDesktopBuffer *output
);
PamDesktopStatus pam_desktop_engine_commit(
    PamDesktopEngineHandle *handle,
    const uint8_t *input,
    size_t input_length,
    PamDesktopBuffer *output
);
PamDesktopStatus pam_desktop_engine_set_native_child_visibility(
    PamDesktopEngineHandle *handle,
    uint64_t owner,
    uint64_t child,
    uint8_t visible,
    PamDesktopBuffer *output
);
PamDesktopStatus pam_desktop_engine_last_error(
    const PamDesktopEngineHandle *handle,
    PamDesktopBuffer *output
);
PamDesktopStatus pam_desktop_engine_stats(
    const PamDesktopEngineHandle *handle,
    PamDesktopStats *output
);
void pam_desktop_buffer_free(PamDesktopBuffer buffer);

/* ---- CSS font-family lists (Rust font_family::{families, Family}) -------- */

typedef enum PamDesktopFontFamilyKind {
    PAM_DESKTOP_FONT_FAMILY_ASSET = 0,      /* a packaged font: asset://... */
    PAM_DESKTOP_FONT_FAMILY_SYSTEM_UI = 1,  /* system-ui, system, sans-serif
                                               (and BlinkMacSystemFont on macOS) */
    PAM_DESKTOP_FONT_FAMILY_MONOSPACE = 2,
    PAM_DESKTOP_FONT_FAMILY_SERIF = 3,
    PAM_DESKTOP_FONT_FAMILY_ROUNDED = 4,    /* never produced from CSS */
    PAM_DESKTOP_FONT_FAMILY_NAMED = 5       /* an installed family by name */
} PamDesktopFontFamilyKind;

typedef struct PamDesktopFontFamily {
    PamDesktopFontFamilyKind kind;
    /* ASSET and NAMED: the trimmed entry, pointing into the list. */
    const uint8_t *name;
    size_t name_length;
} PamDesktopFontFamily;

/* The next entry of the CSS font-family list `list` (UTF-8) from `*cursor`
 * (start at 0), empty entries skipped. Returns 1 and advances `*cursor` when
 * an entry was written, 0 at the end. */
int32_t pam_desktop_font_family_next(
    const uint8_t *list,
    size_t length,
    size_t *cursor,
    PamDesktopFontFamily *family
);
/* Family::is_generic */
int32_t pam_desktop_font_family_is_generic(PamDesktopFontFamilyKind kind);
/* font_family::first_asset: 1 with the entry when the list names one. */
int32_t pam_desktop_font_family_first_asset(
    const uint8_t *list,
    size_t length,
    const uint8_t **asset,
    size_t *asset_length
);

/* ---- layout constants the render core shares with the engine ------------- */

/* Width of a thin classic scrollbar (CSS `scrollbar-width: thin`). */
#if defined(__APPLE__)
#define PAM_DESKTOP_SCROLLBAR_GUTTER_THIN 11.0f
#else
#define PAM_DESKTOP_SCROLLBAR_GUTTER_THIN 10.0f
#endif
/* Thickness of the host-drawn tab bar for each TabPosition. */
#define PAM_DESKTOP_TAB_BAR_BOTTOM_HEIGHT 64.0f
#define PAM_DESKTOP_TAB_BAR_TOP_HEIGHT 56.0f
#define PAM_DESKTOP_TAB_BAR_RAIL_WIDTH 104.0f

#ifdef __cplusplus
}
#endif

#endif
