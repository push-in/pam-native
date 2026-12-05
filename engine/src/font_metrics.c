/* Glyph advances of bundled `asset://` fonts (C port of font_metrics.rs). */
#if defined(PAM_ENGINE_DESKTOP) && PAM_ENGINE_DESKTOP && !defined(_WIN32)
#define _XOPEN_SOURCE 700 /* realpath: XSI, not declared by _POSIX_C_SOURCE alone in glibc */
#endif
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "engine_internal.h"
#include "pam_native_keys.h"
#include "ttf.h"
#include "unicode.h"

/* An immutable, shared snapshot (Rust Arc<BTreeMap<char, f32>>): sorted by
 * code point. */
struct pam_glyph_advances {
    size_t references;
    size_t count;
    uint32_t *code_points;
    float *advances;
};

struct pam_text_metrics {
    pam_u64_map nodes; /* node id -> pam_glyph_advances* */
};

typedef struct font_file {
    char *path;
    uint8_t *bytes;
    size_t length;
} font_file;

typedef struct cached_font {
    uint8_t *family;
    size_t family_length;
    uint16_t weight;
    size_t file; /* index into files */
    /* advances (growing, sorted by code point) */
    uint32_t *code_points;
    float *advances;
    size_t count;
    size_t capacity;
    pam_glyph_advances *snapshot;
} cached_font;

struct pam_font_metrics_cache {
    bool has_asset_root;
    char *asset_root;
    size_t asset_root_length;
    cached_font *fonts;
    size_t font_count;
    size_t font_capacity;
    font_file *files;
    size_t file_count;
    size_t file_capacity;
    pam_text_metrics metrics;
};

bool pam_glyph_advance(const pam_glyph_advances *advances, uint32_t code_point, float *advance) {
    size_t low = 0, high = advances->count;
    while (low < high) {
        size_t mid = low + (high - low) / 2;
        if (advances->code_points[mid] < code_point) {
            low = mid + 1;
        } else {
            high = mid;
        }
    }
    if (low < advances->count && advances->code_points[low] == code_point) {
        *advance = advances->advances[low];
        return true;
    }
    return false;
}

const pam_glyph_advances *pam_text_metrics_get(const pam_text_metrics *metrics, uint64_t node_id) {
    if (metrics == NULL) {
        return NULL;
    }
    const pam_map_value *value = pam_u64_map_get(&metrics->nodes, node_id);
    return value != NULL ? value->pointer : NULL;
}

static void snapshot_release(pam_glyph_advances *snapshot) {
    if (snapshot != NULL && --snapshot->references == 0) {
        free(snapshot->code_points);
        free(snapshot->advances);
        free(snapshot);
    }
}

static pam_glyph_advances *snapshot_retain(pam_glyph_advances *snapshot) {
    snapshot->references++;
    return snapshot;
}

static void metrics_remove(pam_text_metrics *metrics, uint64_t id) {
    pam_map_value *value = pam_u64_map_get(&metrics->nodes, id);
    if (value != NULL) {
        snapshot_release(value->pointer);
        pam_u64_map_remove(&metrics->nodes, id);
    }
}

static void metrics_clear(pam_text_metrics *metrics) {
    for (uint32_t i = 0; i < metrics->nodes.capacity; i++) {
        if (metrics->nodes.used[i]) {
            snapshot_release(metrics->nodes.values[i].pointer);
        }
    }
    pam_u64_map_clear(&metrics->nodes);
}

pam_font_metrics_cache *pam_font_metrics_new(void) {
    pam_font_metrics_cache *cache = calloc(1, sizeof(*cache));
    if (cache != NULL) {
        pam_u64_map_init(&cache->metrics.nodes);
    }
    return cache;
}

static void clear_fonts(pam_font_metrics_cache *cache) {
    for (size_t i = 0; i < cache->font_count; i++) {
        cached_font *font = &cache->fonts[i];
        free(font->family);
        free(font->code_points);
        free(font->advances);
        snapshot_release(font->snapshot);
    }
    cache->font_count = 0;
    for (size_t i = 0; i < cache->file_count; i++) {
        free(cache->files[i].path);
        free(cache->files[i].bytes);
    }
    cache->file_count = 0;
}

