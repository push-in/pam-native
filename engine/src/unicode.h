/* Unicode helpers with the semantics of Rust's std (tables generated from it). */
#ifndef PAM_ENGINE_UNICODE_H
#define PAM_ENGINE_UNICODE_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#include "pam_native_protocol.h"

/* Decodes the code point at byte offset `i` of valid UTF-8; returns the offset
 * of the next one. Inline: text layout decodes every character. */
static inline size_t pam_utf8_next(const uint8_t *s, size_t length, size_t i, uint32_t *cp) {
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
/* Offset of the code point that ends at byte offset `i` (> 0). */
size_t pam_utf8_previous(const uint8_t *text, size_t i, uint32_t *code_point);
size_t pam_utf8_encode(uint32_t code_point, uint8_t out[4]);
size_t pam_utf8_count(const uint8_t *text, size_t length);

/* char::to_uppercase / char::to_lowercase: 1 to 3 code points. */
size_t pam_char_to_upper(uint32_t code_point, uint32_t out[3]);
size_t pam_char_to_lower(uint32_t code_point, uint32_t out[3]);
bool pam_char_is_whitespace_table(uint32_t code_point);
/* char::is_whitespace, with its ASCII fast path (' ' and '\t'..='\r'). */
static inline bool pam_char_is_whitespace(uint32_t code_point) {
    if (code_point < 0x80) {
        return code_point == 0x20 || (code_point >= 0x09 && code_point <= 0x0D);
    }
    return pam_char_is_whitespace_table(code_point);
}
bool pam_char_is_alphabetic(uint32_t code_point); /* char::is_alphabetic */

/* str::to_uppercase / str::to_lowercase (final sigma rule included);
 * append to `out`. */
bool pam_str_to_upper(const uint8_t *text, size_t length, pam_bytes *out);
bool pam_str_to_lower(const uint8_t *text, size_t length, pam_bytes *out);

#endif
