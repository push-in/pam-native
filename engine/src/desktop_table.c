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

/* ---- structure ---------------------------------------------------------------- */

typedef struct table_row {
    const pam_node *node;
    const pam_node **cells;
    size_t cell_count;
} table_row;

typedef struct table_entry {
    const pam_node *group; /* NULL: a row */
    size_t first;          /* row index (a row) or first row of the group */
    size_t count;
} table_entry;

typedef struct table_structure {
    table_row *rows;
    size_t row_count;
    table_entry *entries;
    size_t entry_count;
} table_structure;

static bool kid(const pam_node *child) {
    return layout_visible(child) && child->kind != PAM_KIND_MODAL;
}

static size_t kids_of(const layout_measure *m, const pam_node *node, const pam_node **out) {
    size_t count, n = 0;
    const pam_node *const *items = layout_children_of(m->children, node->id, &count);
    for (size_t i = 0; i < count; i++) {
        if (kid(items[i])) {
            if (out != NULL) {
                out[n] = items[i];
            }
            n++;
        }
    }
    return n;
}

/* structure: rows (children of the table, or of its row groups) and their
 * cells, in scratch memory. */
static layout_status structure_of(const layout_measure *m, const pam_node *table, table_structure *out) {
    memset(out, 0, sizeof(*out));
    size_t child_count = kids_of(m, table, NULL);
    const pam_node **children = layout_alloc(m, child_count ? child_count : 1, sizeof(*children));
    if (children == NULL) {
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
    kids_of(m, table, children);
    size_t rows = 0;
    for (size_t i = 0; i < child_count; i++) {
        rows += layout_table_role_of(children[i]) == TABLE_ROLE_ROW ? 1 : kids_of(m, children[i], NULL);
    }
    out->rows = layout_alloc(m, rows ? rows : 1, sizeof(table_row));
    out->entries = layout_alloc(m, child_count ? child_count : 1, sizeof(table_entry));
    if (out->rows == NULL || out->entries == NULL) {
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
    for (size_t i = 0; i < child_count; i++) {
        const pam_node *child = children[i];
        table_entry *entry = &out->entries[out->entry_count++];
        if (layout_table_role_of(child) == TABLE_ROLE_ROW) {
            entry->group = NULL;
            entry->first = out->row_count;
            entry->count = 1;
            table_row *row = &out->rows[out->row_count++];
            row->node = child;
            row->cell_count = kids_of(m, child, NULL);
            row->cells = layout_alloc(m, row->cell_count ? row->cell_count : 1, sizeof(pam_node *));
            if (row->cells == NULL) {
                return PAM_LAYOUT_OUT_OF_MEMORY;
            }
            kids_of(m, child, row->cells);
            continue;
        }
        /* A row group: a `table-*-group`, or any container of rows. */
        entry->group = child;
        entry->first = out->row_count;
        size_t group_count = kids_of(m, child, NULL);
        const pam_node **group_rows = layout_alloc(m, group_count ? group_count : 1, sizeof(*group_rows));
        if (group_rows == NULL) {
            return PAM_LAYOUT_OUT_OF_MEMORY;
        }
        kids_of(m, child, group_rows);
        for (size_t g = 0; g < group_count; g++) {
            table_row *row = &out->rows[out->row_count++];
            row->node = group_rows[g];
            row->cell_count = kids_of(m, group_rows[g], NULL);
            row->cells = layout_alloc(m, row->cell_count ? row->cell_count : 1, sizeof(pam_node *));
            if (row->cells == NULL) {
                return PAM_LAYOUT_OUT_OF_MEMORY;
            }
            kids_of(m, group_rows[g], row->cells);
        }
        entry->count = group_count;
    }
    return 0;
}

/* ---- collapsing borders ------------------------------------------------------------- */

static float side_of(const pam_node *node, int side) {
    layout_edges4 edges = layout_border_edges_raw(node);
    switch (side) {
    case 0: return edges.left;
    case 1: return edges.top;
    case 2: return edges.right;
    default: return edges.bottom;
    }
}

static const pam_node *cell_at(const table_structure *s, size_t r, size_t c) {
    if (r >= s->row_count || c >= s->rows[r].cell_count) {
        return NULL;
    }
    return s->rows[r].cells[c];
}

static bool put_collapsed(uint64_t id, float left, float top, float right, float bottom) {
    pam_map_value value;
    memset(&value, 0, sizeof(value));
    value.f4[0] = left;
    value.f4[1] = top;
    value.f4[2] = right;
    value.f4[3] = bottom;
    return pam_u64_map_put(&collapsed, id, value);
}

/* record_collapsed: the collapsed widths of every node of the table; `outer`
 * receives the table's own (outer halves). */
static layout_status record_collapsed(const layout_measure *m, const pam_node *table, const table_structure *s,
                                      size_t columns, layout_edges4 *outer) {
    enum { LEFT = 0, TOP = 1, RIGHT = 2, BOTTOM = 3 };
    size_t count = s->row_count;
    /* horizontal[r][c]: (count + 1) x columns; vertical[r][c]: count x (columns + 1) */
    float *horizontal = layout_alloc(m, (count + 1) * columns + 1, sizeof(float));
    float *vertical = layout_alloc(m, count * (columns + 1) + 1, sizeof(float));
    if (horizontal == NULL || vertical == NULL) {
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
    for (size_t r = 0; r <= count; r++) {
        for (size_t c = 0; c < columns; c++) {
            float widest = 0.0f;
            if (r > 0) {
                widest = pam_maxf(widest, side_of(s->rows[r - 1].node, BOTTOM));
                const pam_node *above = cell_at(s, r - 1, c);
                if (above != NULL) {
                    widest = pam_maxf(widest, side_of(above, BOTTOM));
                }
            } else {
                widest = pam_maxf(widest, side_of(table, TOP));
            }
            if (r < count) {
                widest = pam_maxf(widest, side_of(s->rows[r].node, TOP));
                const pam_node *below = cell_at(s, r, c);
                if (below != NULL) {
                    widest = pam_maxf(widest, side_of(below, TOP));
                }
            } else {
                widest = pam_maxf(widest, side_of(table, BOTTOM));
            }
            horizontal[r * columns + c] = widest;
        }
    }
    for (size_t r = 0; r < count; r++) {
        for (size_t c = 0; c <= columns; c++) {
            float widest = 0.0f;
            if (c > 0) {
                const pam_node *before = cell_at(s, r, c - 1);
                if (before != NULL) {
                    widest = pam_maxf(widest, side_of(before, RIGHT));
                }
            } else {
                widest = pam_maxf(pam_maxf(widest, side_of(s->rows[r].node, LEFT)), side_of(table, LEFT));
            }
            if (c < columns) {
                const pam_node *after = cell_at(s, r, c);
                if (after != NULL) {
                    widest = pam_maxf(widest, side_of(after, LEFT));
                }
            } else {
                widest = pam_maxf(pam_maxf(widest, side_of(s->rows[r].node, RIGHT)), side_of(table, RIGHT));
            }
            vertical[r * (columns + 1) + c] = widest;
        }
    }
#define H(r, c) horizontal[(r) * columns + (c)]
#define V(r, c) vertical[(r) * (columns + 1) + (c)]
    for (size_t r = 0; r < count; r++) {
        if (!put_collapsed(s->rows[r].node->id, 0.0f, 0.0f, 0.0f, 0.0f)) {
            return PAM_LAYOUT_OUT_OF_MEMORY;
        }
        for (size_t c = 0; c < s->rows[r].cell_count; c++) {
            if (!put_collapsed(s->rows[r].cells[c]->id, V(r, c) / 2.0f, H(r, c) / 2.0f, V(r, c + 1) / 2.0f,
                               H(r + 1, c) / 2.0f)) {
                return PAM_LAYOUT_OUT_OF_MEMORY;
            }
        }
    }
    for (size_t e = 0; e < s->entry_count; e++) {
        if (s->entries[e].group != NULL && !put_collapsed(s->entries[e].group->id, 0.0f, 0.0f, 0.0f, 0.0f)) {
            return PAM_LAYOUT_OUT_OF_MEMORY;
        }
    }
    float left = 0.0f, top = 0.0f, right = 0.0f, bottom = 0.0f;
    for (size_t r = 0; r < count; r++) {
        left = pam_maxf(left, V(r, 0));
        right = pam_maxf(right, V(r, columns));
    }
    for (size_t c = 0; c < columns; c++) {
        top = pam_maxf(top, H(0, c));
        bottom = pam_maxf(bottom, H(count, c));
    }
#undef H
#undef V
    outer->left = left / 2.0f;
    outer->top = top / 2.0f;
    outer->right = right / 2.0f;
    outer->bottom = bottom / 2.0f;
    if (!put_collapsed(table->id, outer->left, outer->top, outer->right, outer->bottom)) {
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
    return 0;
}

/* ---- geometry ----------------------------------------------------------------- */

static bool collapsing(const pam_node *table) {
    return layout_integer_or(table, PAM_PROP_BORDER_COLLAPSE, 0) == 2;
}

/* insets: the outer halves of a collapsing table's grid lines, otherwise its
 * border and padding. */
static float table_length(const pam_node *table, uint16_t key, float fallback) {
    layout_optf value = layout_number(table, key);
    return value.some && pam_finitef(value.value) && value.value >= 0.0f ? value.value : fallback;
}

static layout_edges4 table_insets(const pam_node *table) {
    float all = table_length(table, PAM_PROP_PADDING, 0.0f);
    float horizontal = table_length(table, PAM_PROP_PADDING_HORIZONTAL, all);
    float vertical = table_length(table, PAM_PROP_PADDING_VERTICAL, all);
    layout_edges4 border = layout_border_edges_raw(table);
    layout_edges4 out;
    out.left = border.left + table_length(table, PAM_PROP_PADDING_LEFT, horizontal);
    out.top = border.top + table_length(table, PAM_PROP_PADDING_TOP, vertical);
    out.right = border.right + table_length(table, PAM_PROP_PADDING_RIGHT, horizontal);
    out.bottom = border.bottom + table_length(table, PAM_PROP_PADDING_BOTTOM, vertical);
    return out;
}

typedef struct table_column {
    float minimum;
    float maximum;
    bool has_fixed;
    float fixed;
    bool has_percent;
    float percent;
} table_column;

typedef struct table_geometry {
    layout_edges4 insets;
    float *widths;
    size_t columns;
    float *heights;
} table_geometry;

static bool declared(const table_column *spec, float available, float *out) {
    if (spec->has_fixed) {
        *out = spec->fixed;
        return true;
    }
    if (spec->has_percent) {
        *out = available * spec->percent / 100.0f;
        return true;
    }
    return false;
}

/* CSS 2.1 §17.5.2.1 fixed layout. */
static void fixed_widths(const table_column *specs, size_t columns, float available, float *widths) {
    float used = -0.0f;
    size_t open = 0;
    for (size_t c = 0; c < columns; c++) {
        float value;
        if (declared(&specs[c], available, &value)) {
            used += value;
        } else {
            open++;
        }
    }
    float share = open > 0 ? pam_maxf((available - used) / (float)open, 0.0f) : 0.0f;
    for (size_t c = 0; c < columns; c++) {
        float value;
        widths[c] = declared(&specs[c], available, &value) ? value : share;
    }
}

static bool pick(int group, const table_column *spec) {
    switch (group) {
    case 0: return !spec->has_fixed && !spec->has_percent;
    case 1: return spec->has_fixed && !spec->has_percent;
    default: return true;
    }
}

/* The automatic table layout of browsers. */
static void auto_widths(const table_column *specs, size_t columns, float available, float *preferred,
                        float *widths) {
    for (size_t c = 0; c < columns; c++) {
        const table_column *spec = &specs[c];
        float wanted;
        if (spec->has_percent && pam_finitef(available)) {
            wanted = available * spec->percent / 100.0f;
        } else if (spec->has_fixed) {
            wanted = spec->fixed;
        } else {
            wanted = spec->maximum;
        }
        preferred[c] = pam_maxf(wanted, spec->minimum);
        widths[c] = preferred[c];
    }
    if (!pam_finitef(available)) {
        return;
    }
    float total = -0.0f;
    for (size_t c = 0; c < columns; c++) {
        total += preferred[c];
    }
    if (total < available) {
        float spare = available - total;
        for (int group = 0; group < 3; group++) {
            float weights = -0.0f;
            for (size_t c = 0; c < columns; c++) {
                if (pick(group, &specs[c])) {
                    weights += preferred[c];
                }
            }
            if (weights > 0.0f) {
                for (size_t c = 0; c < columns; c++) {
                    if (pick(group, &specs[c])) {
                        widths[c] = preferred[c] + spare * preferred[c] / weights;
                    }
                }
                return;
            }
        }
        float count = (float)(columns > 0 ? columns : 1);
        for (size_t c = 0; c < columns; c++) {
            widths[c] += spare / count;
        }
    } else if (total > available) {
        float room = -0.0f;
        for (size_t c = 0; c < columns; c++) {
            room += pam_maxf(preferred[c] - specs[c].minimum, 0.0f);
        }
        float excess = pam_minf(total - available, room);
        if (room > 0.0f) {
            for (size_t c = 0; c < columns; c++) {
                widths[c] = preferred[c] - excess * pam_maxf(preferred[c] - specs[c].minimum, 0.0f) / room;
            }
        }
    }
}

static layout_status measure_cell(const layout_measure *m, const pam_node *cell, layout_axis axis, float width,
                                  size_t depth, float *out) {
    return layout_intrinsic_extent(m, cell, axis, width, INFINITY, depth + 3, out);
}

static layout_status geometry_of(const layout_measure *m, const pam_node *table, const table_structure *s,
                                 float width, size_t depth, table_geometry *out) {
    size_t columns = 0;
    for (size_t r = 0; r < s->row_count; r++) {
        if (s->rows[r].cell_count > columns) {
            columns = s->rows[r].cell_count;
        }
    }
    out->columns = columns;
    if (collapsing(table)) {
        LAYOUT_TRY(record_collapsed(m, table, s, columns, &out->insets));
    } else {
        out->insets = table_insets(table);
    }
    float available =
        pam_finitef(width) ? pam_maxf(width - out->insets.left - out->insets.right, 0.0f) : INFINITY;
    table_column *specs = layout_alloc(m, columns ? columns : 1, sizeof(table_column));
    float *preferred = layout_alloc(m, columns ? columns : 1, sizeof(float));
    out->widths = layout_alloc(m, columns ? columns : 1, sizeof(float));
    out->heights = layout_alloc(m, s->row_count ? s->row_count : 1, sizeof(float));
    if (specs == NULL || preferred == NULL || out->widths == NULL || out->heights == NULL) {
        return PAM_LAYOUT_OUT_OF_MEMORY;
    }
    memset(specs, 0, sizeof(table_column) * (columns ? columns : 1));
    bool fixed_layout = layout_integer_or(table, PAM_PROP_TABLE_LAYOUT, 0) == 2 && pam_finitef(available);
    for (size_t r = 0; r < s->row_count; r++) {
        const table_row *row = &s->rows[r];
        for (size_t c = 0; c < row->cell_count; c++) {
            const pam_node *cell = row->cells[c];
            table_column *spec = &specs[c];
            layout_optf points = layout_number(cell, PAM_PROP_WIDTH);
            if (points.some && pam_finitef(points.value)) {
                spec->fixed = spec->has_fixed ? pam_maxf(spec->fixed, points.value) : points.value;
                spec->has_fixed = true;
            }
            layout_optf percent = layout_number(cell, PAM_PROP_WIDTH_PERCENT);
            if (percent.some && pam_finitef(percent.value)) {
                spec->percent = spec->has_percent ? pam_maxf(spec->percent, percent.value) : percent.value;
                spec->has_percent = true;
            }
            if (fixed_layout && r > 0) {
                continue;
            }
            float maximum, minimum;
            LAYOUT_TRY(measure_cell(m, cell, AXIS_HORIZONTAL, INFINITY, depth, &maximum));
            bool previous = layout_min_content_enter();
            layout_status status = measure_cell(m, cell, AXIS_HORIZONTAL, 1.0f, depth, &minimum);
            layout_min_content_exit(previous);
            LAYOUT_TRY(status);
            minimum = pam_minf(minimum, maximum);
            spec->maximum = pam_maxf(spec->maximum, maximum);
            spec->minimum = pam_maxf(spec->minimum, minimum);
        }
    }
    if (fixed_layout) {
        fixed_widths(specs, columns, available, out->widths);
    } else {
        auto_widths(specs, columns, available, preferred, out->widths);
    }
    for (size_t r = 0; r < s->row_count; r++) {
        const table_row *row = &s->rows[r];
        layout_optf explicit_height = layout_dimension(row->node, PAM_PROP_HEIGHT, PAM_PROP_HEIGHT_PERCENT, INFINITY);
        float height = explicit_height.some && pam_finitef(explicit_height.value) ? explicit_height.value : 0.0f;
        height = pam_maxf(height, layout_unwrap_or(layout_number(row->node, PAM_PROP_MIN_HEIGHT), 0.0f));
        for (size_t c = 0; c < row->cell_count; c++) {
            float cell_height;
            LAYOUT_TRY(measure_cell(m, row->cells[c], AXIS_VERTICAL, out->widths[c], depth, &cell_height));
            height = pam_maxf(height, cell_height);
        }
        out->heights[r] = height;
    }
    return 0;
}

static float group_height(const pam_node *group, const float *rows, size_t count) {
    float content = -0.0f;
    for (size_t i = 0; i < count; i++) {
        content += rows[i];
    }
    layout_optf maximum = layout_number(group, PAM_PROP_MAX_HEIGHT);
    float limit = maximum.some && pam_finitef(maximum.value) && maximum.value >= 0.0f ? maximum.value : INFINITY;
    return pam_minf(content, limit);
}

static float width_sum(const table_geometry *g) {
    float sum = -0.0f;
    for (size_t c = 0; c < g->columns; c++) {
        sum += g->widths[c];
    }
    return sum;
}

layout_status layout_table_intrinsic(const layout_measure *m, const pam_node *table, layout_axis axis,
                                     float available_width, size_t depth, float *out) {
    layout_mark mark = layout_mark_get(m);
    table_structure s;
    table_geometry g;
    layout_status status = structure_of(m, table, &s);
    if (status == 0) {
        status = geometry_of(m, table, &s, axis == AXIS_VERTICAL ? available_width : INFINITY, depth, &g);
    }
    if (status == 0) {
        if (axis == AXIS_HORIZONTAL) {
            *out = width_sum(&g) + g.insets.left + g.insets.right;
        } else {
            float height = g.insets.top + g.insets.bottom;
            for (size_t e = 0; e < s.entry_count; e++) {
                const table_entry *entry = &s.entries[e];
                height += entry->group == NULL ? g.heights[entry->first]
                                               : group_height(entry->group, &g.heights[entry->first], entry->count);
            }
            *out = height;
        }
    }
    layout_release(m, mark);
    return status;
}

layout_status layout_table_used_width(const layout_measure *m, const pam_node *table, float width, size_t depth,
                                      float *out) {
    layout_mark mark = layout_mark_get(m);
    table_structure s;
    table_geometry g;
    layout_status status = structure_of(m, table, &s);
    if (status == 0) {
        status = geometry_of(m, table, &s, width, depth, &g);
    }
    if (status == 0) {
        *out = width_sum(&g) + g.insets.left + g.insets.right;
    }
    layout_release(m, mark);
    return status;
}

static layout_status place_row(struct layout_context *context, const table_structure *s, const table_geometry *g,
                               size_t index, float x, float y, float width, size_t depth, pam_u64_map *output) {
    const table_row *row = &s->rows[index];
    float height = g->heights[index];
    LAYOUT_TRY(layout_output_insert(context, output, row->node->id,
                                    pam_layout_layout_units((pam_layout){x, y, width, height})));
    float cursor = x;
    for (size_t c = 0; c < row->cell_count; c++) {
        float cell_width = c < g->columns ? g->widths[c] : 0.0f;
        LAYOUT_TRY(layout_place(context, row->cells[c]->id, (pam_layout){cursor, y, cell_width, height}, depth + 2,
                                output));
        cursor += cell_width;
    }
    return 0;
}

layout_status layout_table_layout(struct layout_context *context, const pam_node *table, pam_layout frame,
                                  size_t depth, pam_u64_map *output) {
    const layout_measure *m = layout_context_measure(context);
    layout_mark mark = layout_mark_get(m);
    table_structure s;
    table_geometry g;
    layout_status status = structure_of(m, table, &s);
    if (status == 0) {
        status = geometry_of(m, table, &s, frame.width, depth, &g);
    }
    if (status != 0) {
        layout_release(m, mark);
        return status;
    }
    float x = frame.x + g.insets.left;
    float width = width_sum(&g);
    float y = frame.y + g.insets.top;
    for (size_t e = 0; e < s.entry_count && status == 0; e++) {
        const table_entry *entry = &s.entries[e];
        if (entry->group == NULL) {
            status = place_row(context, &s, &g, entry->first, x, y, width, depth, output);
            y += g.heights[entry->first];
            continue;
        }
        float height = group_height(entry->group, &g.heights[entry->first], entry->count);
        status = layout_output_insert(context, output, entry->group->id,
                                      pam_layout_layout_units((pam_layout){x, y, width, height}));
        float cursor = y;
        for (size_t i = 0; i < entry->count && status == 0; i++) {
            status = place_row(context, &s, &g, entry->first + i, x, cursor, width, depth, output);
            cursor += g.heights[entry->first + i];
        }
        y += height;
    }
    layout_release(m, mark);
    return status;
}

#endif