void pam_font_metrics_free(pam_font_metrics_cache *cache) {
    if (cache == NULL) {
        return;
    }
    clear_fonts(cache);
    free(cache->fonts);
    free(cache->files);
    metrics_clear(&cache->metrics);
    pam_u64_map_free(&cache->metrics.nodes);
    free(cache->asset_root);
    free(cache);
}

bool pam_font_metrics_set_asset_root(pam_font_metrics_cache *cache, const char *path, size_t length) {
    if (cache->has_asset_root && cache->asset_root_length == length && memcmp(cache->asset_root, path, length) == 0) {
        return true;
    }
    char *copy = malloc(length + 1);
    if (copy == NULL) {
        return false;
    }
    memcpy(copy, path, length);
    copy[length] = '\0';
    free(cache->asset_root);
    cache->asset_root = copy;
    cache->asset_root_length = length;
    cache->has_asset_root = true;
    clear_fonts(cache);
    metrics_clear(&cache->metrics);
    return true;
}

#if PAM_ENGINE_DESKTOP
/* Path::canonicalize: the absolute path with every symlink resolved, as a
 * malloc'ed UTF-8 string (NULL when it does not exist). */
static char *canonicalize(const char *path) {
#if defined(_WIN32)
    return pam_desktop_canonical_path(path);
#else
    return realpath(path, NULL);
#endif
}

/* Lexical checks alone would follow a symlink inside the application
 * (`assets/font.ttf -> /home/user/secret`): resolve the root and the font and
 * require the font to be a file inside the root. Consumes `joined`. */
static char *resolve_inside(const char *root_path, char *joined) {
    char *root = canonicalize(root_path);
    char *resolved = root == NULL ? NULL : canonicalize(joined);
    free(joined);
    bool inside = false;
    if (resolved != NULL) {
        /* Path::starts_with compares whole components. */
        size_t n = strlen(root);
        while (n > 1 && (root[n - 1] == '/' || root[n - 1] == '\\')) {
            n--;
        }
        inside = strncmp(resolved, root, n) == 0 &&
                 (resolved[n] == '\0' || resolved[n] == '/' || resolved[n] == '\\' || root[n - 1] == '/' ||
                  root[n - 1] == '\\');
        inside = inside && pam_desktop_is_regular_file(resolved);
    }
    free(root);
    if (!inside) {
        free(resolved);
        return NULL;
    }
    return resolved;
}
#endif

/* resolve_asset_font: NULL when the family is not a safe relative asset
 * path. The result is malloc'ed; *failed is set on allocation failure. */
