/* Minimal TrueType/OpenType reader (see ttf.h): a port of the parts of
 * ttf-parser 0.25.1 that font_metrics.rs reaches. Function comments name the
 * ttf-parser item they follow. */
#include "ttf.h"

#include <string.h>

/* ---- parser.rs: Stream ------------------------------------------------------ */

typedef struct stream {
    const uint8_t *data;
    size_t length;
    size_t offset;
} stream;

static stream stream_new(const uint8_t *data, size_t length) {
    stream s = {data, length, 0};
    return s;
}

/* Stream::new_at */
static bool stream_new_at(const uint8_t *data, size_t length, size_t offset, stream *out) {
    if (offset > length) {
        return false;
    }
    out->data = data;
    out->length = length;
    out->offset = offset;
    return true;
}

/* data.get(offset..offset + size) */
static bool range_ok(size_t length, size_t offset, size_t size) {
    return offset <= length && size <= length - offset;
}

static uint16_t be16(const uint8_t *p) {
    return (uint16_t)((uint16_t)p[0] << 8 | p[1]);
}

static uint32_t be32(const uint8_t *p) {
    return (uint32_t)p[0] << 24 | (uint32_t)p[1] << 16 | (uint32_t)p[2] << 8 | (uint32_t)p[3];
}

static bool read_bytes(stream *s, size_t size, const uint8_t **out) {
    if (!range_ok(s->length, s->offset, size)) {
        return false;
    }
    *out = s->data + s->offset;
    s->offset += size;
    return true;
}

static bool read_u8(stream *s, uint8_t *out) {
    const uint8_t *p;
    if (!read_bytes(s, 1, &p)) {
        return false;
    }
    *out = p[0];
    return true;
}

static bool read_u16(stream *s, uint16_t *out) {
    const uint8_t *p;
    if (!read_bytes(s, 2, &p)) {
        return false;
    }
    *out = be16(p);
    return true;
}

static bool read_i16(stream *s, int16_t *out) {
    uint16_t value;
    if (!read_u16(s, &value)) {
        return false;
    }
    *out = (int16_t)value;
    return true;
}

static bool read_u32(stream *s, uint32_t *out) {
    const uint8_t *p;
    if (!read_bytes(s, 4, &p)) {
        return false;
    }
    *out = be32(p);
    return true;
}

/* Stream::read_array16 / read_array32 */
static bool read_array(stream *s, size_t count, size_t size, pam_ttf_slice *out) {
    const uint8_t *p;
    if (!read_bytes(s, count * size, &p)) {
        return false;
    }
    out->data = p;
    out->length = count * size;
    return true;
}

/* Stream::read_at::<u16> */
static bool read_at_u16(const uint8_t *data, size_t length, size_t offset, uint16_t *out) {
    if (!range_ok(length, offset, 2)) {
        return false;
    }
    *out = be16(data + offset);
    return true;
}

static uint32_t slice_len(pam_ttf_slice slice, size_t size) {
    return (uint32_t)(slice.length / size);
}

/* LazyArray16::<u16>::len() */
static uint16_t array16_len(pam_ttf_slice slice, size_t size) {
    return (uint16_t)(slice.length / size);
}

/* f32_bound */
static float f32_bound(float minimum, float value, float maximum) {
    if (value > maximum) {
        return maximum;
    } else if (value < minimum) {
        return minimum;
    }
    return value;
}

/* `f as i16` (saturating, NaN -> 0) */
static int16_t f32_to_i16(float value) {
    if (value != value) {
        return 0;
    }
    if (value >= 32767.0f) {
        return INT16_MAX;
    }
    if (value <= -32768.0f) {
        return INT16_MIN;
    }
    return (int16_t)value;
}

/* NormalizedCoordinate::from(f32) */
static int16_t normalized_coordinate(float value) {
    return f32_to_i16(f32_bound(-1.0f, value, 1.0f) * 16384.0f);
}

static int16_t wrap_i16(int32_t value) {
    return (int16_t)(uint16_t)(uint32_t)value;
}

/* ---- tables ------------------------------------------------------------------ */

typedef struct raw_tables {
    pam_ttf_slice head, hhea, maxp;
    bool has_hmtx, has_cmap, has_fvar, has_avar, has_hvar;
    pam_ttf_slice hmtx, cmap, fvar, avar, hvar;
} raw_tables;

