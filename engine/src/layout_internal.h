/* Private interfaces of the layout modules (C port of layout.rs,
 * auto_safe_area.rs, surface.rs and grid_template.rs). Function names follow
 * the Rust ones; `Option<f32>` is layout_optf, `Result<_, LayoutError>` is a
 * layout_status (0 on success, a pam_layout_error_code otherwise). */
#ifndef PAM_LAYOUT_INTERNAL_H
#define PAM_LAYOUT_INTERNAL_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#include "engine_internal.h"
#include "unicode.h"

typedef int layout_status;

typedef struct layout_optf {
    bool some;
    float value;
} layout_optf;

static inline layout_optf layout_none(void) {
    layout_optf result = {false, 0.0f};
    return result;
}

static inline layout_optf layout_some(float value) {
    layout_optf result = {true, value};
    return result;
}

static inline float layout_unwrap_or(layout_optf value, float fallback) {
    return value.some ? value.value : fallback;
}

static inline layout_optf layout_or(layout_optf value, layout_optf other) {
    return value.some ? value : other;
}

/* ---- property helpers (identical in layout.rs and auto_safe_area.rs) ------ */

/* The `number` of auto_safe_area.rs, surface.rs and (native) layout.rs. */
static inline layout_optf layout_plain_number(const pam_node *node, uint16_t key) {
    float value;
    if (pam_value_as_number(pam_node_get(node, key), &value)) {
        return layout_some(value);
    }
    return layout_none();
}

#if PAM_ENGINE_DESKTOP
/* The desktop layout.rs `number`: `LengthUnits` (`ch`) and LayoutUnit
 * truncation of fixed lengths (desktop_layout.c). auto_safe_area.c uses
 * layout_plain_number. */
layout_optf pam_desktop_layout_number(const pam_node *node, uint16_t key);
#define layout_number pam_desktop_layout_number
#else
#define layout_number layout_plain_number
#endif

static inline bool layout_integer(const pam_node *node, uint16_t key, int64_t *out) {
    const pam_value *value = pam_node_get(node, key);
    if (value != NULL && value->tag == PAM_VALUE_INTEGER) {
        *out = value->u.integer;
        return true;
    }
    return false;
}

static inline int64_t layout_integer_or(const pam_node *node, uint16_t key, int64_t fallback) {
    int64_t value;
    return layout_integer(node, key, &value) ? value : fallback;
}

/* `Some(PropValue::Boolean(true))` */
static inline bool layout_boolean(const pam_node *node, uint16_t key) {
    const pam_value *value = pam_node_get(node, key);
    return value != NULL && value->tag == PAM_VALUE_BOOLEAN && value->boolean;
}

/* `Some(PropValue::Boolean(false))` */
static inline bool layout_boolean_false(const pam_node *node, uint16_t key) {
    const pam_value *value = pam_node_get(node, key);
    return value != NULL && value->tag == PAM_VALUE_BOOLEAN && !value->boolean;
}

static inline bool layout_visible(const pam_node *node) {
    return !layout_boolean_false(node, PAM_PROP_VISIBLE);
}

static inline bool layout_out_of_flow(const pam_node *node) {
    int64_t position;
    return layout_integer(node, PAM_PROP_POSITION_TYPE, &position) && (position == 2 || position == 3);
}

/* `Some(PropValue::String(value))` with a non-empty value. */
static inline bool layout_string(const pam_node *node, uint16_t key, const uint8_t **text, size_t *length) {
    const pam_value *value = pam_node_get(node, key);
    if (value != NULL && value->tag == PAM_VALUE_STRING && value->length > 0) {
        *text = value->u.bytes;
        *length = value->length;
        return true;
    }
    return false;
}

static inline const pam_node *const *layout_children_of(const pam_children *children, uint64_t id, size_t *count) {
    const pam_node *const *items = pam_children_of(children, id, count);
    if (items == NULL) {
        *count = 0;
    }
    return items;
}

/* ---- grid_template.rs ------------------------------------------------------ */

typedef enum layout_grid_template_error {
    PAM_GRID_TEMPLATE_OK = 0,
    PAM_GRID_TEMPLATE_INVALID_SHAPE,
    PAM_GRID_TEMPLATE_INVALID_NUMBER,
    PAM_GRID_TEMPLATE_INVALID_COLUMNS,
    PAM_GRID_TEMPLATE_INVALID_THRESHOLDS
} layout_grid_template_error;

typedef struct pam_grid_breakpoint {
    float minimum_width;
    size_t columns;
    float column_gap;
    float row_gap;
} pam_grid_breakpoint;

