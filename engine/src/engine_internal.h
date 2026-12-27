/* Internal interfaces shared by the engine modules (C port of the
 * pam-native-engine crate). Every module keeps the Rust function names and
 * the same f32 arithmetic in the same order: see "Float rules" below. */
#ifndef PAM_ENGINE_INTERNAL_H
#define PAM_ENGINE_INTERNAL_H

#include <math.h>
#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#ifndef PAM_ENGINE_DESKTOP
#define PAM_ENGINE_DESKTOP 0
#endif

#if PAM_ENGINE_DESKTOP
#include "desktop_abi.h"
#else
#include "pam_native_engine.h"
#endif
#include "pam_native_protocol.h"

/* ---- Float rules ------------------------------------------------------------
 * Rust f32 arithmetic is plain IEEE single precision. In C:
 *  - every literal mixed with a float is written with an `f` suffix
 *    (`1.4f`), never a double (the build uses -Wdouble-promotion);
 *  - no FMA (-ffp-contract=off is set by every build);
 *  - f32::max/min/clamp use the helpers below, never fmaxf/fminf (glibc and
 *    Rust differ on signed zeros);
 *  - `as` casts from float use the saturating helpers below. */

/* f32::max as compiled by rustc on x86_64: a NaN operand is ignored and a tie
 * (equal values, including -0.0 vs 0.0) returns `b`. */
static inline float pam_maxf(float a, float b) {
    if (a != a) {
        return b;
    }
    if (b != b) {
        return a;
    }
    return a > b ? a : b;
}

static inline float pam_minf(float a, float b) {
    if (a != a) {
        return b;
    }
    if (b != b) {
        return a;
    }
    return a < b ? a : b;
}

/* f32::clamp: NaN stays NaN, -0.0 inside the range is kept. */
static inline float pam_clampf(float x, float minimum, float maximum) {
    if (x < minimum) {
        x = minimum;
    }
    if (x > maximum) {
        x = maximum;
    }
    return x;
}

static inline bool pam_finitef(float x) {
    return x - x == 0.0f;
}

/* Rust `f as i64`/`as u64`/... : saturating, NaN -> 0. */
static inline int64_t pam_f32_to_i64(float x) {
    if (x != x) {
        return 0;
    }
    if (x >= 9223372036854775807.0f) {
        return INT64_MAX;
    }
    if (x <= -9223372036854775808.0f) {
        return INT64_MIN;
    }
    return (int64_t)x;
}

static inline uint64_t pam_f32_to_u64(float x) {
    if (!(x > 0.0f)) {
        return 0;
    }
    if (x >= 18446744073709551615.0f) {
        return UINT64_MAX;
    }
    return (uint64_t)x;
}

static inline uint32_t pam_f32_to_u32(float x) {
    if (!(x > 0.0f)) {
        return 0;
    }
    if (x >= 4294967295.0f) {
        return UINT32_MAX;
    }
    return (uint32_t)x;
}

static inline uint16_t pam_f32_to_u16(float x) {
    if (!(x > 0.0f)) {
        return 0;
    }
    if (x >= 65535.0f) {
        return UINT16_MAX;
    }
    return (uint16_t)x;
}

static inline size_t pam_f32_to_usize(float x) {
    return (size_t)pam_f32_to_u64(x);
}

/* Rust `f64 as f32` and `i64 as f32` are the C conversions (round to
 * nearest); `f64 as i64` saturates like the f32 helper. */
static inline int64_t pam_f64_to_i64(double x) {
    if (x != x) {
        return 0;
    }
    if (x >= 9223372036854775807.0) {
        return INT64_MAX;
    }
    if (x <= -9223372036854775808.0) {
        return INT64_MIN;
    }
    return (int64_t)x;
}

/* ---- u64-keyed hash map (BTreeMap<u64, T> replacement) ---------------------
 * Iteration in key order (as the Rust BTreeMap) goes through
 * pam_u64_map_sorted_keys. Values are a 16-byte union. */

typedef union pam_map_value {
    pam_layout layout;
    float f4[4];
    float f;
    uint64_t u;
    void *pointer;
#if PAM_ENGINE_DESKTOP
    float f6[6]; /* the desktop PamTextMeasureResult */
#endif
} pam_map_value;