/* hmtx::Table::parse */
static bool parse_hmtx(pam_ttf_face *face, uint16_t number_of_metrics, uint16_t number_of_glyphs, pam_ttf_slice data) {
    if (number_of_metrics == 0) {
        return false;
    }
    stream s = stream_new(data.data, data.length);
    if (!read_array(&s, number_of_metrics, 4, &face->hmtx_metrics)) {
        return false;
    }
    if (number_of_glyphs >= number_of_metrics) {
        number_of_metrics = (uint16_t)(number_of_metrics + (number_of_glyphs - number_of_metrics));
    }
    face->hmtx_number_of_metrics = number_of_metrics;
    return true;
}

/* cmap::Table::parse */
static bool parse_cmap(pam_ttf_face *face, pam_ttf_slice data) {
    stream s = stream_new(data.data, data.length);
    s.offset += 2;
    uint16_t count;
    if (!read_u16(&s, &count) || !read_array(&s, count, 8, &face->cmap_records)) {
        return false;
    }
    face->cmap = data;
    return true;
}

/* fvar::Table::parse */
static bool parse_fvar(pam_ttf_face *face, pam_ttf_slice data) {
    stream s = stream_new(data.data, data.length);
    uint32_t version;
    uint16_t axes_offset, axis_count;
    if (!read_u32(&s, &version) || version != 0x00010000u || !read_u16(&s, &axes_offset)) {
        return false;
    }
    s.offset += 2;
    if (!read_u16(&s, &axis_count) || axis_count == 0) {
        return false;
    }
    stream axes;
    if (!stream_new_at(data.data, data.length, axes_offset, &axes)) {
        return false;
    }
    return read_array(&axes, axis_count, 20, &face->fvar_axes);
}

/* avar::Table::parse */
static bool parse_avar(pam_ttf_face *face, pam_ttf_slice data) {
    stream s = stream_new(data.data, data.length);
    uint32_t version;
    if (!read_u32(&s, &version) || version != 0x00010000u) {
        return false;
    }
    s.offset += 2;
    if (!read_u16(&s, &face->avar_count)) {
        return false;
    }
    face->avar_maps.data = s.data + s.offset;
    face->avar_maps.length = s.length - s.offset;
    return true;
}

/* hvar::Table::parse with ItemVariationStore::parse */
static bool parse_hvar(pam_ttf_face *face, pam_ttf_slice data) {
    stream s = stream_new(data.data, data.length);
    uint32_t version, store_offset;
    if (!read_u32(&s, &version) || version != 0x00010000u || !read_u32(&s, &store_offset)) {
        return false;
    }
    stream store;
    if (!stream_new_at(data.data, data.length, store_offset, &store)) {
        return false;
    }
    face->store_data.data = store.data + store.offset;
    face->store_data.length = store.length - store.offset;
    stream regions = store;
    uint16_t format, count;
    uint32_t region_list_offset;
    if (!read_u16(&store, &format) || format != 1 || !read_u32(&store, &region_list_offset) ||
        !read_u16(&store, &count) || !read_array(&store, count, 4, &face->store_offsets)) {
        return false;
    }
    regions.offset += region_list_offset;
    uint16_t axis_count, region_count;
    if (!read_u16(&regions, &axis_count) || !read_u16(&regions, &region_count)) {
        return false;
    }
    uint32_t total = (uint32_t)region_count * axis_count;
    if (total > UINT16_MAX || !read_array(&regions, total, 6, &face->store_regions)) {
        return false;
    }
    face->store_region_axis_count = axis_count;
    uint32_t advance_mapping, lsb_mapping, rsb_mapping;
    if (!read_u32(&s, &advance_mapping) || !read_u32(&s, &lsb_mapping) || !read_u32(&s, &rsb_mapping)) {
        return false;
    }
    face->hvar = data;
    face->hvar_advance_mapping_offset = advance_mapping;
    return true;
}