typedef struct pam_grid_template {
    pam_grid_breakpoint levels[6];
    size_t count;
} pam_grid_template;

/* Rust `str::parse::<f32>`. */
bool layout_parse_f32(const uint8_t *text, size_t length, float *out);
layout_grid_template_error pam_grid_template_parse(pam_grid_template *out, const uint8_t *wire, size_t length);
layout_grid_template_error pam_grid_template_resolve(const pam_grid_template *tpl, float width, size_t *index,
                                                     pam_grid_breakpoint *plan);

/* ---- surface.rs ------------------------------------------------------------ */

typedef struct pam_surface {
    pam_layout viewport;
    bool has_insets;
    float insets[4];
} pam_surface;

/* `window_insets` NULL is None. */
pam_surface pam_modal_surface(const pam_node *modal, pam_layout window, const float *window_insets, uint32_t policy);
/* Outer Option: false when None; the inner value is always Some. */
bool pam_navigation_route_insets(const pam_node *host, const float *window_insets, uint32_t policy, float out[4]);

/* ---- auto_safe_area.rs ----------------------------------------------------- */

enum { PAM_AUTO_SURFACE_ROOT = 0, PAM_AUTO_SURFACE_MODAL = 1, PAM_AUTO_SURFACE_ROUTE = 2 };
enum { PAM_CONTENT_TEXT = 0, PAM_CONTENT_INTERACTIVE = 1, PAM_CONTENT_SCROLL_END = 2 };

typedef struct pam_auto_surface {
    int kind;
    uint64_t id;    /* Modal: the modal; Route: the host */
    uint64_t route; /* Route */
    size_t start_offset; /* into pam_auto_surfaces.ids */
    size_t start_count;
    bool has_container;
    uint64_t container;
    bool edges[4];
} pam_auto_surface;

typedef struct pam_auto_surfaces {
    pam_auto_surface *items;
    size_t count;
    size_t capacity;
    uint64_t *ids;
    size_t id_count;
    size_t id_capacity;
} pam_auto_surfaces;

typedef struct pam_content_rect {
    uint64_t id;
    int kind;
    pam_layout rect;
} pam_content_rect;

typedef struct pam_content_rects {
    pam_content_rect *items;
    size_t count;
    size_t capacity;
} pam_content_rects;

bool pam_auto_enabled(void);
void pam_auto_padding(uint64_t id, float out[4]);
bool pam_auto_set_padding(uint64_t id, const float value[4]);
void pam_auto_retain(const uint64_t *containers, size_t count);
/* false on allocation failure (`out` is then freed). */
bool pam_auto_surfaces_collect(const pam_tree *tree, const pam_children *children, pam_auto_surfaces *out);
void pam_auto_surfaces_free(pam_auto_surfaces *surfaces);
bool pam_auto_content(const pam_tree *tree, const pam_children *children, const pam_auto_surfaces *surfaces,
                      const pam_auto_surface *surface, const pam_u64_map *layouts, pam_layout viewport,
                      bool include_absolute, pam_content_rects *output);
void pam_auto_clearance(const pam_content_rects *rects, pam_layout viewport, float out[4]);
void pam_auto_settle_padding(const float current[4], const float insets[4], const float clearance[4],
                             const bool edges[4], float out[4]);
bool pam_auto_absolute_holds_content(const pam_children *children, const pam_node *node);
bool pam_auto_exempt_from_absolute_insets(const pam_tree *tree, const pam_node *node);
bool pam_auto_full_bleed(const pam_node *node);

typedef struct pam_violations {
    pam_safe_area_violation *items;
    size_t count;
    size_t capacity;
} pam_violations;

bool pam_auto_violations_of(const pam_tree *tree, const pam_content_rects *rects, pam_layout viewport,
                            const float insets[4], const bool edges[4], pam_violations *output);

/* ---- layout.rs -------------------------------------------------------------- */

#define LAYOUT_MAX_DEPTH ((size_t)512)
#define LAYOUT_DEFAULT_TEXT_HEIGHT 28.0f
#define LAYOUT_DEFAULT_CONTROL_HEIGHT 48.0f
#define LAYOUT_DEFAULT_IMAGE_HEIGHT 160.0f
#define LAYOUT_DEFAULT_LIST_HEIGHT 240.0f

typedef enum layout_axis { AXIS_VERTICAL = 0, AXIS_HORIZONTAL = 1 } layout_axis;

