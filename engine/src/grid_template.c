/* Validated container-relative grid plans (port of grid_template.rs).
 * Wire form: `minimum_width,columns,column_gap,row_gap;...`. */
#include <stdlib.h>
#include <string.h>

#include "layout_internal.h"

static bool ascii_digit(uint8_t c) {
    return c >= '0' && c <= '9';
}

static bool ascii_equal_ignore_case(const uint8_t *text, size_t length, const char *word) {
    size_t n = strlen(word);
    if (length != n) {
        return false;
    }
    for (size_t i = 0; i < n; i++) {
        uint8_t c = text[i];
        if (c >= 'A' && c <= 'Z') {
            c = (uint8_t)(c - 'A' + 'a');
        }
        if (c != (uint8_t)word[i]) {
            return false;
        }
    }
    return true;
}

/* Rust `str::parse::<f32>`: optional sign, then "inf"/"infinity"/"nan"
 * (ASCII case-insensitive) or digits [. digits] [e [sign] digits] with at
 * least one mantissa digit. */
bool layout_parse_f32(const uint8_t *text, size_t length, float *out) {
    if (length == 0) {
        return false;
    }
    size_t i = 0;
    bool negative = false;
    if (text[0] == '+' || text[0] == '-') {
        negative = text[0] == '-';
        i = 1;
    }
    const uint8_t *rest = text + i;
    size_t rest_length = length - i;
    if (ascii_equal_ignore_case(rest, rest_length, "inf") || ascii_equal_ignore_case(rest, rest_length, "infinity")) {
        *out = negative ? -INFINITY : INFINITY;
        return true;
    }
    if (ascii_equal_ignore_case(rest, rest_length, "nan")) {
        *out = NAN;
        return true;
    }
    size_t digits = 0;
    while (i < length && ascii_digit(text[i])) {
        i++;
        digits++;
    }
    if (i < length && text[i] == '.') {
        i++;
        while (i < length && ascii_digit(text[i])) {
            i++;
            digits++;
        }
    }
    if (digits == 0) {
        return false;
    }
    if (i < length && (text[i] == 'e' || text[i] == 'E')) {
        i++;
        if (i < length && (text[i] == '+' || text[i] == '-')) {
            i++;
        }
        size_t exponent_digits = 0;
        while (i < length && ascii_digit(text[i])) {
            i++;
            exponent_digits++;
        }
        if (exponent_digits == 0) {
            return false;
        }
    }
    if (i != length) {
        return false;
    }
    /* The syntax is a subset of strtof's: convert a NUL-terminated copy. */
    char stack[64];
    char *buffer = stack;
    if (length >= sizeof(stack)) {
        buffer = malloc(length + 1);
        if (buffer == NULL) {
            return false;
        }
    }
    memcpy(buffer, text, length);
    buffer[length] = '\0';
    *out = strtof(buffer, NULL);
    if (buffer != stack) {
        free(buffer);
    }
    return true;
}

/* Rust `str::parse::<usize>`: optional '+', then decimal digits only. */
static bool parse_usize(const uint8_t *text, size_t length, size_t *out) {
    size_t i = 0;
    if (length > 0 && text[0] == '+') {
        i = 1;
    }
    if (i == length) {
        return false;
    }
    size_t value = 0;
    for (; i < length; i++) {
        if (!ascii_digit(text[i])) {
            return false;
        }
        size_t digit = (size_t)(text[i] - '0');
        if (value > (SIZE_MAX - digit) / 10) {
            return false; /* overflow */
        }
        value = value * 10 + digit;
    }
    *out = value;
    return true;
}

typedef struct field_iter {
    const uint8_t *text;
    size_t length;
    size_t position;
    bool done;
} field_iter;

static bool next_field(field_iter *it, uint8_t separator, const uint8_t **field, size_t *field_length) {
    if (it->done) {
        return false;
    }
    size_t start = it->position;
    size_t end = start;
    while (end < it->length && it->text[end] != separator) {
        end++;
    }
    *field = it->text + start;
    *field_length = end - start;
    if (end == it->length) {
        it->done = true;
    } else {
        it->position = end + 1;
    }
    return true;
}

static layout_grid_template_error parse_dimension(bool present, const uint8_t *text, size_t length, float *out) {
    if (!present) {
        return PAM_GRID_TEMPLATE_INVALID_SHAPE;
    }
    float parsed;
    if (!layout_parse_f32(text, length, &parsed)) {
        return PAM_GRID_TEMPLATE_INVALID_NUMBER;
    }
    if (!pam_finitef(parsed) || parsed < 0.0f) {
        return PAM_GRID_TEMPLATE_INVALID_NUMBER;
    }
    *out = parsed;
    return PAM_GRID_TEMPLATE_OK;
}

layout_grid_template_error pam_grid_template_parse(pam_grid_template *out, const uint8_t *wire, size_t length) {
    out->count = 0;
    if (length == 0 || length > 1024) {
        return PAM_GRID_TEMPLATE_INVALID_SHAPE;
    }
    field_iter rows = {wire, length, 0, false};
    const uint8_t *row;
    size_t row_length;
    while (next_field(&rows, ';', &row, &row_length)) {
        if (out->count == 6) {
            return PAM_GRID_TEMPLATE_INVALID_SHAPE;
        }
        field_iter fields = {row, row_length, 0, false};
        const uint8_t *field;
        size_t field_length;
        layout_grid_template_error error;
        pam_grid_breakpoint level;

        bool present = next_field(&fields, ',', &field, &field_length);
        error = parse_dimension(present, field, field_length, &level.minimum_width);
        if (error != PAM_GRID_TEMPLATE_OK) {
            return error;
        }
        if (!next_field(&fields, ',', &field, &field_length)) {
            return PAM_GRID_TEMPLATE_INVALID_SHAPE;
        }
        if (!parse_usize(field, field_length, &level.columns)) {
            return PAM_GRID_TEMPLATE_INVALID_COLUMNS;
        }
        if (level.columns < 1 || level.columns > 64) {
            return PAM_GRID_TEMPLATE_INVALID_COLUMNS;
        }
        present = next_field(&fields, ',', &field, &field_length);
        error = parse_dimension(present, field, field_length, &level.column_gap);
        if (error != PAM_GRID_TEMPLATE_OK) {
            return error;
        }
        present = next_field(&fields, ',', &field, &field_length);
        error = parse_dimension(present, field, field_length, &level.row_gap);
        if (error != PAM_GRID_TEMPLATE_OK) {
            return error;
        }
        if (next_field(&fields, ',', &field, &field_length)) {
            return PAM_GRID_TEMPLATE_INVALID_SHAPE;
        }
        bool invalid = out->count == 0 ? level.minimum_width != 0.0f
                                        : level.minimum_width <= out->levels[out->count - 1].minimum_width;
        if (invalid) {
            return PAM_GRID_TEMPLATE_INVALID_THRESHOLDS;
        }
        out->levels[out->count++] = level;
    }
    return PAM_GRID_TEMPLATE_OK;
}

layout_grid_template_error pam_grid_template_resolve(const pam_grid_template *tpl, float width, size_t *index,
                                                     pam_grid_breakpoint *plan) {
    if (!pam_finitef(width) || width < 0.0f) {
        return PAM_GRID_TEMPLATE_INVALID_NUMBER;
    }
    /* partition_point over strictly increasing thresholds. */
    size_t point = 0;
    while (point < tpl->count && tpl->levels[point].minimum_width <= width) {
        point++;
    }
    *index = point - 1;
    *plan = tpl->levels[point - 1];
    return PAM_GRID_TEMPLATE_OK;
}