/* RawFace::parse + Face::collect_tables */
static pam_ttf_error collect_tables(const uint8_t *data, size_t length, uint32_t index, raw_tables *tables) {
    stream s = stream_new(data, length);
    uint32_t magic;
    if (!read_u32(&s, &magic)) {
        return PAM_TTF_UNKNOWN_MAGIC;
    }
    bool collection = magic == 0x74746366u;
    if (!collection && magic != 0x00010000u && magic != 0x74727565u && magic != 0x4F54544Fu) {
        return PAM_TTF_UNKNOWN_MAGIC;
    }
    if (collection) {
        s.offset += 4;
        uint32_t faces;
        pam_ttf_slice offsets;
        if (!read_u32(&s, &faces) || !read_array(&s, faces, 4, &offsets)) {
            return PAM_TTF_MALFORMED_FONT;
        }
        if (index >= slice_len(offsets, 4)) {
            return PAM_TTF_FACE_INDEX_OUT_OF_BOUNDS;
        }
        size_t face_offset = be32(offsets.data + (size_t)index * 4);
        if (face_offset < s.offset) {
            return PAM_TTF_MALFORMED_FONT;
        }
        face_offset -= s.offset;
        if (s.offset + face_offset > s.length) {
            return PAM_TTF_MALFORMED_FONT;
        }
        s.offset += face_offset;
        if (!read_u32(&s, &magic)) {
            return PAM_TTF_UNKNOWN_MAGIC;
        }
        if (magic != 0x00010000u && magic != 0x74727565u && magic != 0x4F54544Fu) {
            return PAM_TTF_UNKNOWN_MAGIC;
        }
    } else if (index != 0) {
        return PAM_TTF_FACE_INDEX_OUT_OF_BOUNDS;
    }
    uint16_t table_count;
    if (!read_u16(&s, &table_count)) {
        return PAM_TTF_MALFORMED_FONT;
    }
    s.offset += 6;
    pam_ttf_slice records;
    if (!read_array(&s, table_count, 16, &records)) {
        return PAM_TTF_MALFORMED_FONT;
    }
    memset(tables, 0, sizeof(*tables));
    for (uint16_t i = 0; i < table_count; i++) {
        const uint8_t *record = records.data + (size_t)i * 16;
        uint32_t tag = be32(record);
        size_t start = be32(record + 8);
        size_t size = be32(record + 12);
        bool present = range_ok(length, start, size);
        pam_ttf_slice slice = {present ? data + start : NULL, present ? size : 0};
        switch (tag) {
        case PAM_TTF_TAG('h', 'e', 'a', 'd'):
            tables->head = slice;
            break;
        case PAM_TTF_TAG('h', 'h', 'e', 'a'):
            tables->hhea = slice;
            break;
        case PAM_TTF_TAG('m', 'a', 'x', 'p'):
            tables->maxp = slice;
            break;
        case PAM_TTF_TAG('h', 'm', 't', 'x'):
            tables->has_hmtx = present;
            tables->hmtx = slice;
            break;
        case PAM_TTF_TAG('c', 'm', 'a', 'p'):
            tables->has_cmap = present;
            tables->cmap = slice;
            break;
        case PAM_TTF_TAG('f', 'v', 'a', 'r'):
            tables->has_fvar = present;
            tables->fvar = slice;
            break;
        case PAM_TTF_TAG('a', 'v', 'a', 'r'):
            tables->has_avar = present;
            tables->avar = slice;
            break;
        case PAM_TTF_TAG('H', 'V', 'A', 'R'):
            tables->has_hvar = present;
            tables->hvar = slice;
            break;
        default:
            break;
        }
    }
    return PAM_TTF_OK;
}

pam_ttf_error pam_ttf_face_parse(pam_ttf_face *face, const uint8_t *data, size_t length, uint32_t index) {
    memset(face, 0, sizeof(*face));
    raw_tables tables;
    pam_ttf_error error = collect_tables(data, length, index, &tables);
    if (error != PAM_TTF_OK) {
        return error;
    }
    /* head::Table::parse */
    if (tables.head.length < 54) {
        return PAM_TTF_NO_HEAD_TABLE;
    }
    uint16_t units_per_em = be16(tables.head.data + 18);
    uint16_t index_to_location_format = be16(tables.head.data + 50);
    if (units_per_em < 16 || units_per_em > 16384 || index_to_location_format > 1) {
        return PAM_TTF_NO_HEAD_TABLE;
    }
    face->units_per_em = units_per_em;
    /* hhea::Table::parse */
    if (tables.hhea.length < 36) {
        return PAM_TTF_NO_HHEA_TABLE;
    }
    uint16_t number_of_metrics = be16(tables.hhea.data + 34);
    /* maxp::Table::parse */
    stream maxp = stream_new(tables.maxp.data, tables.maxp.length);
    uint32_t version;
    uint16_t glyphs;
    if (!read_u32(&maxp, &version) || !(version == 0x00005000u || version == 0x00010000u) ||
        !read_u16(&maxp, &glyphs) || glyphs == 0) {
        return PAM_TTF_NO_MAXP_TABLE;
    }
    face->number_of_glyphs = glyphs;

    face->has_hmtx = tables.has_hmtx && parse_hmtx(face, number_of_metrics, glyphs, tables.hmtx);
    face->has_cmap = tables.has_cmap && parse_cmap(face, tables.cmap);
    face->has_avar = tables.has_avar && parse_avar(face, tables.avar);
    face->has_fvar = tables.has_fvar && parse_fvar(face, tables.fvar);
    face->has_hvar = tables.has_hvar && parse_hvar(face, tables.hvar);
    if (face->has_fvar) {
        uint16_t axes = array16_len(face->fvar_axes, 20);
        face->coordinate_count = (uint8_t)(axes < PAM_TTF_MAX_VAR_COORDS ? axes : PAM_TTF_MAX_VAR_COORDS);
    }
    return PAM_TTF_OK;
}