static char *resolve_asset_font(const pam_font_metrics_cache *cache, const uint8_t *family, size_t length) {
    static const char prefix[] = "asset://";
#if PAM_ENGINE_DESKTOP
    /* A list measures with its first family when that is packaged. */
    {
        size_t cursor = 0;
        PamDesktopFontFamily first;
        if (!pam_desktop_font_family_next(family, length, &cursor, &first) ||
            first.kind != PAM_DESKTOP_FONT_FAMILY_ASSET) {
            return NULL;
        }
        family = first.name;
        length = first.name_length;
    }
#endif
    size_t prefix_length = sizeof(prefix) - 1;
    if (length < prefix_length || memcmp(family, prefix, prefix_length) != 0) {
        return NULL;
    }
    const uint8_t *relative = family + prefix_length;
    size_t relative_length = length - prefix_length;
    if (relative_length > 0 && relative[0] == '/') {
        return NULL; /* absolute */
    }
#if PAM_ENGINE_DESKTOP && defined(_WIN32)
    /* Windows paths: a root (`\x`, `\\server`) or a drive prefix (`C:`) is
     * not a Normal component either. */
    if ((relative_length > 0 && relative[0] == '\\') || (relative_length > 1 && relative[1] == ':')) {
        return NULL;
    }
#define PAM_PATH_SEPARATOR(c) ((c) == '/' || (c) == '\\')
#else
#define PAM_PATH_SEPARATOR(c) ((c) == '/')
#endif
    /* Path::components: only Normal and CurDir components are allowed (no
     * `..`). */
    size_t start = 0;
    for (size_t i = 0; i <= relative_length; i++) {
        if (i == relative_length || PAM_PATH_SEPARATOR(relative[i])) {
            if (i - start == 2 && relative[start] == '.' && relative[start + 1] == '.') {
                return NULL;
            }
            start = i + 1;
        }
    }
    if (!cache->has_asset_root) {
        return NULL;
    }
    size_t root_length = cache->asset_root_length;
    bool separator = root_length > 0 && cache->asset_root[root_length - 1] != '/';
    char *path = malloc(root_length + (separator ? 1 : 0) + relative_length + 1);
    if (path == NULL) {
        return NULL;
    }
    memcpy(path, cache->asset_root, root_length);
    size_t at = root_length;
    if (separator) {
        path[at++] = '/';
    }
    memcpy(path + at, relative, relative_length);
    path[at + relative_length] = '\0';
    /* An interior NUL makes fs::read fail: keep it so the read fails too. */
    for (size_t i = 0; i < at + relative_length; i++) {
        if (path[i] == '\0') {
            path[0] = '\0';
            break;
        }
    }
#if PAM_ENGINE_DESKTOP
    if (path[0] == '\0') {
        free(path);
        return NULL;
    }
    char *root = malloc(root_length + 1);
    if (root == NULL) {
        free(path);
        return NULL;
    }
    memcpy(root, cache->asset_root, root_length);
    root[root_length] = '\0';
    char *resolved = memchr(root, '\0', root_length) == NULL ? resolve_inside(root, path) : (free(path), NULL);
    free(root);
    return resolved;
#else
    return path;
#endif
}

#if PAM_ENGINE_DESKTOP
char *pam_desktop_resolve_asset_font(const pam_font_metrics_cache *cache, const uint8_t *family, size_t length) {
    return resolve_asset_font(cache, family, length);
}
#endif

/* fs::read(path).unwrap_or_default() */
static void read_file(const char *path, uint8_t **bytes, size_t *length) {
    *bytes = NULL;
    *length = 0;
    if (path[0] == '\0') {
        return;
    }
    FILE *file = fopen(path, "rb");
    if (file == NULL) {
        return;
    }
    uint8_t *data = NULL;
    size_t size = 0, capacity = 0;
    for (;;) {
        if (size == capacity) {
            size_t next = capacity == 0 ? 65536 : capacity * 2;
            uint8_t *grown = realloc(data, next);
            if (grown == NULL) {
                free(data);
                fclose(file);
                return;
            }
            data = grown;
            capacity = next;
        }
        size_t read = fread(data + size, 1, capacity - size, file);
        size += read;
        if (read == 0) {
            break;
        }
    }
    bool failed = ferror(file) != 0;
    fclose(file);
    if (failed || size == 0) {
        free(data);
        return;
    }
    *bytes = data;
    *length = size;
}

/* files.entry(path).or_insert_with(read); SIZE_MAX on allocation failure. */
static size_t file_entry(pam_font_metrics_cache *cache, char *path) {
    for (size_t i = 0; i < cache->file_count; i++) {
        if (strcmp(cache->files[i].path, path) == 0) {
            free(path);
            return i;
        }
    }
    if (cache->file_count == cache->file_capacity) {
        size_t next = cache->file_capacity == 0 ? 4 : cache->file_capacity * 2;
        font_file *grown = realloc(cache->files, next * sizeof(*grown));
        if (grown == NULL) {
            free(path);
            return SIZE_MAX;
        }
        cache->files = grown;
        cache->file_capacity = next;
    }
    font_file *file = &cache->files[cache->file_count];
    file->path = path;
    read_file(path, &file->bytes, &file->length);
    return cache->file_count++;
}