typedef enum layout_cross_alignment {
    ALIGN_START = 0,
    ALIGN_CENTER,
    ALIGN_END,
    ALIGN_STRETCH,
    ALIGN_BASELINE
} layout_cross_alignment;

/* Per-calculation scratch: a stack allocator (every function releases what
 * it allocated before returning), the allocation-failure flag and the id of
 * a missing node. */
typedef struct layout_block layout_block;
typedef struct layout_shared {
    bool out_of_memory;
    uint64_t missing_node;
    layout_block *head;
    layout_block *current;
} layout_shared;

typedef struct layout_mark {
    layout_block *block;
    size_t used;
} layout_mark;

/* The measurement inputs every intrinsic helper receives in Rust
 * (`children`, `text_scale`, `text_metrics`). */
typedef struct layout_measure {
    const pam_children *children;
    float text_scale;
    const pam_text_metrics *text_metrics;
    layout_shared *shared;
} layout_measure;

/* Scratch memory valid until the matching layout_release; NULL (and the
 * failure flag set) when out of memory. */
void *layout_alloc(const layout_measure *m, size_t count, size_t size);
layout_mark layout_mark_get(const layout_measure *m);
void layout_release(const layout_measure *m, layout_mark mark);
void layout_shared_free(layout_shared *shared);

#define LAYOUT_TRY(expression)               \
    do {                                     \
        layout_status try_status_ = (expression); \
        if (try_status_ != 0) {              \
            return try_status_;              \
        }                                    \
    } while (0)

/* Stable sort of nodes by (key, secondary) ascending (`secondary` may be
 * NULL). */
bool layout_stable_sort_nodes(const layout_measure *m, const pam_node **nodes, size_t count, const int64_t *keys,
                              const uint32_t *secondary);

typedef struct layout_flex_item {
    float base;
    float hypothetical;
    float minimum;
    float maximum;
    float grow;
    float shrink;
    float margins;
#if PAM_ENGINE_DESKTOP
    float inner_base; /* content-box base size: CSS weighs shrinking by it */
#endif
} layout_flex_item;

typedef struct layout_pair {
    float first;
    float second;
} layout_pair;

typedef struct layout_edges4 {
    float left;
    float top;
    float right;
    float bottom;
} layout_edges4;

typedef enum layout_grid_value { GRID_SPAN = 0, GRID_OFFSET, GRID_ORDER } layout_grid_value;

typedef struct layout_grid_plan {
    size_t columns;
    float column_gap;
    float row_gap;
    bool has_level;
    size_t level;
} layout_grid_plan;

/* Filters `visible && kind != Modal && !out_of_flow` (or `out_of_flow` when
 * `absolute`) children of `id` into scratch memory. */
const pam_node **layout_flow_children(const layout_measure *m, uint64_t id, bool absolute, size_t *count);

layout_optf layout_dimension(const pam_node *node, uint16_t points, uint16_t percent, float available);
layout_status layout_constrained(float value, layout_optf minimum, layout_optf maximum, float *out);
layout_status layout_finite_non_negative(float value, float *out);
layout_status layout_finite(float value, float *out);
/* The seven padding reads of layout_node/intrinsic_extent: left, top, right,
 * bottom (before the border). */
layout_status layout_paddings(const pam_node *node, layout_edges4 *out);
layout_edges4 layout_border_edges(const pam_node *node);
layout_pair layout_margin_main(const pam_node *node, layout_axis axis);
layout_pair layout_margin_cross(const pam_node *node, layout_axis axis);
layout_edges4 layout_cell_margins(const pam_node *node);
layout_cross_alignment layout_cross_alignment_of(int64_t value);
/* Option<CrossAlignment>: false when None. */
bool layout_auto_cross_alignment(const pam_node *node, layout_axis axis, layout_cross_alignment *out);
void layout_auto_margins(const pam_node *node, layout_axis axis, bool *before, bool *after);
layout_pair layout_justify_offsets(int64_t value, float free_space, size_t count, float gap);
float layout_flex_grow(const pam_node *node);
float layout_flex_shrink(const pam_node *node);
layout_optf layout_aspect_ratio(const pam_node *node);
bool layout_sort_by_order(const layout_measure *m, const pam_node **children, size_t count);
pam_layout layout_relative_offset(const pam_node *node, pam_layout frame, pam_layout containing);
float layout_stretched_cross(const pam_node *child, layout_axis axis, float stretched, float available_cross);
layout_status layout_child_cross(const pam_node *node, layout_axis axis, float available_cross, float resolved_main,
                                 layout_optf *out);