/* ---- variations ---------------------------------------------------------------- */

/* avar::map_value; `index` selects the segment map. */
static bool avar_map_value(pam_ttf_slice map, int16_t value, int16_t *out) {
    uint16_t count = array16_len(map, 4);
#define FROM(i) ((int16_t)be16(map.data + (size_t)(i) * 4))
#define TO(i) ((int16_t)be16(map.data + (size_t)(i) * 4 + 2))
    if (count == 0) {
        *out = value;
        return true;
    } else if (count == 1) {
        *out = wrap_i16((int32_t)wrap_i16((int32_t)value - FROM(0)) + TO(0));
        return true;
    }
    if (value <= FROM(0)) {
        *out = wrap_i16((int32_t)wrap_i16((int32_t)value - FROM(0)) + TO(0));
        return true;
    }
    uint16_t i = 1;
    while (i < count && value > FROM(i)) {
        i++;
    }
    if (i == count) {
        i--;
    }
    int16_t curr_from = FROM(i), curr_to = TO(i);
    if (value >= curr_from) {
        *out = wrap_i16((int32_t)wrap_i16((int32_t)value - curr_from) + curr_to);
        return true;
    }
    int16_t prev_from = FROM(i - 1), prev_to = TO(i - 1);
    if (prev_from == curr_from) {
        *out = prev_to;
        return true;
    }
#undef FROM
#undef TO
    int32_t denominator = (int32_t)curr_from - prev_from;
    int32_t k = (int32_t)((uint32_t)((int32_t)curr_to - prev_to) * (uint32_t)((int32_t)value - prev_from) +
                          (uint32_t)(denominator / 2));
    int32_t mapped = prev_to + k / denominator;
    if (mapped < INT16_MIN || mapped > INT16_MAX) {
        return false;
    }
    *out = (int16_t)mapped;
    return true;
}

/* avar::Table::map_coordinate */
static void avar_map_coordinate(pam_ttf_face *face, size_t coordinate_index) {
    if (face->avar_count != face->coordinate_count) {
        return;
    }
    stream s = stream_new(face->avar_maps.data, face->avar_maps.length);
    pam_ttf_slice map = {NULL, 0};
    for (size_t i = 0; i <= coordinate_index; i++) {
        uint16_t count;
        if (i >= face->coordinate_count || !read_u16(&s, &count) || !read_array(&s, count, 4, &map)) {
            return;
        }
    }
    int16_t mapped;
    if (avar_map_value(map, face->coordinates[coordinate_index], &mapped)) {
        face->coordinates[coordinate_index] = mapped;
    }
}

static float fixed_of(const uint8_t *p) {
    return (float)(int32_t)be32(p) / 65536.0f;
}

bool pam_ttf_set_variation(pam_ttf_face *face, uint32_t axis, float value) {
    if (!face->has_fvar) {
        return false;
    }
    uint16_t axes = array16_len(face->fvar_axes, 20);
    if (axes >= PAM_TTF_MAX_VAR_COORDS) {
        return false;
    }
    for (uint16_t i = 0; i < axes; i++) {
        const uint8_t *record = face->fvar_axes.data + (size_t)i * 20;
        if (be32(record) != axis) {
            continue;
        }
        float raw_min = fixed_of(record + 4);
        float def = fixed_of(record + 8);
        float raw_max = fixed_of(record + 12);
        /* VariationAxis::parse: def.min(min), def.max(max) */
        float minimum = raw_min != raw_min ? def : def != def ? raw_min : (def < raw_min ? def : raw_min);
        float maximum = raw_max != raw_max ? def : def != def ? raw_max : (def > raw_max ? def : raw_max);
        /* VariationAxis::normalized_value */
        float v = f32_bound(minimum, value, maximum);
        if (v == def) {
            v = 0.0f;
        } else if (v < def) {
            v = (v - def) / (def - minimum);
        } else {
            v = (v - def) / (maximum - def);
        }
        face->coordinates[i] = normalized_coordinate(v);
        if (face->has_avar) {
            avar_map_coordinate(face, i);
        }
    }
    return true;
}