/* One required (family, weight) instance of this call. */
typedef struct required_font {
    const uint8_t *family;
    size_t family_length;
    uint16_t weight;
    uint32_t *characters;
    size_t count;
    size_t capacity;
    pam_glyph_advances *snapshot; /* this call's snapshot (borrowed) */
} required_font;

static int compare_family(const uint8_t *a, size_t a_length, uint16_t a_weight, const uint8_t *b, size_t b_length,
                          uint16_t b_weight) {
    size_t common = a_length < b_length ? a_length : b_length;
    int order = common > 0 ? memcmp(a, b, common) : 0;
    if (order != 0) {
        return order;
    }
    if (a_length != b_length) {
        return a_length < b_length ? -1 : 1;
    }
    return a_weight < b_weight ? -1 : a_weight > b_weight ? 1 : 0;
}

static int compare_required(const void *left, const void *right) {
    const required_font *a = left, *b = right;
    return compare_family(a->family, a->family_length, a->weight, b->family, b->family_length, b->weight);
}

static int compare_u32(const void *left, const void *right) {
    uint32_t a = *(const uint32_t *)left, b = *(const uint32_t *)right;
    return a < b ? -1 : a > b ? 1 : 0;
}

static bool push_character(required_font *font, uint32_t character) {
    if (font->count == font->capacity) {
        size_t next = font->capacity == 0 ? 32 : font->capacity * 2;
        uint32_t *grown = realloc(font->characters, next * sizeof(*grown));
        if (grown == NULL) {
            return false;
        }
        font->characters = grown;
        font->capacity = next;
    }
    font->characters[font->count++] = character;
    return true;
}

static cached_font *font_entry(pam_font_metrics_cache *cache, const required_font *required, char *path) {
    for (size_t i = 0; i < cache->font_count; i++) {
        cached_font *font = &cache->fonts[i];
        if (font->weight == required->weight && font->family_length == required->family_length &&
            memcmp(font->family, required->family, required->family_length) == 0) {
            free(path);
            return font;
        }
    }
    if (cache->font_count == cache->font_capacity) {
        size_t next = cache->font_capacity == 0 ? 4 : cache->font_capacity * 2;
        cached_font *grown = realloc(cache->fonts, next * sizeof(*grown));
        if (grown == NULL) {
            free(path);
            return NULL;
        }
        cache->fonts = grown;
        cache->font_capacity = next;
    }
    cached_font *font = &cache->fonts[cache->font_count];
    memset(font, 0, sizeof(*font));
    font->family = malloc(required->family_length + 1);
    font->snapshot = calloc(1, sizeof(*font->snapshot));
    if (font->family == NULL || font->snapshot == NULL) {
        free(font->family);
        free(font->snapshot);
        free(path);
        return NULL;
    }
    font->snapshot->references = 1;
    memcpy(font->family, required->family, required->family_length);
    font->family_length = required->family_length;
    font->weight = required->weight;
    font->file = file_entry(cache, path);
    if (font->file == SIZE_MAX) {
        free(font->family);
        free(font->snapshot);
        return NULL;
    }
    cache->font_count++;
    return font;
}

/* advances.insert(character, advance) into the sorted arrays. */
static bool font_insert(cached_font *font, size_t position, uint32_t character, float advance) {
    if (font->count == font->capacity) {
        size_t next = font->capacity == 0 ? 64 : font->capacity * 2;
        uint32_t *code_points = realloc(font->code_points, next * sizeof(*code_points));
        if (code_points == NULL) {
            return false;
        }
        font->code_points = code_points;
        float *advances = realloc(font->advances, next * sizeof(*advances));
        if (advances == NULL) {
            return false;
        }
        font->advances = advances;
        font->capacity = next;
    }
    memmove(font->code_points + position + 1, font->code_points + position,
            (font->count - position) * sizeof(*font->code_points));
    memmove(font->advances + position + 1, font->advances + position, (font->count - position) * sizeof(float));
    font->code_points[position] = character;
    font->advances[position] = advance;
    font->count++;
    return true;
}

