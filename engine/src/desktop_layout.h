/* Desktop profile layout interfaces (pam-desktop-engine layout.rs,
 * table.rs, inline.rs, grid_tracks.rs). Included by layout_internal.h under
 * PAM_ENGINE_DESKTOP only. */
#ifndef PAM_DESKTOP_LAYOUT_H
#define PAM_DESKTOP_LAYOUT_H

/* Chromium's classic scrollbar (scrollbar-gutter: stable). */
#define LAYOUT_SCROLLBAR_GUTTER_AUTO 15.0f

/* layout_half: half of a free space as Blink centres a box (LayoutUnit). */
float layout_half(float free_space);

float layout_classic_bar_thickness(const pam_node *node);
bool layout_classic_auto_gutter(const pam_node *node);
/* (start, end) */
layout_pair layout_scrollbar_gutter_when(const pam_node *node, bool overflowing);
layout_pair layout_scrollbar_gutter(const pam_node *node);

/* WINDOW_HEIGHT */
void layout_set_window_height(float height);
float layout_window_height(void);
bool layout_content_sized_list(const pam_node *node, layout_axis axis);

pam_layout layout_tab_scene_area(const pam_node *node, pam_layout inner);

int64_t layout_justify_content(const pam_node *node, layout_axis axis);
int64_t layout_align_items(const pam_node *node, layout_axis axis);
float layout_padding_border_main(const pam_node *node, layout_axis axis);

bool layout_text_field_width(const pam_node *node, float device_text_scale, float *out);

/* MIN_CONTENT: set while measuring a min-content contribution. enter returns
 * the previous value for exit. */
bool layout_min_content_enter(void);
void layout_min_content_exit(bool previous);
bool layout_in_min_content(void);

/* ---- grid_tracks.rs ---------------------------------------------------------- */

typedef struct layout_grid_tracks {
    float minimum[64];
    float weight[64];
    size_t count;
} layout_grid_tracks;

bool layout_grid_tracks_parse(const uint8_t *wire, size_t length, layout_grid_tracks *out);
/* `widths` receives tracks->count values. */
void layout_grid_tracks_widths(const layout_grid_tracks *tracks, float available, float *widths);

layout_status layout_resolved_grid_widths(const pam_node *node, size_t columns, float available, bool responsive,
                                          float *widths);
float layout_track_sum(const float *widths, size_t first, size_t count);

/* ---- layout passes ---------------------------------------------------------------- */

struct layout_context;
/* layout_node(context, id, frame, false, depth, output) */
layout_status layout_place(struct layout_context *context, uint64_t id, pam_layout frame, size_t depth,
                           pam_u64_map *output);
const layout_measure *layout_context_measure(struct layout_context *context);
layout_status layout_output_insert(struct layout_context *context, pam_u64_map *output, uint64_t id,
                                   pam_layout frame);

/* ---- inline.rs ---------------------------------------------------------------- */

/* inline::establishes: `node` lays out `children` (its flow children) in an
 * inline formatting context. */
bool layout_inline_establishes(const layout_measure *m, const pam_node *node, const pam_node *const *children,
                               size_t count);
layout_status layout_inline_intrinsic(const layout_measure *m, const pam_node *node, layout_axis axis,
                                      float available_width, size_t depth, float *out);
/* inline::layout: the in-flow children of `node` on line boxes in `inner`. */
layout_status layout_inline_layout(struct layout_context *context, const pam_node *node, pam_layout inner,
                                   size_t depth, pam_u64_map *output);

/* Anonymous block boxes exist only during a layout pass, from this id up. */
#define LAYOUT_ANONYMOUS_BASE ((uint64_t)1 << 62)
struct pam_children_overlay *layout_anonymous_build(const pam_tree *tree, const pam_children *children,
                                                    bool *failed);
void layout_anonymous_free(struct pam_children_overlay *overlay);
const pam_node *layout_anonymous_node(const pam_children *children, uint64_t id);

/* ---- table.rs ---------------------------------------------------------------- */

typedef enum layout_table_role {
    TABLE_ROLE_NONE = 0,
    TABLE_ROLE_TABLE = 1,
    TABLE_ROLE_GROUP = 2,
    TABLE_ROLE_ROW = 3,
    TABLE_ROLE_CELL = 4
} layout_table_role;

layout_table_role layout_table_role_of(const pam_node *node);
void layout_table_reset(void);
/* collapsed_edges: false when None. */
bool layout_table_collapsed_edges(const pam_node *node, layout_edges4 *out);
/* cell_alignment: false when None. */
bool layout_table_cell_alignment(const pam_node *node, int64_t *out);
/* table::used_width: the width a table takes in `width`. */
layout_status layout_table_used_width(const layout_measure *m, const pam_node *table, float width, size_t depth,
                                      float *out);
layout_status layout_table_intrinsic(const layout_measure *m, const pam_node *table, layout_axis axis,
                                     float available_width, size_t depth, float *out);
struct layout_context;
/* table::layout: the rows and cells of `table` inside its `frame`. */
layout_status layout_table_layout(struct layout_context *context, const pam_node *table, pam_layout frame,
                                  size_t depth, pam_u64_map *output);
/* The authored border widths. */
layout_edges4 layout_border_edges_raw(const pam_node *node);

#endif
