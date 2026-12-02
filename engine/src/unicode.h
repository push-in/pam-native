/* Unicode helpers with the semantics of Rust's std (tables generated from it). */
#ifndef PAM_ENGINE_UNICODE_H
#define PAM_ENGINE_UNICODE_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#include "pam_native_protocol.h"

/* Decodes the code point at byte offset `i` of valid UTF-8; returns the offset
 * of the next one. */
size_t pam_utf8_next(const uint8_t *text, size_t length, size_t i, uint32_t *code_point);
/* Offset of the code point that ends at byte offset `i` (> 0). */
size_t pam_utf8_previous(const uint8_t *text, size_t i, uint32_t *code_point);
size_t pam_utf8_encode(uint32_t code_point, uint8_t out[4]);
size_t pam_utf8_count(const uint8_t *text, size_t length);

/* char::to_uppercase / char::to_lowercase: 1 to 3 code points. */
size_t pam_char_to_upper(uint32_t code_point, uint32_t out[3]);
size_t pam_char_to_lower(uint32_t code_point, uint32_t out[3]);
bool pam_char_is_whitespace(uint32_t code_point); /* char::is_whitespace */
bool pam_char_is_alphabetic(uint32_t code_point); /* char::is_alphabetic */

/* str::to_uppercase / str::to_lowercase (final sigma rule included);
 * append to `out`. */
bool pam_str_to_upper(const uint8_t *text, size_t length, pam_bytes *out);
bool pam_str_to_lower(const uint8_t *text, size_t length, pam_bytes *out);

#endif
