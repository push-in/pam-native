/* CSS `font-family` lists shared by every desktop text backend (C port of
 * pam-desktop-engine font_family.rs). Desktop profile only. */
#include "engine_internal.h"

#if PAM_ENGINE_DESKTOP

#include <string.h>

#include "unicode.h"

/* str::trim (Unicode White_Space) of text[*start .. *start + *length]. */
static void trim(const uint8_t *text, size_t *start, size_t *length) {
    size_t begin = *start, end = *start + *length;
    while (begin < end) {
        uint32_t code_point;
        size_t next = pam_utf8_next(text, end, begin, &code_point);
        if (!pam_char_is_whitespace(code_point)) {
            break;
        }
        begin = next;
    }
    while (end > begin) {
        uint32_t code_point;
        size_t previous = pam_utf8_previous(text, end, &code_point);
        if (!pam_char_is_whitespace(code_point)) {
            break;
        }
        end = previous;
    }
    *start = begin;
    *length = end - begin;
}

static void entry_trim(const uint8_t *text, size_t *start, size_t *length) {
    trim(text, start, length);
    /* trim_matches(['"', '\'']) */
    size_t begin = *start, end = *start + *length;
    while (begin < end && (text[begin] == '"' || text[begin] == '\'')) {
        begin++;
    }
    while (end > begin && (text[end - 1] == '"' || text[end - 1] == '\'')) {
        end--;
    }
    *start = begin;
    *length = end - begin;
    trim(text, start, length);
}

static bool equals_ascii_lowercase(const uint8_t *text, size_t length, const char *expected) {
    size_t n = strlen(expected);
    if (n != length) {
        return false;
    }
    for (size_t i = 0; i < n; i++) {
        uint8_t c = text[i];
        if (c >= 'A' && c <= 'Z') {
            c = (uint8_t)(c + ('a' - 'A'));
        }
        if (c != (uint8_t)expected[i]) {
            return false;
        }
    }
    return true;
}

/* Family::parse: false when the entry is empty. */
static bool parse(const uint8_t *list, size_t start, size_t length, PamDesktopFontFamily *family) {
    entry_trim(list, &start, &length);
    if (length == 0) {
        return false;
    }
    const uint8_t *entry = list + start;
    family->name = NULL;
    family->name_length = 0;
    if (length >= 8 && memcmp(entry, "asset://", 8) == 0) {
        family->kind = PAM_DESKTOP_FONT_FAMILY_ASSET;
        family->name = entry;
        family->name_length = length;
        return true;
    }
    if (equals_ascii_lowercase(entry, length, "system-ui") || equals_ascii_lowercase(entry, length, "system") ||
        equals_ascii_lowercase(entry, length, "sans-serif")) {
        family->kind = PAM_DESKTOP_FONT_FAMILY_SYSTEM_UI;
        return true;
    }
#if defined(__APPLE__)
    if (equals_ascii_lowercase(entry, length, "blinkmacsystemfont")) {
        family->kind = PAM_DESKTOP_FONT_FAMILY_SYSTEM_UI;
        return true;
    }
#endif
    if (equals_ascii_lowercase(entry, length, "monospace")) {
        family->kind = PAM_DESKTOP_FONT_FAMILY_MONOSPACE;
        return true;
    }
    if (equals_ascii_lowercase(entry, length, "serif")) {
        family->kind = PAM_DESKTOP_FONT_FAMILY_SERIF;
        return true;
    }
    family->kind = PAM_DESKTOP_FONT_FAMILY_NAMED;
    family->name = entry;
    family->name_length = length;
    return true;
}

int32_t pam_desktop_font_family_next(const uint8_t *list, size_t length, size_t *cursor,
                                     PamDesktopFontFamily *family) {
    if (list == NULL || cursor == NULL || family == NULL) {
        return 0;
    }
    /* `split(',')` yields one more piece than there are commas: a cursor of
     * length + 1 marks the end. */
    while (*cursor <= length) {
        size_t start = *cursor;
        size_t end = start;
        while (end < length && list[end] != ',') {
            end++;
        }
        *cursor = end + 1;
        if (parse(list, start, end - start, family)) {
            return 1;
        }
    }
    return 0;
}

int32_t pam_desktop_font_family_is_generic(PamDesktopFontFamilyKind kind) {
    return kind != PAM_DESKTOP_FONT_FAMILY_ASSET && kind != PAM_DESKTOP_FONT_FAMILY_NAMED;
}

int32_t pam_desktop_font_family_first_asset(const uint8_t *list, size_t length, const uint8_t **asset,
                                            size_t *asset_length) {
    size_t cursor = 0;
    PamDesktopFontFamily family;
    while (pam_desktop_font_family_next(list, length, &cursor, &family)) {
        if (family.kind == PAM_DESKTOP_FONT_FAMILY_ASSET) {
            if (asset != NULL) {
                *asset = family.name;
            }
            if (asset_length != NULL) {
                *asset_length = family.name_length;
            }
            return 1;
        }
    }
    return 0;
}

#endif