typedef struct pam_u64_map {
    uint64_t *keys;
    pam_map_value *values;
    uint8_t *used;
    uint32_t capacity; /* power of two, 0 when empty */
    uint32_t count;
} pam_u64_map;

void pam_u64_map_init(pam_u64_map *map);
void pam_u64_map_free(pam_u64_map *map);
void pam_u64_map_clear(pam_u64_map *map); /* keeps the allocation */
pam_map_value *pam_u64_map_get(const pam_u64_map *map, uint64_t key);
/* Inserts (zeroed value) or finds; NULL on allocation failure. */
pam_map_value *pam_u64_map_entry(pam_u64_map *map, uint64_t key, bool *inserted);
bool pam_u64_map_put(pam_u64_map *map, uint64_t key, pam_map_value value);
bool pam_u64_map_remove(pam_u64_map *map, uint64_t key);
bool pam_u64_map_clone(pam_u64_map *dst, const pam_u64_map *src); /* dst uninitialized or freed */
void pam_u64_map_swap(pam_u64_map *a, pam_u64_map *b);
/* malloc'ed array of the keys in ascending order (NULL when empty or OOM:
 * check `*count`). */
uint64_t *pam_u64_map_sorted_keys(const pam_u64_map *map, size_t *count);
bool pam_u64_map_equal_layouts(const pam_u64_map *a, const pam_u64_map *b);

/* ---- child index (Rust `child_index`: BTreeMap<u64, Vec<&Node>>) ----------
 * Children of every parent id sorted by `index` (ties keep id order). The
 * pointers stay valid while the tree is not modified. */
typedef struct pam_children {
    const pam_node **items;  /* grouped by parent */
    uint32_t *first;         /* per tree position: offset of its children */
    uint32_t *count;         /* per tree position: number of children */
    uint32_t root_first;     /* children of parent id 0 */
    uint32_t root_count;
    const pam_tree *tree;
#if PAM_ENGINE_DESKTOP
    /* Desktop layout pass: anonymous block boxes and the regrouped child
     * lists (inline::regroup), consulted first; owned by the layout pass. */
    const struct pam_children_overlay *overlay;
#endif
} pam_children;

bool pam_children_build(pam_children *children, const pam_tree *tree);
void pam_children_free(pam_children *children);
/* Children of `parent` (Rust `children.get(&parent)`); NULL with *count == 0
 * when it has none. */
const pam_node *const *pam_children_of(const pam_children *children, uint64_t parent, size_t *count);

/* ---- typed property access (Rust helpers repeated in many modules) -------- */

static inline const pam_value *pam_prop(const pam_node *node, uint16_t key) {
    return pam_node_get(node, key);
}

/* ---- errors ---------------------------------------------------------------- */

typedef enum pam_layout_error_code {
    PAM_LAYOUT_OK = 0,
    PAM_LAYOUT_INVALID_GRID_TEMPLATE = 1,
    PAM_LAYOUT_INVALID_DIMENSION = 2,
    PAM_LAYOUT_DEPTH_EXCEEDED = 3,
    PAM_LAYOUT_MISSING_NODE = 4,
    PAM_LAYOUT_OUT_OF_MEMORY = 5 /* C only */
} pam_layout_error_code;

typedef struct pam_layout_error {
    pam_layout_error_code code;
    uint64_t node; /* MISSING_NODE */
} pam_layout_error;

/* Rust Debug text: InvalidGridTemplate, InvalidDimension, DepthExceeded,
 * MissingNode(7). */
size_t pam_layout_error_debug(const pam_layout_error *error, char *buffer, size_t capacity);

/* ---- surface policy (surface.rs) ------------------------------------------- */

enum {
    PAM_SURFACE_IN_WINDOW = 0,
    PAM_SURFACE_SYSTEM_WINDOWS = 1,
    PAM_SURFACE_EDGE_TO_EDGE_WINDOWS = 2
};

/* ---- text metrics (font_metrics.rs) ---------------------------------------
 * TextMetrics = BTreeMap<node id, Arc<BTreeMap<char, f32>>>: per Text node,
 * the advances (in em) of its `asset://` font. */
typedef struct pam_glyph_advances pam_glyph_advances;
typedef struct pam_text_metrics pam_text_metrics;
typedef struct pam_font_metrics_cache pam_font_metrics_cache;