/* RegionAxisCoordinatesRecord::evaluate_axis */
static float evaluate_axis(const uint8_t *record, int16_t coord) {
    int16_t start = (int16_t)be16(record), peak = (int16_t)be16(record + 2), end = (int16_t)be16(record + 4);
    if (start > peak || peak > end) {
        return 1.0f;
    }
    if (start < 0 && end > 0 && peak != 0) {
        return 1.0f;
    }
    if (peak == 0 || coord == peak) {
        return 1.0f;
    }
    if (coord <= start || end <= coord) {
        return 0.0f;
    }
    if (coord < peak) {
        return (float)wrap_i16((int32_t)coord - start) / (float)wrap_i16((int32_t)peak - start);
    }
    return (float)wrap_i16((int32_t)end - coord) / (float)wrap_i16((int32_t)end - peak);
}

/* VariationRegionList::evaluate_region */
static float evaluate_region(const pam_ttf_face *face, uint16_t index) {
    float v = 1.0f;
    uint16_t regions = array16_len(face->store_regions, 6);
    for (uint8_t i = 0; i < face->coordinate_count; i++) {
        uint16_t position = (uint16_t)((uint16_t)(index * face->store_region_axis_count) + i);
        if (position >= regions) {
            return 0.0f;
        }
        float factor = evaluate_axis(face->store_regions.data + (size_t)position * 6, face->coordinates[i]);
        if (factor == 0.0f) {
            return 0.0f;
        }
        v *= factor;
    }
    return v;
}

/* ItemVariationStore::parse_delta */
static bool parse_delta(const pam_ttf_face *face, uint16_t outer_index, uint16_t inner_index, float *out) {
    if (outer_index >= array16_len(face->store_offsets, 4)) {
        return false;
    }
    uint32_t offset = be32(face->store_offsets.data + (size_t)outer_index * 4);
    stream s;
    if (!stream_new_at(face->store_data.data, face->store_data.length, offset, &s)) {
        return false;
    }
    uint16_t item_count, word_delta_count, region_index_count;
    pam_ttf_slice region_indices;
    if (!read_u16(&s, &item_count) || !read_u16(&s, &word_delta_count) || !read_u16(&s, &region_index_count) ||
        !read_array(&s, region_index_count, 2, &region_indices)) {
        return false;
    }
    if (inner_index >= item_count) {
        return false;
    }
    bool long_words = (word_delta_count & 0x8000) != 0;
    word_delta_count &= 0x7FFF;
    uint16_t delta_set_len = (uint16_t)(word_delta_count + region_index_count);
    if (long_words) {
        delta_set_len = (uint16_t)(delta_set_len * 2);
    }
    s.offset += (size_t)inner_index * delta_set_len;
    float delta = 0.0f;
    uint16_t i = 0;
    while (i < word_delta_count) {
        if (i >= region_index_count) {
            return false;
        }
        uint16_t region = be16(region_indices.data + (size_t)i * 2);
        float number;
        if (long_words) {
            uint32_t value;
            if (!read_u32(&s, &value)) {
                return false;
            }
            number = (float)(int32_t)value;
        } else {
            int16_t value;
            if (!read_i16(&s, &value)) {
                return false;
            }
            number = (float)value;
        }
        delta += number * evaluate_region(face, region);
        i++;
    }
    while (i < region_index_count) {
        uint16_t region = be16(region_indices.data + (size_t)i * 2);
        float number;
        if (long_words) {
            int16_t value;
            if (!read_i16(&s, &value)) {
                return false;
            }
            number = (float)value;
        } else {
            uint8_t value;
            if (!read_u8(&s, &value)) {
                return false;
            }
            number = (float)(int8_t)value;
        }
        delta += number * evaluate_region(face, region);
        i++;
    }
    *out = delta;
    return true;
}

