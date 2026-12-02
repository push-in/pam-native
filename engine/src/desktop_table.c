/* CSS tables (C port of pam-desktop-engine table.rs): the automatic and fixed
 * column width algorithms, row heights from their cells, `vertical-align`
 * of cells and the collapsing border model (CSS 2.1 §17.6.2). */
#include "layout_internal.h"

#if PAM_ENGINE_DESKTOP

#include <string.h>

layout_table_role layout_table_role_of(const pam_node *node) {
    int64_t value;
    if (!layout_integer(node, PAM_PROP_TABLE_DISPLAY, &value)) {
        return TABLE_ROLE_NONE;
    }
    return value >= 1 && value <= 4 ? (layout_table_role)value : TABLE_ROLE_NONE;
}

/* COLLAPSED: border widths that take space in the collapsing model, rebuilt
 * whenever a table is measured. */
static _Thread_local pam_u64_map collapsed;

void layout_table_reset(void) {
    pam_u64_map_clear(&collapsed);
}

bool layout_table_collapsed_edges(const pam_node *node, layout_edges4 *out) {
    int64_t display;
    if (!layout_integer(node, PAM_PROP_TABLE_DISPLAY, &display)) {
        return false;
    }
    const pam_map_value *value = pam_u64_map_get(&collapsed, node->id);
    if (value == NULL) {
        return false;
    }
    out->left = value->f4[0];
    out->top = value->f4[1];
    out->right = value->f4[2];
    out->bottom = value->f4[3];
    return true;
}

bool layout_table_cell_alignment(const pam_node *node, int64_t *out) {
    if (layout_table_role_of(node) != TABLE_ROLE_CELL) {
        return false;
    }
    int64_t align;
    if (!layout_integer(node, PAM_PROP_VERTICAL_ALIGN, &align)) {
        *out = 2;
        return true;
    }
    *out = align == 2 || align == 5 ? 1 : (align == 4 || align == 6 ? 3 : 2);
    return true;
}

/* TEMPORARY stubs until the table port lands. */
layout_status layout_table_used_width(const layout_measure *m, const pam_node *table, float width, size_t depth,
                                      float *out) {
    *out = width;
    return 0;
}
layout_status layout_table_intrinsic(const layout_measure *m, const pam_node *table, layout_axis axis,
                                     float available_width, size_t depth, float *out) {
    *out = 0.0f;
    return 0;
}

#endif
