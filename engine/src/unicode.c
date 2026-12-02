#include "unicode.h"

#include <string.h>

typedef struct pam_range {
    uint32_t first;
    uint32_t last;
} pam_range;

typedef struct pam_case_mapping {
    uint32_t code_point;
    uint32_t count;
    uint32_t mapped[3];
} pam_case_mapping;

#include "unicode_tables.inc"

size_t pam_utf8_next(const uint8_t *s, size_t length, size_t i, uint32_t *cp) {
    uint8_t c = s[i];
    if (c < 0x80) {
        *cp = c;
        return i + 1;
    }
    if (c < 0xE0 && i + 1 < length) {
        *cp = ((uint32_t)(c & 0x1F) << 6) | (s[i + 1] & 0x3F);
        return i + 2;
    }
    if (c < 0xF0 && i + 2 < length) {
        *cp = ((uint32_t)(c & 0x0F) << 12) | ((uint32_t)(s[i + 1] & 0x3F) << 6) | (s[i + 2] & 0x3F);
        return i + 3;
    }
    if (i + 3 < length) {
        *cp = ((uint32_t)(c & 0x07) << 18) | ((uint32_t)(s[i + 1] & 0x3F) << 12) | ((uint32_t)(s[i + 2] & 0x3F) << 6) |
              (s[i + 3] & 0x3F);
        return i + 4;
    }
    *cp = 0xFFFD;
    return length;
}

size_t pam_utf8_previous(const uint8_t *s, size_t i, uint32_t *cp) {
    size_t start = i - 1;
    while (start > 0 && (s[start] & 0xC0) == 0x80) {
        start--;
    }
    pam_utf8_next(s, i, start, cp);
    return start;
}

size_t pam_utf8_encode(uint32_t cp, uint8_t out[4]) {
    if (cp < 0x80) {
        out[0] = (uint8_t)cp;
        return 1;
    }
    if (cp < 0x800) {
        out[0] = (uint8_t)(0xC0 | (cp >> 6));
        out[1] = (uint8_t)(0x80 | (cp & 0x3F));
        return 2;
    }
    if (cp < 0x10000) {
        out[0] = (uint8_t)(0xE0 | (cp >> 12));
        out[1] = (uint8_t)(0x80 | ((cp >> 6) & 0x3F));
        out[2] = (uint8_t)(0x80 | (cp & 0x3F));
        return 3;
    }
    out[0] = (uint8_t)(0xF0 | (cp >> 18));
    out[1] = (uint8_t)(0x80 | ((cp >> 12) & 0x3F));
    out[2] = (uint8_t)(0x80 | ((cp >> 6) & 0x3F));
    out[3] = (uint8_t)(0x80 | (cp & 0x3F));
    return 4;
}

size_t pam_utf8_count(const uint8_t *s, size_t length) {
    size_t count = 0;
    for (size_t i = 0; i < length; i++) {
        count += (s[i] & 0xC0) != 0x80;
    }
    return count;
}

static bool in_ranges(const pam_range *ranges, size_t count, uint32_t cp) {
    size_t low = 0, high = count;
    while (low < high) {
        size_t mid = low + (high - low) / 2;
        if (cp < ranges[mid].first) {
            high = mid;
        } else if (cp > ranges[mid].last) {
            low = mid + 1;
        } else {
            return true;
        }
    }
    return false;
}

static size_t map_case(const pam_case_mapping *table, size_t count, uint32_t cp, uint32_t out[3]) {
    size_t low = 0, high = count;
    while (low < high) {
        size_t mid = low + (high - low) / 2;
        if (cp < table[mid].code_point) {
            high = mid;
        } else if (cp > table[mid].code_point) {
            low = mid + 1;
        } else {
            memcpy(out, table[mid].mapped, sizeof(uint32_t) * 3);
            return table[mid].count;
        }
    }
    out[0] = cp;
    return 1;
}

#define COUNT(table) (sizeof(table) / sizeof((table)[0]))

size_t pam_char_to_upper(uint32_t cp, uint32_t out[3]) {
    return map_case(UPPER, COUNT(UPPER), cp, out);
}

size_t pam_char_to_lower(uint32_t cp, uint32_t out[3]) {
    return map_case(LOWER, COUNT(LOWER), cp, out);
}

bool pam_char_is_whitespace(uint32_t cp) {
    return in_ranges(WHITESPACE, COUNT(WHITESPACE), cp);
}

bool pam_char_is_alphabetic(uint32_t cp) {
    return in_ranges(ALPHABETIC, COUNT(ALPHABETIC), cp);
}

static bool append_code_points(pam_bytes *out, const uint32_t *cps, size_t count) {
    for (size_t i = 0; i < count; i++) {
        uint8_t buffer[4];
        size_t n = pam_utf8_encode(cps[i], buffer);
        if (!pam_bytes_reserve(out, n)) {
            return false;
        }
        memcpy(out->data + out->length, buffer, n);
        out->length += n;
    }
    return true;
}

bool pam_str_to_upper(const uint8_t *text, size_t length, pam_bytes *out) {
    size_t i = 0;
    while (i < length) {
        uint32_t cp, mapped[3];
        i = pam_utf8_next(text, length, i, &cp);
        if (!append_code_points(out, mapped, pam_char_to_upper(cp, mapped))) {
            return false;
        }
    }
    return true;
}

/* Rust core::str: skip case-ignorable characters, then test Cased. */
static bool case_ignorable_then_cased_backward(const uint8_t *text, size_t end) {
    while (end > 0) {
        uint32_t cp;
        end = pam_utf8_previous(text, end, &cp);
        if (!in_ranges(CASE_IGNORABLE, COUNT(CASE_IGNORABLE), cp)) {
            return in_ranges(CASED, COUNT(CASED), cp);
        }
    }
    return false;
}

static bool case_ignorable_then_cased_forward(const uint8_t *text, size_t length, size_t start) {
    while (start < length) {
        uint32_t cp;
        start = pam_utf8_next(text, length, start, &cp);
        if (!in_ranges(CASE_IGNORABLE, COUNT(CASE_IGNORABLE), cp)) {
            return in_ranges(CASED, COUNT(CASED), cp);
        }
    }
    return false;
}

bool pam_str_to_lower(const uint8_t *text, size_t length, pam_bytes *out) {
    size_t i = 0;
    while (i < length) {
        uint32_t cp, mapped[3];
        size_t next = pam_utf8_next(text, length, i, &cp);
        size_t count;
        if (cp == 0x03A3) {
            bool word_final = case_ignorable_then_cased_backward(text, i) &&
                              !case_ignorable_then_cased_forward(text, length, next);
            mapped[0] = word_final ? 0x03C2 : 0x03C3;
            count = 1;
        } else {
            count = pam_char_to_lower(cp, mapped);
        }
        if (!append_code_points(out, mapped, count)) {
            return false;
        }
        i = next;
    }
    return true;
}