static pam_glyph_advances *snapshot_of(const cached_font *font) {
    pam_glyph_advances *snapshot = calloc(1, sizeof(*snapshot));
    if (snapshot == NULL) {
        return NULL;
    }
    snapshot->references = 1;
    snapshot->count = font->count;
    if (font->count > 0) {
        snapshot->code_points = malloc(font->count * sizeof(uint32_t));
        snapshot->advances = malloc(font->count * sizeof(float));
        if (snapshot->code_points == NULL || snapshot->advances == NULL) {
            free(snapshot->code_points);
            free(snapshot->advances);
            free(snapshot);
            return NULL;
        }
        memcpy(snapshot->code_points, font->code_points, font->count * sizeof(uint32_t));
        memcpy(snapshot->advances, font->advances, font->count * sizeof(float));
    }
    return snapshot;
}

/* The `for (family, characters) in required_characters` body. */
static void measure_font(pam_font_metrics_cache *cache, required_font *required) {
    char *path = resolve_asset_font(cache, required->family, required->family_length);
    if (path == NULL) {
        return;
    }
    cached_font *font = font_entry(cache, required, path);
    if (font == NULL) {
        return;
    }
    const font_file *file = &cache->files[font->file];
    if (file->length == 0) {
        return;
    }
    pam_ttf_face face;
    if (pam_ttf_face_parse(&face, file->bytes, file->length, 0) != PAM_TTF_OK) {
        return;
    }
    (void)pam_ttf_set_variation(&face, PAM_TTF_TAG('w', 'g', 'h', 't'), (float)required->weight);
    float units_per_em = (float)face.units_per_em;
    bool changed = false;
    for (size_t i = 0; i < required->count; i++) {
        uint32_t character = required->characters[i];
        size_t low = 0, high = font->count;
        while (low < high) {
            size_t mid = low + (high - low) / 2;
            if (font->code_points[mid] < character) {
                low = mid + 1;
            } else {
                high = mid;
            }
        }
        if (low < font->count && font->code_points[low] == character) {
            continue;
        }
        float advance = 0.0f;
        uint16_t glyph, units;
        if (pam_ttf_glyph_index(&face, character, &glyph) && pam_ttf_glyph_hor_advance(&face, glyph, &units)) {
            advance = (float)units / units_per_em;
        }
        if (!font_insert(font, low, character, advance)) {
            break;
        }
        changed = true;
    }
    if (changed) {
        pam_glyph_advances *snapshot = snapshot_of(font);
        if (snapshot == NULL) {
            return;
        }
        snapshot_release(font->snapshot);
        font->snapshot = snapshot;
    }
    required->snapshot = font->snapshot;
}

typedef struct changed_node {
    uint64_t id;
    size_t font; /* index into the required fonts */
} changed_node;