/* `advances.get(&character)` */
bool pam_glyph_advance(const pam_glyph_advances *advances, uint32_t code_point, float *advance);
/* `metrics.get(&node_id)`; NULL when the node has no font metrics. */
const pam_glyph_advances *pam_text_metrics_get(const pam_text_metrics *metrics, uint64_t node_id);

pam_font_metrics_cache *pam_font_metrics_new(void);
void pam_font_metrics_free(pam_font_metrics_cache *cache);
/* `set_asset_root`: a change of root drops every cached font. */
bool pam_font_metrics_set_asset_root(pam_font_metrics_cache *cache, const char *path, size_t length);
const pam_text_metrics *pam_font_metrics_measure_tree(pam_font_metrics_cache *cache, const pam_tree *tree);
/* `ids` in the order Rust passes them (ascending for the engine). */
const pam_text_metrics *pam_font_metrics_measure_nodes(pam_font_metrics_cache *cache, const pam_tree *tree,
                                                       const uint64_t *ids, size_t count);

/* ---- host text measurement (text_measure.rs) ------------------------------ */

typedef struct pam_host_text_measurer pam_host_text_measurer;

pam_host_text_measurer *pam_host_text_measurer_new(PamTextMeasureCallback callback, void *context);
void pam_host_text_measurer_free(pam_host_text_measurer *measurer);
void pam_host_text_measurer_clear(pam_host_text_measurer *measurer);

/* Thread-local layout scope (Rust ActiveScope::enter_with(...)
 * .with_surface_policy(policy).with_surface_keyboard_insets(map)). The map
 * (surface id -> f32 inset in `.f`) must outlive the scope. */
typedef struct pam_text_scope {
    const pam_host_text_measurer *previous_measurer;
    bool previous_has_safe_area;
    float previous_safe_area[4];
    float previous_keyboard_inset;
    uint32_t previous_surface_policy;
    const pam_u64_map *previous_surface_keyboard_insets;
} pam_text_scope;

void pam_text_scope_enter(pam_text_scope *saved, const pam_host_text_measurer *measurer, const float *safe_area,
                          float keyboard_inset, uint32_t surface_policy, const pam_u64_map *surface_keyboard_insets);
void pam_text_scope_exit(const pam_text_scope *saved);

/* text_measure::safe_area(): false when None. */
bool pam_text_safe_area(float out[4]);
float pam_text_keyboard_inset(void);
uint32_t pam_text_surface_policy(void);
/* text_measure::surface_keyboard_top(): false when None. */
bool pam_text_surface_keyboard_top(float *out);

/* SurfaceKeyboardScope::enter(surface, window_bottom) / drop. */
typedef struct pam_surface_keyboard_scope {
    bool previous_has_top;
    float previous_top;
} pam_surface_keyboard_scope;
void pam_surface_keyboard_scope_enter(pam_surface_keyboard_scope *saved, uint64_t surface, float window_bottom);
void pam_surface_keyboard_scope_exit(const pam_surface_keyboard_scope *saved);

/* SurfaceInsetsScope::enter(insets) / drop: `insets` NULL is None. */
typedef struct pam_surface_insets_scope {
    bool previous_has_safe_area;
    float previous_safe_area[4];
} pam_surface_insets_scope;
void pam_surface_insets_scope_enter(pam_surface_insets_scope *saved, const float *insets);
void pam_surface_insets_scope_exit(const pam_surface_insets_scope *saved);

/* text_measure::measure(node, available_width, font_scale): false when None. */
bool pam_text_measure(const pam_node *node, float available_width, float font_scale, PamTextMeasureResult *out);
#if PAM_ENGINE_DESKTOP
/* text_measure::text_control_metrics: (avg_char_width, max_char_width, width
 * of "0") in out[0..3]; false when None. */
bool pam_text_control_metrics(const pam_node *node, float font_scale, float out[3]);
/* text_measure::measure_string: width of `text` on one line in the node's
 * style; false when None. */
bool pam_text_measure_string(const pam_node *node, const uint8_t *text, size_t length, float font_scale, float *out);
/* FontMetricsCache::resolve_asset_font (tests): malloc'ed path or NULL. */
char *pam_desktop_resolve_asset_font(const pam_font_metrics_cache *cache, const uint8_t *family, size_t length);
/* Path::is_file (symlinks followed). */
bool pam_desktop_is_regular_file(const char *path);
#if defined(_WIN32)
/* fs::canonicalize: malloc'ed UTF-8, NULL when the path does not resolve. */
char *pam_desktop_canonical_path(const char *path);
#endif
#endif