float layout_absolute_static_offset(const pam_node *child, const pam_node *parent, layout_axis parent_axis,
                                    layout_axis target_axis, float available, float child_size);
bool layout_safe_area_edges(const pam_node *node, float window[4], bool enabled[4]);
layout_edges4 layout_safe_area_padding(const pam_node *node, pam_layout frame, pam_layout viewport);
bool layout_is_grid(const pam_node *node);
layout_status layout_resolved_grid_plan(const pam_node *node, float width, float fallback_gap,
                                        layout_grid_plan *out);
int64_t layout_responsive_grid_value(const pam_node *node, float width, layout_grid_value value, int64_t fallback,
                                     bool has_level, size_t level);
/* Sorts grid flow children by (order, index), stable. */
bool layout_sort_grid_children(const layout_measure *m, const pam_node **children, size_t count, float width,
                               const layout_grid_plan *plan);
#if PAM_ENGINE_DESKTOP
#include "desktop_layout.h"
#endif

layout_status layout_natural_scroll_extent(const layout_measure *m, const pam_node *node, layout_axis axis,
                                           float available_main, float available_cross, size_t depth, float *out);
layout_status layout_intrinsic_extent(const layout_measure *m, const pam_node *node, layout_axis requested_axis,
                                      float available_width, float available_height, size_t depth, float *out);
layout_status layout_constrained_intrinsic_extent(const layout_measure *m, const pam_node *node, layout_axis axis,
                                                  float available_width, float available_height, size_t depth,
                                                  float *out);
layout_status layout_intrinsic_cross(const layout_measure *m, const pam_node *node, layout_axis parent_axis,
                                     float available_main, float available_cross, size_t depth, float *out);
layout_status layout_child_main(const layout_measure *m, const pam_node *node, layout_axis axis,
                                float available_main, float available_cross, size_t depth, float *out);
layout_status layout_flex_item_of(const layout_measure *m, const pam_node *parent, const pam_node *child,
                                  layout_axis axis, float available_main, float available_cross,
                                  bool growing_starts_at_zero, size_t depth, layout_flex_item *out);
/* `out` (count floats, parallel to `items`) receives the resolved sizes. */
bool layout_resolve_flexible_lengths(const layout_measure *m, const layout_flex_item *items, size_t count,
                                     float space, float *out);
/* `out` parallel to `children`. */
layout_status layout_resolved_child_main_sizes(const layout_measure *m, const pam_node *parent,
                                               const pam_node *const *children, size_t count, layout_axis axis,
                                               float available_main, float available_cross, float main_gap,
                                               size_t depth, float *out);
float layout_baseline_from_top(const layout_measure *m, const pam_node *node, float height);

/* text (layout_text.c) */
float layout_text_extent(const layout_measure *m, const pam_node *node, layout_axis axis, float available_width,
                         float device_text_scale, const pam_glyph_advances *glyph_advances);
float layout_leaf_intrinsic(const layout_measure *m, const pam_node *node, layout_axis axis,
                            const pam_glyph_advances *glyph_advances);
float layout_switch_extent(layout_axis axis);
const pam_glyph_advances *layout_glyph_advances(const layout_measure *m, uint64_t id);

/* Line sink of wrapped_text_lines_with_metrics: counts lines and, when
 * `measure`, folds their measured widths with f32::max. When `lines` is set
 * (tests) the (offset, length) of each line are stored up to `capacity`. */
typedef struct layout_line_sink {
    size_t count;
    bool measure;
    float font_size;
    float letter_spacing;
    const pam_glyph_advances *glyph_advances;
    float max_width;
    size_t *lines; /* pairs */
    size_t capacity;
} layout_line_sink;

void layout_wrapped_text_lines_with_metrics(const uint8_t *text, size_t length, float font_size, float letter_spacing,
                                            float available_width, const pam_glyph_advances *glyph_advances,
                                            layout_line_sink *sink);
float layout_measured_text_width(const uint8_t *text, size_t length, float font_size, float letter_spacing,
                                 const pam_glyph_advances *glyph_advances);
/* Appends the transformed text to `out` (UTF-8). False on allocation failure. */
float layout_node_text_scale(const pam_node *node, float device_text_scale);
bool layout_transformed_text_for_measurement(const uint8_t *text, size_t length, int64_t transform, pam_bytes *out);

/* Bottom sheet snap points (sorted with total_cmp, deduplicated); returns
 * the count (at most 16) written to `out`. */
size_t layout_sheet_snap_points(const pam_node *node, float out[16]);

#endif