/* DeltaSetIndexMap::map */
static bool delta_set_index_map(const uint8_t *data, size_t length, uint32_t index, uint16_t *outer,
                                uint16_t *inner) {
    stream s = stream_new(data, length);
    uint8_t format, entry_format;
    uint32_t map_count;
    if (!read_u8(&s, &format) || !read_u8(&s, &entry_format)) {
        return false;
    }
    if (format == 0) {
        uint16_t count;
        if (!read_u16(&s, &count)) {
            return false;
        }
        map_count = count;
    } else if (!read_u32(&s, &map_count)) {
        return false;
    }
    if (map_count == 0) {
        return false;
    }
    if (index >= map_count) {
        index = map_count - 1;
    }
    size_t entry_size = (size_t)((entry_format >> 4) & 3) + 1;
    uint32_t inner_bits = (uint32_t)(entry_format & 0xF) + 1;
    s.offset += entry_size * index;
    const uint8_t *bytes;
    if (!read_bytes(&s, entry_size, &bytes)) {
        return false;
    }
    uint32_t n = 0;
    for (size_t i = 0; i < entry_size; i++) {
        n = (n << 8) + bytes[i];
    }
    uint32_t outer_index = n >> inner_bits;
    uint32_t inner_index = n & ((1u << inner_bits) - 1);
    if (outer_index > UINT16_MAX || inner_index > UINT16_MAX) {
        return false;
    }
    *outer = (uint16_t)outer_index;
    *inner = (uint16_t)inner_index;
    return true;
}

/* hvar::Table::advance_offset */
static bool hvar_advance_offset(const pam_ttf_face *face, uint16_t glyph, float *out) {
    uint16_t outer = 0, inner = glyph;
    if (face->hvar_advance_mapping_offset != 0) {
        size_t offset = face->hvar_advance_mapping_offset;
        if (offset > face->hvar.length) {
            return false;
        }
        if (!delta_set_index_map(face->hvar.data + offset, face->hvar.length - offset, glyph, &outer, &inner)) {
            return false;
        }
    }
    return parse_delta(face, outer, inner, out);
}

/* hmtx::Table::advance */
static bool hmtx_advance(const pam_ttf_face *face, uint16_t glyph, uint16_t *out) {
    if (glyph >= face->hmtx_number_of_metrics) {
        return false;
    }
    uint16_t metrics = array16_len(face->hmtx_metrics, 4);
    if (glyph < metrics) {
        *out = be16(face->hmtx_metrics.data + (size_t)glyph * 4);
        return true;
    }
    if (metrics == 0) {
        return false;
    }
    *out = be16(face->hmtx_metrics.data + (size_t)(metrics - 1) * 4);
    return true;
}

bool pam_ttf_glyph_hor_advance(const pam_ttf_face *face, uint16_t glyph, uint16_t *advance) {
    uint16_t base;
    if (!face->has_hmtx || !hmtx_advance(face, glyph, &base)) {
        return false;
    }
    float value = (float)base;
    if (face->has_fvar && face->has_hvar) {
        float offset;
        if (hvar_advance_offset(face, glyph, &offset)) {
            value += offset + 0.5f;
        }
    }
    /* u16::try_num_from(f32) */
    if (!(value >= -2147483648.0f && value < 2147483648.0f)) {
        return false;
    }
    int32_t truncated = (int32_t)value;
    if (truncated < 0 || truncated > UINT16_MAX) {
        return false;
    }
    *advance = (uint16_t)truncated;
    return true;
}

/* ---- cmap ------------------------------------------------------------------------- */

enum { FORMAT_UNSUPPORTED = -1 };