const pam_text_metrics *pam_font_metrics_measure_nodes(pam_font_metrics_cache *cache, const pam_tree *tree,
                                                       const uint64_t *ids, size_t count) {
    required_font *required = NULL;
    size_t required_count = 0, required_capacity = 0;
    changed_node *changed = count > 0 ? malloc(count * sizeof(*changed)) : NULL;
    size_t changed_count = 0;
    bool failed = count > 0 && changed == NULL;

    for (size_t n = 0; n < count && !failed; n++) {
        uint64_t id = ids[n];
        metrics_remove(&cache->metrics, id);
        const pam_node *node = pam_tree_get(tree, id);
        if (node == NULL || node->kind != PAM_KIND_TEXT) {
            continue;
        }
        const pam_value *family = pam_node_get(node, PAM_PROP_FONT_FAMILY);
        const pam_value *text = pam_node_get(node, PAM_PROP_TEXT);
        if (family == NULL || family->tag != PAM_VALUE_STRING || text == NULL || text->tag != PAM_VALUE_STRING) {
            continue;
        }
        float weight_value;
        if (!pam_value_as_number(pam_node_get(node, PAM_PROP_FONT_WEIGHT), &weight_value)) {
            weight_value = 400.0f;
        }
        uint16_t weight = pam_f32_to_u16(pam_clampf(weight_value, 1.0f, 1000.0f));
        size_t index = 0;
        while (index < required_count &&
               compare_family(required[index].family, required[index].family_length, required[index].weight,
                              family->u.bytes, family->length, weight) != 0) {
            index++;
        }
        if (index == required_count) {
            if (required_count == required_capacity) {
                size_t next = required_capacity == 0 ? 4 : required_capacity * 2;
                required_font *grown = realloc(required, next * sizeof(*grown));
                if (grown == NULL) {
                    failed = true;
                    break;
                }
                required = grown;
                required_capacity = next;
            }
            memset(&required[required_count], 0, sizeof(required[0]));
            required[required_count].family = family->length > 0 ? family->u.bytes : (const uint8_t *)"";
            required[required_count].family_length = family->length;
            required[required_count].weight = weight;
            required_count++;
        }
        changed[changed_count].id = id;
        changed[changed_count].font = index;
        changed_count++;
        required_font *font = &required[index];
        size_t offset = 0;
        while (offset < text->length && !failed) {
            uint32_t character, variants[3];
            offset = pam_utf8_next(text->u.bytes, text->length, offset, &character);
            failed = !push_character(font, character);
            size_t lower = pam_char_to_lower(character, variants);
            for (size_t v = 0; v < lower && !failed; v++) {
                failed = !push_character(font, variants[v]);
            }
            size_t upper = pam_char_to_upper(character, variants);
            for (size_t v = 0; v < upper && !failed; v++) {
                failed = !push_character(font, variants[v]);
            }
        }
    }

    if (!failed) {
        /* BTreeMap / BTreeSet order. The changed nodes keep their required
         * index, so sort a permutation instead of the array itself. */
        size_t *order = required_count > 0 ? malloc(required_count * sizeof(*order)) : NULL;
        if (required_count > 0 && order == NULL) {
            failed = true;
        } else {
            for (size_t i = 0; i < required_count; i++) {
                order[i] = i;
            }
            for (size_t i = 1; i < required_count; i++) {
                size_t key = order[i];
                size_t j = i;
                while (j > 0 && compare_required(&required[order[j - 1]], &required[key]) > 0) {
                    order[j] = order[j - 1];
                    j--;
                }
                order[j] = key;
            }
            for (size_t k = 0; k < required_count; k++) {
                required_font *font = &required[order[k]];
                if (font->count > 1) {
                    qsort(font->characters, font->count, sizeof(uint32_t), compare_u32);
                    size_t unique = 1;
                    for (size_t i = 1; i < font->count; i++) {
                        if (font->characters[i] != font->characters[unique - 1]) {
                            font->characters[unique++] = font->characters[i];
                        }
                    }
                    font->count = unique;
                }
                measure_font(cache, font);
            }
            free(order);
        }
    }

    for (size_t i = 0; i < changed_count && !failed; i++) {
        pam_glyph_advances *snapshot = required[changed[i].font].snapshot;
        if (snapshot == NULL) {
            continue;
        }
        pam_map_value value;
        memset(&value, 0, sizeof(value));
        value.pointer = snapshot_retain(snapshot);
        if (!pam_u64_map_put(&cache->metrics.nodes, changed[i].id, value)) {
            snapshot_release(snapshot);
        }
    }
    for (size_t i = 0; i < required_count; i++) {
        free(required[i].characters);
    }
    free(required);
    free(changed);
    return &cache->metrics;
}

const pam_text_metrics *pam_font_metrics_measure_tree(pam_font_metrics_cache *cache, const pam_tree *tree) {
    metrics_clear(&cache->metrics);
    uint64_t *ids = tree->count > 0 ? malloc(tree->count * sizeof(*ids)) : NULL;
    if (tree->count > 0 && ids == NULL) {
        return &cache->metrics;
    }
    for (uint32_t i = 0; i < tree->count; i++) {
        ids[i] = tree->nodes[i].id;
    }
    const pam_text_metrics *metrics = pam_font_metrics_measure_nodes(cache, tree, ids, tree->count);
    free(ids);
    return metrics;
}
