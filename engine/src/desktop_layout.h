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

/* MIN_CONTENT: set while measuring a min-content contribution. enter returns
 * the previous value for exit. */
bool layout_min_content_enter(void);
void layout_min_content_exit(bool previous);
bool layout_in_min_content(void);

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
/* The authored border widths. */
layout_edges4 layout_border_edges_raw(const pam_node *node);

#endif