/* Subtables::get: parses the subtable header; false ends the iteration. */
static bool cmap_subtable(const pam_ttf_face *face, uint16_t index, uint16_t *platform, uint16_t *encoding,
                          uint16_t *format, const uint8_t **data, size_t *length) {
    if (index >= array16_len(face->cmap_records, 8)) {
        return false;
    }
    const uint8_t *record = face->cmap_records.data + (size_t)index * 8;
    *platform = be16(record);
    if (*platform > 4) {
        return false;
    }
    *encoding = be16(record + 2);
    size_t offset = be32(record + 4);
    if (offset > face->cmap.length) {
        return false;
    }
    *data = face->cmap.data + offset;
    *length = face->cmap.length - offset;
    if (!read_at_u16(*data, *length, 0, format)) {
        return false;
    }
    stream s = stream_new(*data, *length);
    pam_ttf_slice ignored;
    switch (*format) {
    case 0:
        s.offset += 6;
        return read_array(&s, 256, 1, &ignored);
    case 2: {
        s.offset += 6;
        pam_ttf_slice keys;
        if (!read_array(&s, 256, 2, &keys)) {
            return false;
        }
        uint16_t maximum = 0;
        for (size_t i = 0; i < 256; i++) {
            uint16_t key = (uint16_t)(be16(keys.data + i * 2) / 8);
            maximum = key > maximum ? key : maximum;
        }
        return read_array(&s, (size_t)maximum + 1, 8, &ignored);
    }
    case 4: {
        s.offset += 6;
        uint16_t seg_count_x2;
        if (!read_u16(&s, &seg_count_x2) || seg_count_x2 < 2) {
            return false;
        }
        uint16_t seg_count = seg_count_x2 / 2;
        s.offset += 6;
        if (!read_array(&s, seg_count, 2, &ignored)) {
            return false;
        }
        s.offset += 2;
        return read_array(&s, seg_count, 2, &ignored) && read_array(&s, seg_count, 2, &ignored) &&
               read_array(&s, seg_count, 2, &ignored);
    }
    case 6: {
        s.offset += 6;
        uint16_t first, count;
        return read_u16(&s, &first) && read_u16(&s, &count) && read_array(&s, count, 2, &ignored);
    }
    case 8:
        return true;
    case 10: {
        s.offset += 12;
        uint32_t first, count;
        return read_u32(&s, &first) && read_u32(&s, &count) && read_array(&s, count, 2, &ignored);
    }
    case 12:
    case 13: {
        s.offset += 12;
        uint32_t count;
        return read_u32(&s, &count) && read_array(&s, count, 12, &ignored);
    }
    case 14: {
        s.offset += 6;
        uint32_t count;
        return read_u32(&s, &count) && read_array(&s, count, 11, &ignored);
    }
    default:
        return false;
    }
}

static bool format4_glyph(const uint8_t *data, size_t length, uint32_t code_point, uint16_t *glyph) {
    if (code_point > UINT16_MAX) {
        return false;
    }
    uint16_t cp = (uint16_t)code_point;
    uint16_t seg_count = be16(data + 6) / 2;
    size_t end_codes = 14;
    size_t start_codes = end_codes + (size_t)seg_count * 2 + 2;
    size_t id_deltas = start_codes + (size_t)seg_count * 2;
    size_t id_range_offset_pos = id_deltas + (size_t)seg_count * 2;
    uint16_t start = 0, end = seg_count;
    while (end > start) {
        uint16_t index = (uint16_t)((start + end) / 2);
        uint16_t end_value = be16(data + end_codes + (size_t)index * 2);
        if (end_value >= cp) {
            uint16_t start_value = be16(data + start_codes + (size_t)index * 2);
            if (start_value > cp) {
                end = index;
            } else {
                uint16_t id_range_offset = be16(data + id_range_offset_pos + (size_t)index * 2);
                int16_t id_delta = (int16_t)be16(data + id_deltas + (size_t)index * 2);
                if (id_range_offset == 0) {
                    *glyph = (uint16_t)(cp + (uint16_t)id_delta);
                    return true;
                } else if (id_range_offset == 0xFFFF) {
                    return false;
                }
                uint32_t delta = ((uint32_t)cp - start_value) * 2;
                if (delta > UINT16_MAX) {
                    return false;
                }
                uint16_t pos = (uint16_t)(id_range_offset_pos + (size_t)index * 2);
                pos = (uint16_t)(pos + (uint16_t)delta);
                pos = (uint16_t)(pos + id_range_offset);
                uint16_t value;
                if (!read_at_u16(data, length, pos, &value) || value == 0) {
                    return false;
                }
                int16_t id = (int16_t)(uint16_t)((uint16_t)value + (uint16_t)id_delta);
                if (id < 0) {
                    return false;
                }
                *glyph = (uint16_t)id;
                return true;
            }
        } else {
            start = (uint16_t)(index + 1);
        }
    }
    return false;
}

