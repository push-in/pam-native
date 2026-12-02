/* Minimal TrueType/OpenType reader: the subset of ttf-parser 0.25.1
 * (features "std" + "variable-fonts") that font_metrics.rs uses:
 * Face::parse(data, 0), units_per_em, set_variation, glyph_index and
 * glyph_hor_advance (hmtx + HVAR, or gvar phantom points when the variable
 * face has no HVAR). Every rule, including the handling of malformed data,
 * follows the ttf-parser source; integer arithmetic that wraps in a Rust
 * release build wraps here too. Every read is bounds checked. */
#ifndef PAM_ENGINE_TTF_H
#define PAM_ENGINE_TTF_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

/* FaceParsingError, in ttf-parser declaration order. */
typedef enum pam_ttf_error {
    PAM_TTF_OK = 0,
    PAM_TTF_MALFORMED_FONT = 1,
    PAM_TTF_UNKNOWN_MAGIC = 2,
    PAM_TTF_FACE_INDEX_OUT_OF_BOUNDS = 3,
    PAM_TTF_NO_HEAD_TABLE = 4,
    PAM_TTF_NO_HHEA_TABLE = 5,
    PAM_TTF_NO_MAXP_TABLE = 6
} pam_ttf_error;

#define PAM_TTF_MAX_VAR_COORDS 64

typedef struct pam_ttf_slice {
    const uint8_t *data;
    size_t length;
} pam_ttf_slice;

/* A parsed face. It borrows the font bytes, which must outlive it. No heap
 * allocation: a face needs no cleanup. */
typedef struct pam_ttf_face {
    uint16_t units_per_em;
    uint16_t number_of_glyphs;
    uint8_t index_to_location_format; /* 0 short, 1 long */

    bool has_hmtx;
    pam_ttf_slice hmtx_metrics; /* 4-byte records */
    uint16_t hmtx_number_of_metrics;

    bool has_cmap;
    pam_ttf_slice cmap;         /* the whole table */
    pam_ttf_slice cmap_records; /* 8-byte encoding records */

    bool has_glyf; /* loca and glyf */
    pam_ttf_slice loca;
    pam_ttf_slice glyf;

    bool has_fvar;
    pam_ttf_slice fvar_axes; /* 20-byte records */

    bool has_avar;
    uint16_t avar_count;
    pam_ttf_slice avar_maps;

    bool has_gvar;
    uint16_t gvar_axis_count;
    bool gvar_long_offsets;
    pam_ttf_slice gvar_shared_tuples;
    pam_ttf_slice gvar_offsets;
    pam_ttf_slice gvar_data;

    bool has_hvar;
    pam_ttf_slice hvar;
    uint32_t hvar_advance_mapping_offset; /* 0: none */
    pam_ttf_slice store_data;             /* item variation store */
    pam_ttf_slice store_offsets;          /* u32 data offsets */
    uint16_t store_region_axis_count;
    pam_ttf_slice store_regions; /* 6-byte records */

    uint8_t coordinate_count;
    int16_t coordinates[PAM_TTF_MAX_VAR_COORDS];
} pam_ttf_face;

/* Face::parse(data, index). */
pam_ttf_error pam_ttf_face_parse(pam_ttf_face *face, const uint8_t *data, size_t length, uint32_t index);
/* Rust Debug name of a FaceParsingError ("MalformedFont", ...). */
const char *pam_ttf_error_name(pam_ttf_error error);
/* Face::set_variation: false when the face is not variable (None). */
bool pam_ttf_set_variation(pam_ttf_face *face, uint32_t axis, float value);
/* Face::glyph_index: false when None. */
bool pam_ttf_glyph_index(const pam_ttf_face *face, uint32_t code_point, uint16_t *glyph);
/* Face::glyph_hor_advance: false when None. */
bool pam_ttf_glyph_hor_advance(const pam_ttf_face *face, uint16_t glyph, uint16_t *advance);

#define PAM_TTF_TAG(a, b, c, d) \
    (((uint32_t)(a) << 24) | ((uint32_t)(b) << 16) | ((uint32_t)(c) << 8) | (uint32_t)(d))

#endif