/* ---- automatic safe area scope (auto_safe_area.rs Scope) ------------------
 * The engine keeps the sticky padding map (id -> f4) between layouts and
 * lends it to the layout thread for one calculation. */
typedef struct pam_auto_safe_area_scope {
    pam_u64_map previous_padding;
    bool previous_enabled;
} pam_auto_safe_area_scope;

/* Scope::enter_with(take(padding), enabled): moves `*padding` in (leaving it
 * empty). */
void pam_auto_safe_area_scope_enter(pam_auto_safe_area_scope *saved, pam_u64_map *padding, bool enabled);
/* Scope::finish(): moves the resulting padding out to `*padding` and restores
 * the previous state. */
void pam_auto_safe_area_scope_finish(pam_auto_safe_area_scope *saved, pam_u64_map *padding);

/* ---- layout (layout.rs) ---------------------------------------------------- */

void pam_layout_set_host_switch_size(float width, float height);
/* The host switch size last set, as one comparable value. */
uint64_t pam_layout_host_switch_key(void);

/* calculate_with_text_metrics: `out` (initialized, empty) receives id ->
 * layout. */
bool pam_layout_calculate(const pam_tree *tree, float viewport_width, float viewport_height, float text_scale,
                          const pam_text_metrics *text_metrics, pam_u64_map *out, pam_layout_error *error);

/* calculate_incremental_with_text_metrics: `dirty` ascending (BTreeSet
 * order). */
bool pam_layout_calculate_incremental(const pam_tree *tree, float viewport_width, float viewport_height,
                                      float text_scale, const pam_text_metrics *text_metrics,
                                      const pam_u64_map *previous, const uint64_t *dirty, size_t dirty_count,
                                      pam_u64_map *out, size_t *visited_nodes, pam_layout_error *error);

/* layout::surface_avoids_keyboard(tree, surface, policy) */
bool pam_layout_surface_avoids_keyboard(const pam_tree *tree, uint64_t surface, uint32_t policy);

/* auto_safe_area::SafeAreaViolation (for the safe-area lint). */
typedef struct pam_safe_area_violation {
    uint64_t node;
    uint8_t kind;  /* ContentKind as u8 (Rust declaration order, from 0) */
    uint8_t edge;  /* 0 left, 1 top, 2 right, 3 bottom */
    float intrusion;
    char test_id[160];   /* UTF-8, empty when None */
    char label[200];     /* first 48 chars, empty when None */
    bool has_test_id;
    bool has_label;
} pam_safe_area_violation;

/* layout::safe_area_violations; returns a malloc'ed array. */
pam_safe_area_violation *pam_layout_safe_area_violations(const pam_tree *tree, const pam_u64_map *layouts,
                                                         float viewport_width, float viewport_height,
                                                         const float insets[4], uint32_t policy, size_t *count);

/* Tooling (engine/tools/pam_native_layout.c): the safe-area lint of
 * crates/pam-native-cli on a fresh engine. Not part of the host ABI. */
enum {
    PAM_SAFE_AREA_LINT_OK = 0,
    PAM_SAFE_AREA_LINT_VIEWPORT = 1, /* set_viewport failed */
    PAM_SAFE_AREA_LINT_INSETS = 2,   /* set_safe_area_insets failed */
    PAM_SAFE_AREA_LINT_FRAME = 3,    /* a commit failed */
    PAM_SAFE_AREA_LINT_FAILED = 4    /* out of memory */
};

typedef struct pam_safe_area_lint_result {
    pam_safe_area_violation *violations; /* malloc'ed */
    uint8_t *node_kinds;                 /* malloc'ed, NodeKind of each violation */
    size_t count;
    int stage;
    char error[512]; /* Rust Debug text of the EngineError */
} pam_safe_area_lint_result;

bool pam_engine_lint_safe_area(const uint8_t *const *frames, const size_t *lengths, size_t frame_count, float width,
                               float height, uint32_t policy, const float insets[4], bool automatic,
                               pam_safe_area_lint_result *result);

#endif