static bool format2_glyph(const uint8_t *data, size_t length, uint32_t code_point, uint16_t *glyph) {
    if (code_point > UINT16_MAX) {
        return false;
    }
    uint16_t cp = (uint16_t)code_point;
    uint16_t high_byte = cp >> 8, low_byte = cp & 0x00FF;
    const uint8_t *keys = data + 6;
    uint16_t maximum = 0;
    for (size_t k = 0; k < 256; k++) {
        uint16_t key = (uint16_t)(be16(keys + k * 2) / 8);
        maximum = key > maximum ? key : maximum;
    }
    uint16_t sub_header_count = (uint16_t)(maximum + 1);
    size_t sub_headers_offset = 6 + 512;
    uint16_t i = cp < 0xff ? 0 : (uint16_t)(be16(keys + (size_t)high_byte * 2) / 8);
    if (i >= sub_header_count) {
        return false;
    }
    const uint8_t *header = data + sub_headers_offset + (size_t)i * 8;
    uint16_t first_code = be16(header), entry_count = be16(header + 2);
    int16_t id_delta = (int16_t)be16(header + 4);
    uint16_t id_range_offset = be16(header + 6);
    uint32_t range_end = (uint32_t)first_code + entry_count;
    if (range_end > UINT16_MAX) {
        return false;
    }
    if (low_byte < first_code || low_byte >= range_end) {
        return false;
    }
    size_t index_offset = (size_t)(low_byte - first_code) * 2;
    size_t offset = sub_headers_offset + 8 * ((size_t)i + 1) - 2 + id_range_offset + index_offset;
    uint16_t value;
    if (!read_at_u16(data, length, offset, &value) || value == 0) {
        return false;
    }
    int32_t id = ((int32_t)value + id_delta) % 65536;
    if (id < 0 || id > UINT16_MAX) {
        return false;
    }
    *glyph = (uint16_t)id;
    return true;
}

static bool subtable_glyph(uint16_t format, const uint8_t *data, size_t length, uint32_t code_point,
                           uint16_t *glyph) {
    switch (format) {
    case 0:
        if (code_point >= 256 || data[6 + code_point] == 0) {
            return false;
        }
        *glyph = data[6 + code_point];
        return true;
    case 2:
        return format2_glyph(data, length, code_point, glyph);
    case 4:
        return format4_glyph(data, length, code_point, glyph);
    case 6: {
        if (code_point > UINT16_MAX) {
            return false;
        }
        uint16_t first = be16(data + 6), count = be16(data + 8);
        if ((uint16_t)code_point < first) {
            return false;
        }
        uint16_t index = (uint16_t)((uint16_t)code_point - first);
        if (index >= count) {
            return false;
        }
        *glyph = be16(data + 10 + (size_t)index * 2);
        return true;
    }
    case 10: {
        uint32_t first = be32(data + 12), count = be32(data + 16);
        if (code_point < first || code_point - first >= count) {
            return false;
        }
        *glyph = be16(data + 20 + (size_t)(code_point - first) * 2);
        return true;
    }
    case 12: {
        uint32_t count = be32(data + 12);
        const uint8_t *groups = data + 16;
        if (count == 0) {
            return false;
        }
        /* LazyArray32::binary_search_by */
        uint32_t size = count, base = 0;
        while (size > 1) {
            uint32_t half = size / 2, mid = base + half;
            const uint8_t *group = groups + (size_t)mid * 12;
            bool greater = be32(group) > code_point;
            base = greater ? base : mid;
            size -= half;
        }
        const uint8_t *group = groups + (size_t)base * 12;
        uint32_t start_char = be32(group), end_char = be32(group + 4), start_glyph = be32(group + 8);
        if (start_char > code_point || end_char < code_point) {
            return false;
        }
        uint64_t id = (uint64_t)start_glyph + code_point;
        if (id > UINT32_MAX || id < start_char) {
            return false;
        }
        id -= start_char;
        if (id > UINT16_MAX) {
            return false;
        }
        *glyph = (uint16_t)id;
        return true;
    }
    case 13: {
        uint32_t count = be32(data + 12);
        for (uint32_t g = 0; g < count; g++) {
            const uint8_t *group = data + 16 + (size_t)g * 12;
            if (code_point >= be32(group) && code_point <= be32(group + 4)) {
                uint32_t id = be32(group + 8);
                if (id > UINT16_MAX) {
                    return false;
                }
                *glyph = (uint16_t)id;
                return true;
            }
        }
        return false;
    }
    default: /* 8 (unsupported) and 14 (variation sequences) */
        return false;
    }
}

bool pam_ttf_glyph_index(const pam_ttf_face *face, uint32_t code_point, uint16_t *glyph) {
    if (!face->has_cmap) {
        return false;
    }
    uint16_t count = array16_len(face->cmap_records, 8);
    for (uint16_t index = 0; index < count; index++) {
        uint16_t platform, encoding, format;
        const uint8_t *data;
        size_t length;
        if (!cmap_subtable(face, index, &platform, &encoding, &format, &data, &length)) {
            return false;
        }
        bool unicode = platform == 0 || (platform == 3 && encoding == 1) ||
                       (platform == 3 && encoding == 10 && (format == 12 || format == 13));
        if (!unicode) {
            continue;
        }
        if (subtable_glyph(format, data, length, code_point, glyph)) {
            return true;
        }
    }
    return false;
}
