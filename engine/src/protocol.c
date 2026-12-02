/* Pam Native wire protocol: decoding, validation and encoding. */
#include "pam_native_protocol.h"

#include <math.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

const uint8_t PAM_TREE_MAGIC[4] = {'P', 'N', 'T', '1'};
const uint8_t PAM_PATCH_MAGIC[4] = {'P', 'N', 'P', '1'};
const uint8_t PAM_BATCH_MAGIC[4] = {'P', 'N', 'B', '1'};

const char *const PAM_CAPABILITIES[PAM_CAPABILITY_COUNT] = {
    "compiler.freeze.v1", "plugins.composer.v1", "renderer.incremental.v1",
    "runtime.modules.v1", "wire.binary.v1",
};

/* ---- errors -------------------------------------------------------------- */

static bool fail(pam_protocol_error *error, pam_protocol_error_code code, uint64_t a, uint64_t b) {
    if (error != NULL) {
        error->code = code;
        error->a = a;
        error->b = b;
        error->limit = NULL;
    }
    return false;
}

static bool fail_limit(pam_protocol_error *error, const char *limit) {
    if (error != NULL) {
        error->code = PAM_ERR_LIMIT_EXCEEDED;
        error->a = 0;
        error->b = 0;
        error->limit = limit;
    }
    return false;
}

static bool ok(pam_protocol_error *error) {
    if (error != NULL) {
        memset(error, 0, sizeof(*error));
    }
    return true;
}

size_t pam_protocol_error_display(const pam_protocol_error *e, char *b, size_t n) {
    unsigned long long a = (unsigned long long)e->a;
    unsigned long long c = (unsigned long long)e->b;
    int written = 0;
    switch (e->code) {
    case PAM_PROTOCOL_OK: written = snprintf(b, n, "ok"); break;
    case PAM_ERR_INVALID_MAGIC: written = snprintf(b, n, "invalid " PAM_PRODUCT_NAME " frame magic"); break;
    case PAM_ERR_UNSUPPORTED_VERSION:
        written = snprintf(b, n, "unsupported " PAM_PRODUCT_NAME " protocol version %llu", a);
        break;
    case PAM_ERR_UNEXPECTED_END: written = snprintf(b, n, "truncated " PAM_PRODUCT_NAME " frame"); break;
    case PAM_ERR_TRAILING_BYTES: written = snprintf(b, n, "trailing bytes in " PAM_PRODUCT_NAME " frame"); break;
    case PAM_ERR_INVALID_UTF8: written = snprintf(b, n, "string property is not valid UTF-8"); break;
    case PAM_ERR_INVALID_BOOLEAN: written = snprintf(b, n, "boolean property is neither 0 nor 1"); break;
    case PAM_ERR_INVALID_FLOAT: written = snprintf(b, n, "floating property must be finite"); break;
    case PAM_ERR_INVALID_LAYOUT:
        written = snprintf(b, n, "layout of node %llu needs a finite origin and a finite non-negative size", a);
        break;
    case PAM_ERR_UNKNOWN_NODE_KIND: written = snprintf(b, n, "unknown node kind %llu", a); break;
    case PAM_ERR_UNKNOWN_PROPERTY: written = snprintf(b, n, "unknown property %llu", a); break;
    case PAM_ERR_UNKNOWN_VALUE_TAG: written = snprintf(b, n, "unknown property value tag %llu", a); break;
    case PAM_ERR_UNKNOWN_PATCH_OPERATION: written = snprintf(b, n, "unknown patch operation %llu", a); break;
    case PAM_ERR_UNKNOWN_MUTATION: written = snprintf(b, n, "unknown mutation kind %llu", a); break;
    case PAM_ERR_DUPLICATE_NODE: written = snprintf(b, n, "duplicate node id %llu", a); break;
    case PAM_ERR_DUPLICATE_PROPERTY: written = snprintf(b, n, "duplicate property %llu", a); break;
    case PAM_ERR_DUPLICATE_PATCH_PROPERTY:
        written = snprintf(b, n, "duplicate patch property %llu for node %llu", c, a);
        break;
    case PAM_ERR_DUPLICATE_SIBLING_INDEX:
        written = snprintf(b, n, "duplicate child index %llu under parent %llu", c, a);
        break;
    case PAM_ERR_ZERO_NODE_ID: written = snprintf(b, n, "node id 0 is reserved"); break;
    case PAM_ERR_MISSING_ROOT: written = snprintf(b, n, "root node %llu does not exist", a); break;
    case PAM_ERR_ROOT_HAS_PARENT: written = snprintf(b, n, "root node cannot have a parent"); break;
    case PAM_ERR_MISSING_PARENT:
        written = snprintf(b, n, "node %llu references missing parent %llu", a, c);
        break;
    case PAM_ERR_CYCLE: written = snprintf(b, n, "cycle detected from node %llu", a); break;
    case PAM_ERR_DISCONNECTED: written = snprintf(b, n, "node %llu is disconnected from the root", a); break;
    case PAM_ERR_LIMIT_EXCEEDED: written = snprintf(b, n, "protocol limit exceeded: %s", e->limit); break;
    case PAM_ERR_INTEGER_OVERFLOW: written = snprintf(b, n, "integer does not fit protocol field"); break;
    case PAM_ERR_OUT_OF_MEMORY: written = snprintf(b, n, "out of memory"); break;
    }
    return written < 0 ? 0 : (size_t)written;
}

size_t pam_protocol_error_debug(const pam_protocol_error *e, char *b, size_t n) {
    unsigned long long a = (unsigned long long)e->a;
    unsigned long long c = (unsigned long long)e->b;
    int written = 0;
    switch (e->code) {
    case PAM_PROTOCOL_OK: written = snprintf(b, n, "Ok"); break;
    case PAM_ERR_INVALID_MAGIC: written = snprintf(b, n, "InvalidMagic"); break;
    case PAM_ERR_UNSUPPORTED_VERSION: written = snprintf(b, n, "UnsupportedVersion(%llu)", a); break;
    case PAM_ERR_UNEXPECTED_END: written = snprintf(b, n, "UnexpectedEnd"); break;
    case PAM_ERR_TRAILING_BYTES: written = snprintf(b, n, "TrailingBytes"); break;
    case PAM_ERR_INVALID_UTF8: written = snprintf(b, n, "InvalidUtf8"); break;
    case PAM_ERR_INVALID_BOOLEAN: written = snprintf(b, n, "InvalidBoolean"); break;
    case PAM_ERR_INVALID_FLOAT: written = snprintf(b, n, "InvalidFloat"); break;
    case PAM_ERR_INVALID_LAYOUT: written = snprintf(b, n, "InvalidLayout(%llu)", a); break;
    case PAM_ERR_UNKNOWN_NODE_KIND: written = snprintf(b, n, "UnknownNodeKind(%llu)", a); break;
    case PAM_ERR_UNKNOWN_PROPERTY: written = snprintf(b, n, "UnknownProperty(%llu)", a); break;
    case PAM_ERR_UNKNOWN_VALUE_TAG: written = snprintf(b, n, "UnknownValueTag(%llu)", a); break;
    case PAM_ERR_UNKNOWN_PATCH_OPERATION: written = snprintf(b, n, "UnknownPatchOperation(%llu)", a); break;
    case PAM_ERR_UNKNOWN_MUTATION: written = snprintf(b, n, "UnknownMutation(%llu)", a); break;
    case PAM_ERR_DUPLICATE_NODE: written = snprintf(b, n, "DuplicateNode(%llu)", a); break;
    case PAM_ERR_DUPLICATE_PROPERTY: written = snprintf(b, n, "DuplicateProperty(%llu)", a); break;
    case PAM_ERR_DUPLICATE_PATCH_PROPERTY:
        written = snprintf(b, n, "DuplicatePatchProperty { node: %llu, property: %llu }", a, c);
        break;
    case PAM_ERR_DUPLICATE_SIBLING_INDEX:
        written = snprintf(b, n, "DuplicateSiblingIndex { parent: %llu, index: %llu }", a, c);
        break;
    case PAM_ERR_ZERO_NODE_ID: written = snprintf(b, n, "ZeroNodeId"); break;
    case PAM_ERR_MISSING_ROOT: written = snprintf(b, n, "MissingRoot(%llu)", a); break;
    case PAM_ERR_ROOT_HAS_PARENT: written = snprintf(b, n, "RootHasParent"); break;
    case PAM_ERR_MISSING_PARENT:
        written = snprintf(b, n, "MissingParent { node: %llu, parent: %llu }", a, c);
        break;
    case PAM_ERR_CYCLE: written = snprintf(b, n, "Cycle(%llu)", a); break;
    case PAM_ERR_DISCONNECTED: written = snprintf(b, n, "Disconnected(%llu)", a); break;
    case PAM_ERR_LIMIT_EXCEEDED: written = snprintf(b, n, "LimitExceeded(\"%s\")", e->limit); break;
    case PAM_ERR_INTEGER_OVERFLOW: written = snprintf(b, n, "IntegerOverflow"); break;
    case PAM_ERR_OUT_OF_MEMORY: written = snprintf(b, n, "OutOfMemory"); break;
    }
    return written < 0 ? 0 : (size_t)written;
}

/* ---- bytes ---------------------------------------------------------------- */

bool pam_bytes_reserve(pam_bytes *bytes, size_t additional) {
    if (bytes->capacity - bytes->length >= additional) {
        return true;
    }
    if (additional > SIZE_MAX - bytes->length) {
        return false;
    }
    size_t needed = bytes->length + additional;
    size_t capacity = bytes->capacity < 64 ? 64 : bytes->capacity;
    while (capacity < needed) {
        capacity = capacity > SIZE_MAX / 2 ? needed : capacity * 2;
    }
    uint8_t *data = realloc(bytes->data, capacity);
    if (data == NULL) {
        return false;
    }
    bytes->data = data;
    bytes->capacity = capacity;
    return true;
}

void pam_bytes_free(pam_bytes *bytes) {
    free(bytes->data);
    bytes->data = NULL;
    bytes->length = 0;
    bytes->capacity = 0;
}

/* ---- arena ---------------------------------------------------------------- */

struct pam_arena_block {
    pam_arena_block *next;
    size_t size;
    size_t used;
    _Alignas(16) unsigned char data[];
};

#define PAM_ARENA_BLOCK (32u * 1024u)

void *pam_arena_alloc(pam_arena *arena, size_t size, size_t align) {
    if (size == 0) {
        size = 1;
    }
    pam_arena_block *block = arena->head;
    if (block != NULL) {
        size_t offset = (block->used + (align - 1)) & ~(align - 1);
        if (offset <= block->size && block->size - offset >= size) {
            block->used = offset + size;
            arena->used_bytes += size;
            return block->data + offset;
        }
    }
    size_t capacity = size + align > PAM_ARENA_BLOCK ? size + align : PAM_ARENA_BLOCK;
    pam_arena_block *fresh = malloc(sizeof(pam_arena_block) + capacity);
    if (fresh == NULL) {
        return NULL;
    }
    fresh->size = capacity;
    fresh->used = size;
    if (block != NULL && capacity > PAM_ARENA_BLOCK && block->size - block->used > PAM_ARENA_BLOCK / 4) {
        /* Big one-off allocation: keep filling the current block afterwards. */
        fresh->next = block->next;
        block->next = fresh;
    } else {
        fresh->next = block;
        arena->head = fresh;
    }
    arena->used_bytes += size;
    return fresh->data;
}

void pam_arena_free(pam_arena *arena) {
    pam_arena_block *block = arena->head;
    while (block != NULL) {
        pam_arena_block *next = block->next;
        free(block);
        block = next;
    }
    arena->head = NULL;
    arena->used_bytes = 0;
}

/* ---- hashing -------------------------------------------------------------- */

static uint32_t hash_u64(uint64_t x) {
    x ^= x >> 33;
    x *= 0xff51afd7ed558ccdULL;
    x ^= x >> 33;
    x *= 0xc4ceb9fe1a85ec53ULL;
    x ^= x >> 33;
    return (uint32_t)x;
}

/* A set of (u64, u64) pairs with a fixed power-of-two capacity. */
typedef struct pair_set {
    uint64_t *keys; /* 2 per slot */
    uint8_t *used;
    uint32_t capacity;
    uint32_t count;
} pair_set;

static bool pair_set_init(pair_set *set, size_t expected) {
    uint32_t capacity = 16;
    while (capacity < expected * 2 + 1 && capacity < (1u << 30)) {
        capacity <<= 1;
    }
    set->keys = malloc(sizeof(uint64_t) * 2 * capacity);
    set->used = calloc(capacity, 1);
    set->capacity = capacity;
    set->count = 0;
    if (set->keys == NULL || set->used == NULL) {
        free(set->keys);
        free(set->used);
        set->keys = NULL;
        set->used = NULL;
        return false;
    }
    return true;
}

static void pair_set_free(pair_set *set) {
    free(set->keys);
    free(set->used);
    set->keys = NULL;
    set->used = NULL;
}

static bool pair_set_grow(pair_set *set) {
    pair_set bigger;
    if (!pair_set_init(&bigger, (size_t)set->capacity)) {
        return false;
    }
    for (uint32_t i = 0; i < set->capacity; i++) {
        if (set->used[i]) {
            uint64_t a = set->keys[2 * i];
            uint64_t b = set->keys[2 * i + 1];
            uint32_t mask = bigger.capacity - 1;
            uint32_t slot = (hash_u64(a) ^ hash_u64(b * 0x9e3779b97f4a7c15ULL)) & mask;
            while (bigger.used[slot]) {
                slot = (slot + 1) & mask;
            }
            bigger.used[slot] = 1;
            bigger.keys[2 * slot] = a;
            bigger.keys[2 * slot + 1] = b;
            bigger.count++;
        }
    }
    pair_set_free(set);
    *set = bigger;
    return true;
}

/* 1 inserted, 0 already present, -1 out of memory. */
static int pair_set_insert(pair_set *set, uint64_t a, uint64_t b) {
    if ((set->count + 1) * 2 > set->capacity && !pair_set_grow(set)) {
        return -1;
    }
    uint32_t mask = set->capacity - 1;
    uint32_t slot = (hash_u64(a) ^ hash_u64(b * 0x9e3779b97f4a7c15ULL)) & mask;
    while (set->used[slot]) {
        if (set->keys[2 * slot] == a && set->keys[2 * slot + 1] == b) {
            return 0;
        }
        slot = (slot + 1) & mask;
    }
    set->used[slot] = 1;
    set->keys[2 * slot] = a;
    set->keys[2 * slot + 1] = b;
    set->count++;
    return 1;
}

/* ---- reader --------------------------------------------------------------- */

typedef struct reader {
    const uint8_t *bytes;
    size_t length;
    size_t offset;
} reader;

static bool read_bytes(reader *r, size_t length, const uint8_t **out, pam_protocol_error *error) {
    if (length > SIZE_MAX - r->offset) {
        return fail(error, PAM_ERR_INTEGER_OVERFLOW, 0, 0);
    }
    if (r->offset + length > r->length) {
        return fail(error, PAM_ERR_UNEXPECTED_END, 0, 0);
    }
    *out = r->bytes + r->offset;
    r->offset += length;
    return true;
}

static bool read_u8(reader *r, uint8_t *out, pam_protocol_error *error) {
    const uint8_t *p;
    if (!read_bytes(r, 1, &p, error)) {
        return false;
    }
    *out = p[0];
    return true;
}

static bool read_u16(reader *r, uint16_t *out, pam_protocol_error *error) {
    const uint8_t *p;
    if (!read_bytes(r, 2, &p, error)) {
        return false;
    }
    *out = (uint16_t)(p[0] | (p[1] << 8));
    return true;
}

static bool read_u32(reader *r, uint32_t *out, pam_protocol_error *error) {
    const uint8_t *p;
    if (!read_bytes(r, 4, &p, error)) {
        return false;
    }
    *out = (uint32_t)p[0] | ((uint32_t)p[1] << 8) | ((uint32_t)p[2] << 16) | ((uint32_t)p[3] << 24);
    return true;
}

static bool read_u64(reader *r, uint64_t *out, pam_protocol_error *error) {
    const uint8_t *p;
    if (!read_bytes(r, 8, &p, error)) {
        return false;
    }
    uint64_t value = 0;
    for (int i = 7; i >= 0; i--) {
        value = (value << 8) | p[i];
    }
    *out = value;
    return true;
}

static bool read_f32(reader *r, float *out, pam_protocol_error *error) {
    uint32_t bits;
    if (!read_u32(r, &bits, error)) {
        return false;
    }
    memcpy(out, &bits, sizeof(bits));
    return true;
}

static bool read_f64(reader *r, double *out, pam_protocol_error *error) {
    uint64_t bits;
    if (!read_u64(r, &bits, error)) {
        return false;
    }
    memcpy(out, &bits, sizeof(bits));
    return true;
}

static bool read_sized(reader *r, const uint8_t **out, uint32_t *length, pam_protocol_error *error) {
    if (!read_u32(r, length, error)) {
        return false;
    }
    if (*length > PAM_MAX_VALUE_BYTES) {
        return fail_limit(error, "property bytes");
    }
    return read_bytes(r, *length, out, error);
}

static bool read_finish(const reader *r, pam_protocol_error *error) {
    if (r->offset != r->length) {
        return fail(error, PAM_ERR_TRAILING_BYTES, 0, 0);
    }
    return true;
}

/* Same acceptance as Rust's `str::from_utf8`. */
static bool utf8_valid(const uint8_t *s, size_t n) {
    size_t i = 0;
    while (i < n) {
        uint8_t c = s[i];
        if (c < 0x80) {
            i++;
            continue;
        }
        size_t need;
        uint8_t lo = 0x80, hi = 0xBF;
        if (c >= 0xC2 && c <= 0xDF) {
            need = 1;
        } else if (c == 0xE0) {
            need = 2;
            lo = 0xA0;
        } else if ((c >= 0xE1 && c <= 0xEC) || c == 0xEE || c == 0xEF) {
            need = 2;
        } else if (c == 0xED) {
            need = 2;
            hi = 0x9F;
        } else if (c == 0xF0) {
            need = 3;
            lo = 0x90;
        } else if (c >= 0xF1 && c <= 0xF3) {
            need = 3;
        } else if (c == 0xF4) {
            need = 3;
            hi = 0x8F;
        } else {
            return false;
        }
        if (n - i - 1 < need) {
            return false;
        }
        if (s[i + 1] < lo || s[i + 1] > hi) {
            return false;
        }
        for (size_t k = 2; k <= need; k++) {
            if ((s[i + k] & 0xC0) != 0x80) {
                return false;
            }
        }
        i += need + 1;
    }
    return true;
}

/* ---- values and nodes ----------------------------------------------------- */

bool pam_node_kind_is_known(uint32_t kind) {
    return kind >= 1 && kind <= PAM_NODE_KIND_LIMIT;
}

bool pam_prop_key_is_known(uint32_t key) {
#if PAM_ENGINE_DESKTOP
    if (key >= PAM_DESKTOP_BASE && key <= PAM_DESKTOP_PROPERTY_CEILING) {
        return true;
    }
#endif
    return (key >= 1 && key <= PAM_CORE_PROPERTY_LIMIT) || (key >= PAM_EXTENSION_BASE && key <= PAM_EXTENSION_LIMIT);
}

bool pam_value_equal(const pam_value *left, const pam_value *right) {
    if (left->tag != right->tag) {
        return false;
    }
    switch (left->tag) {
    case PAM_VALUE_STRING:
    case PAM_VALUE_BYTES:
        return left->length == right->length &&
               (left->length == 0 || memcmp(left->u.bytes, right->u.bytes, left->length) == 0);
    case PAM_VALUE_INTEGER: return left->u.integer == right->u.integer;
    case PAM_VALUE_FLOAT: return left->u.number == right->u.number;
    case PAM_VALUE_BOOLEAN: return left->boolean == right->boolean;
    default: return false;
    }
}

bool pam_value_as_number(const pam_value *value, float *out) {
    if (value == NULL) {
        return false;
    }
    if (value->tag == PAM_VALUE_INTEGER) {
        *out = (float)value->u.integer;
        return true;
    }
    if (value->tag == PAM_VALUE_FLOAT) {
        *out = (float)value->u.number;
        return true;
    }
    return false;
}

static bool value_has_payload(const pam_value *value) {
    return value->tag == PAM_VALUE_STRING || value->tag == PAM_VALUE_BYTES;
}

bool pam_value_clone_owned(pam_value *out, const pam_value *value) {
    *out = *value;
    out->owned = 0;
    if (value_has_payload(value) && value->length > 0) {
        uint8_t *copy = malloc(value->length);
        if (copy == NULL) {
            return false;
        }
        memcpy(copy, value->u.bytes, value->length);
        out->u.bytes = copy;
        out->owned = 1;
    }
    return true;
}

void pam_value_release(pam_value *value) {
    if (value->owned) {
        free((void *)value->u.bytes);
        value->owned = 0;
        value->u.bytes = NULL;
        value->length = 0;
    }
}

static bool value_copy_arena(pam_arena *arena, pam_value *out, const pam_value *value) {
    *out = *value;
    out->owned = 0;
    if (value_has_payload(value) && value->length > 0) {
        uint8_t *copy = pam_arena_alloc(arena, value->length, 1);
        if (copy == NULL) {
            return false;
        }
        memcpy(copy, value->u.bytes, value->length);
        out->u.bytes = copy;
    }
    return true;
}

static size_t property_position(const pam_node *node, uint16_t key, bool *found) {
    size_t low = 0, high = node->property_count;
    while (low < high) {
        size_t mid = low + (high - low) / 2;
        uint16_t probe = node->properties[mid].key;
        if (probe == key) {
            *found = true;
            return mid;
        }
        if (probe < key) {
            low = mid + 1;
        } else {
            high = mid;
        }
    }
    *found = false;
    return low;
}

const pam_value *pam_node_get(const pam_node *node, uint16_t key) {
    bool found;
    size_t position = property_position(node, key, &found);
    return found ? &node->properties[position].value : NULL;
}

bool pam_node_put(pam_node *node, uint16_t key, const pam_value *value, pam_value *previous, bool *had_previous) {
    bool found;
    size_t position = property_position(node, key, &found);
    *had_previous = found;
    if (value == NULL) {
        if (found) {
            *previous = node->properties[position].value;
            memmove(&node->properties[position], &node->properties[position + 1],
                    sizeof(pam_property) * (node->property_count - position - 1));
            node->property_count--;
        }
        return true;
    }
    pam_value copy;
    if (!pam_value_clone_owned(&copy, value)) {
        return false;
    }
    if (found) {
        *previous = node->properties[position].value;
        node->properties[position].value = copy;
        return true;
    }
    if (!node->owned_properties || node->property_count == node->property_capacity) {
        size_t capacity = (size_t)node->property_count + 1;
        if (capacity < 8) {
            capacity = 8;
        } else if (node->owned_properties) {
            capacity = (size_t)node->property_capacity * 2;
        }
        if (capacity > UINT16_MAX) {
            capacity = UINT16_MAX;
        }
        if (capacity <= node->property_count) {
            pam_value_release(&copy);
            return false;
        }
        pam_property *properties;
        if (node->owned_properties) {
            properties = realloc(node->properties, sizeof(pam_property) * capacity);
        } else {
            properties = malloc(sizeof(pam_property) * capacity);
            if (properties != NULL && node->property_count > 0) {
                memcpy(properties, node->properties, sizeof(pam_property) * node->property_count);
            }
        }
        if (properties == NULL) {
            pam_value_release(&copy);
            return false;
        }
        node->properties = properties;
        node->property_capacity = (uint16_t)capacity;
        node->owned_properties = 1;
    }
    memmove(&node->properties[position + 1], &node->properties[position],
            sizeof(pam_property) * (node->property_count - position));
    node->properties[position].key = key;
    node->properties[position].value = copy;
    node->property_count++;
    return true;
}

static void node_release(pam_node *node) {
    for (uint16_t i = 0; i < node->property_count; i++) {
        pam_value_release(&node->properties[i].value);
    }
    if (node->owned_properties) {
        free(node->properties);
    }
    node->properties = NULL;
    node->property_count = 0;
    node->property_capacity = 0;
    node->owned_properties = 0;
}

static bool decode_value(reader *r, pam_value *value, pam_protocol_error *error) {
    uint8_t tag;
    if (!read_u8(r, &tag, error)) {
        return false;
    }
    memset(value, 0, sizeof(*value));
    value->tag = tag;
    switch (tag) {
    case PAM_VALUE_STRING: {
        const uint8_t *bytes;
        uint32_t length;
        if (!read_sized(r, &bytes, &length, error)) {
            return false;
        }
        if (!utf8_valid(bytes, length)) {
            return fail(error, PAM_ERR_INVALID_UTF8, 0, 0);
        }
        value->u.bytes = bytes;
        value->length = length;
        return true;
    }
    case PAM_VALUE_INTEGER: {
        uint64_t bits;
        if (!read_u64(r, &bits, error)) {
            return false;
        }
        value->u.integer = (int64_t)bits;
        return true;
    }
    case PAM_VALUE_FLOAT: {
        double number;
        if (!read_f64(r, &number, error)) {
            return false;
        }
        if (!(number - number == 0.0)) {
            return fail(error, PAM_ERR_INVALID_FLOAT, 0, 0);
        }
        value->u.number = number;
        return true;
    }
    case PAM_VALUE_BOOLEAN: {
        uint8_t flag;
        if (!read_u8(r, &flag, error)) {
            return false;
        }
        if (flag > 1) {
            return fail(error, PAM_ERR_INVALID_BOOLEAN, 0, 0);
        }
        value->boolean = flag;
        return true;
    }
    case PAM_VALUE_BYTES: {
        const uint8_t *bytes;
        uint32_t length;
        if (!read_sized(r, &bytes, &length, error)) {
            return false;
        }
        value->u.bytes = bytes;
        value->length = length;
        return true;
    }
    default: return fail(error, PAM_ERR_UNKNOWN_VALUE_TAG, tag, 0);
    }
}

/* Decodes a node whose properties and payloads are copied into `arena`. */
static bool decode_node(reader *r, pam_arena *arena, pam_node *node, pam_protocol_error *error) {
    uint8_t kind;
    uint16_t count;
    memset(node, 0, sizeof(*node));
    if (!read_u64(r, &node->id, error) || !read_u64(r, &node->parent, error) ||
        !read_u32(r, &node->index, error) || !read_u8(r, &kind, error)) {
        return false;
    }
    if (!pam_node_kind_is_known(kind)) {
        return fail(error, PAM_ERR_UNKNOWN_NODE_KIND, kind, 0);
    }
    node->kind = kind;
    if (!read_u16(r, &count, error)) {
        return false;
    }
    if (count > PAM_MAX_PROPERTIES_PER_NODE) {
        return fail_limit(error, "properties per node");
    }
    if (count > 0) {
        node->properties = pam_arena_alloc(arena, sizeof(pam_property) * count, _Alignof(pam_property));
        if (node->properties == NULL) {
            return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
        }
        node->property_capacity = count;
    }
    for (uint16_t i = 0; i < count; i++) {
        uint16_t key;
        pam_value value;
        if (!read_u16(r, &key, error)) {
            return false;
        }
        if (!pam_prop_key_is_known(key)) {
            return fail(error, PAM_ERR_UNKNOWN_PROPERTY, key, 0);
        }
        if (!decode_value(r, &value, error)) {
            return false;
        }
        bool found;
        size_t position = property_position(node, key, &found);
        if (found) {
            return fail(error, PAM_ERR_DUPLICATE_PROPERTY, key, 0);
        }
        pam_value stored;
        if (!value_copy_arena(arena, &stored, &value)) {
            return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
        }
        memmove(&node->properties[position + 1], &node->properties[position],
                sizeof(pam_property) * (node->property_count - position));
        node->properties[position].key = key;
        node->properties[position].value = stored;
        node->property_count++;
    }
    return true;
}

static bool validate_node(const pam_node *node, pam_protocol_error *error) {
    if (node->property_count > PAM_MAX_PROPERTIES_PER_NODE) {
        return fail_limit(error, "properties per node");
    }
    for (uint16_t i = 0; i < node->property_count; i++) {
        const pam_value *value = &node->properties[i].value;
        if (value_has_payload(value) && value->length > PAM_MAX_VALUE_BYTES) {
            return fail_limit(error, "property bytes");
        }
    }
    return true;
}

/* ---- writer --------------------------------------------------------------- */

typedef struct writer {
    pam_bytes *bytes;
    bool failed;
} writer;

static void put(writer *w, const void *data, size_t length) {
    if (w->failed) {
        return;
    }
    if (!pam_bytes_reserve(w->bytes, length)) {
        w->failed = true;
        return;
    }
    memcpy(w->bytes->data + w->bytes->length, data, length);
    w->bytes->length += length;
}

static void put_u8(writer *w, uint8_t value) {
    put(w, &value, 1);
}

static void put_u16(writer *w, uint16_t value) {
    uint8_t b[2] = {(uint8_t)value, (uint8_t)(value >> 8)};
    put(w, b, 2);
}

static void put_u32(writer *w, uint32_t value) {
    uint8_t b[4] = {(uint8_t)value, (uint8_t)(value >> 8), (uint8_t)(value >> 16), (uint8_t)(value >> 24)};
    put(w, b, 4);
}

static void put_u64(writer *w, uint64_t value) {
    uint8_t b[8];
    for (int i = 0; i < 8; i++) {
        b[i] = (uint8_t)(value >> (8 * i));
    }
    put(w, b, 8);
}

static void put_f32(writer *w, float value) {
    uint32_t bits;
    memcpy(&bits, &value, sizeof(bits));
    put_u32(w, bits);
}

static void put_f64(writer *w, double value) {
    uint64_t bits;
    memcpy(&bits, &value, sizeof(bits));
    put_u64(w, bits);
}

static bool encode_value(writer *w, const pam_value *value, pam_protocol_error *error) {
    switch (value->tag) {
    case PAM_VALUE_STRING:
    case PAM_VALUE_BYTES:
        if (value->length > PAM_MAX_VALUE_BYTES) {
            return fail_limit(error, "property bytes");
        }
        put_u8(w, value->tag);
        put_u32(w, value->length);
        if (value->length > 0) {
            put(w, value->u.bytes, value->length);
        }
        return true;
    case PAM_VALUE_INTEGER:
        put_u8(w, 2);
        put_u64(w, (uint64_t)value->u.integer);
        return true;
    case PAM_VALUE_FLOAT:
        if (!(value->u.number - value->u.number == 0.0)) {
            return fail(error, PAM_ERR_INVALID_FLOAT, 0, 0);
        }
        put_u8(w, 3);
        put_f64(w, value->u.number);
        return true;
    case PAM_VALUE_BOOLEAN:
        put_u8(w, 4);
        put_u8(w, value->boolean ? 1 : 0);
        return true;
    default: return fail(error, PAM_ERR_UNKNOWN_VALUE_TAG, value->tag, 0);
    }
}

static bool encode_node(writer *w, const pam_node *node, pam_protocol_error *error) {
    if (!validate_node(node, error)) {
        return false;
    }
    put_u64(w, node->id);
    put_u64(w, node->parent);
    put_u32(w, node->index);
    put_u8(w, node->kind);
    put_u16(w, node->property_count);
    for (uint16_t i = 0; i < node->property_count; i++) {
        put_u16(w, node->properties[i].key);
        if (!encode_value(w, &node->properties[i].value, error)) {
            return false;
        }
    }
    return true;
}

static bool writer_finish(writer *w, pam_protocol_error *error) {
    if (w->failed) {
        return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
    }
    if (w->bytes->length > PAM_MAX_FRAME_BYTES) {
        w->bytes->length = 0;
        return fail_limit(error, "frame bytes");
    }
    return ok(error);
}

/* ---- trees ---------------------------------------------------------------- */

void pam_tree_init(pam_tree *tree) {
    memset(tree, 0, sizeof(*tree));
    tree->sorted = true;
}

void pam_tree_free(pam_tree *tree) {
    for (uint32_t i = 0; i < tree->count; i++) {
        node_release(&tree->nodes[i]);
    }
    free(tree->nodes);
    free(tree->index_slots);
    pam_arena_free(&tree->arena);
    pam_tree_init(tree);
}

static bool index_rebuild(pam_tree *tree, uint32_t minimum) {
    uint32_t capacity = 16;
    while (capacity < (uint64_t)minimum * 2 + 2 && capacity < (1u << 30)) {
        capacity <<= 1;
    }
    uint32_t *slots = calloc(capacity, sizeof(uint32_t));
    if (slots == NULL) {
        return false;
    }
    free(tree->index_slots);
    tree->index_slots = slots;
    tree->index_capacity = capacity;
    uint32_t mask = capacity - 1;
    for (uint32_t i = 0; i < tree->count; i++) {
        uint32_t slot = hash_u64(tree->nodes[i].id) & mask;
        while (slots[slot] != 0) {
            slot = (slot + 1) & mask;
        }
        slots[slot] = i + 1;
    }
    return true;
}

static uint32_t index_find_slot(const pam_tree *tree, uint64_t id, bool *found) {
    uint32_t mask = tree->index_capacity - 1;
    uint32_t slot = hash_u64(id) & mask;
    while (tree->index_slots[slot] != 0) {
        if (tree->nodes[tree->index_slots[slot] - 1].id == id) {
            *found = true;
            return slot;
        }
        slot = (slot + 1) & mask;
    }
    *found = false;
    return slot;
}

pam_node *pam_tree_get(const pam_tree *tree, uint64_t id) {
    if (tree->index_capacity == 0) {
        return NULL;
    }
    bool found;
    uint32_t slot = index_find_slot(tree, id, &found);
    return found ? &tree->nodes[tree->index_slots[slot] - 1] : NULL;
}

static bool tree_reserve(pam_tree *tree, uint32_t additional) {
    uint64_t needed = (uint64_t)tree->count + additional;
    if (needed > UINT32_MAX / 4) {
        return false;
    }
    if (needed > tree->capacity) {
        uint32_t capacity = tree->capacity < 16 ? 16 : tree->capacity;
        while (capacity < needed) {
            capacity *= 2;
        }
        pam_node *nodes = realloc(tree->nodes, sizeof(pam_node) * capacity);
        if (nodes == NULL) {
            return false;
        }
        tree->nodes = nodes;
        tree->capacity = capacity;
    }
    if ((uint64_t)needed * 2 + 2 > tree->index_capacity) {
        return index_rebuild(tree, (uint32_t)(needed * 2));
    }
    return true;
}

/* Appends `node` (already owning its storage) and indexes it. */
static bool tree_append(pam_tree *tree, const pam_node *node, pam_protocol_error *error) {
    if (!tree_reserve(tree, 1)) {
        return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
    }
    bool found;
    uint32_t slot = index_find_slot(tree, node->id, &found);
    if (found) {
        return fail(error, PAM_ERR_DUPLICATE_NODE, node->id, 0);
    }
    if (tree->count > 0 && tree->nodes[tree->count - 1].id > node->id) {
        tree->sorted = false;
    }
    tree->nodes[tree->count] = *node;
    tree->count++;
    tree->index_slots[slot] = tree->count;
    return true;
}

static bool node_copy_arena(pam_arena *arena, pam_node *out, const pam_node *node) {
    *out = *node;
    out->owned_properties = 0;
    out->properties = NULL;
    out->property_capacity = node->property_count;
    if (node->property_count == 0) {
        return true;
    }
    out->properties = pam_arena_alloc(arena, sizeof(pam_property) * node->property_count, _Alignof(pam_property));
    if (out->properties == NULL) {
        return false;
    }
    for (uint16_t i = 0; i < node->property_count; i++) {
        out->properties[i].key = node->properties[i].key;
        if (!value_copy_arena(arena, &out->properties[i].value, &node->properties[i].value)) {
            return false;
        }
    }
    return true;
}

bool pam_tree_insert(pam_tree *tree, const pam_node *node, pam_protocol_error *error) {
    if (pam_tree_get(tree, node->id) != NULL) {
        return fail(error, PAM_ERR_DUPLICATE_NODE, node->id, 0);
    }
    pam_node copy;
    if (!node_copy_arena(&tree->arena, &copy, node)) {
        return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
    }
    return tree_append(tree, &copy, error);
}

bool pam_tree_remove(pam_tree *tree, uint64_t id) {
    if (tree->index_capacity == 0) {
        return false;
    }
    bool found;
    uint32_t slot = index_find_slot(tree, id, &found);
    if (!found) {
        return false;
    }
    uint32_t position = tree->index_slots[slot] - 1;
    node_release(&tree->nodes[position]);
    /* Backward-shift deletion keeps every probe chain intact. */
    uint32_t mask = tree->index_capacity - 1;
    uint32_t hole = slot;
    uint32_t next = (hole + 1) & mask;
    tree->index_slots[hole] = 0;
    while (tree->index_slots[next] != 0) {
        uint32_t home = hash_u64(tree->nodes[tree->index_slots[next] - 1].id) & mask;
        bool movable = hole <= next ? (home <= hole || home > next) : (home <= hole && home > next);
        if (movable) {
            tree->index_slots[hole] = tree->index_slots[next];
            tree->index_slots[next] = 0;
            hole = next;
        }
        next = (next + 1) & mask;
    }
    uint32_t last = tree->count - 1;
    if (position != last) {
        tree->nodes[position] = tree->nodes[last];
        bool moved_found;
        uint32_t moved = index_find_slot(tree, tree->nodes[position].id, &moved_found);
        tree->index_slots[moved] = position + 1;
        tree->sorted = false;
    }
    tree->count--;
    return true;
}

static int compare_node_id(const void *left, const void *right) {
    uint64_t a = ((const pam_node *)left)->id;
    uint64_t b = ((const pam_node *)right)->id;
    return a < b ? -1 : a > b ? 1 : 0;
}

bool pam_tree_finish(pam_tree *tree) {
    if (!tree->sorted) {
        qsort(tree->nodes, tree->count, sizeof(pam_node), compare_node_id);
        tree->sorted = true;
        return index_rebuild(tree, tree->count);
    }
    if (tree->index_capacity == 0) {
        return index_rebuild(tree, tree->count);
    }
    return true;
}

bool pam_tree_clone(pam_tree *tree, const pam_tree *source) {
    pam_tree_init(tree);
    tree->root = source->root;
    if (source->count == 0) {
        return true;
    }
    if (!tree_reserve(tree, source->count)) {
        return false;
    }
    for (uint32_t i = 0; i < source->count; i++) {
        pam_node copy;
        if (!node_copy_arena(&tree->arena, &copy, &source->nodes[i]) || !tree_append(tree, &copy, NULL)) {
            pam_tree_free(tree);
            return false;
        }
    }
    tree->sorted = source->sorted;
    return true;
}

bool pam_tree_decode(pam_tree *tree, const uint8_t *frame, size_t length, pam_protocol_error *error) {
    pam_tree_init(tree);
    if (length > PAM_MAX_FRAME_BYTES) {
        return fail_limit(error, "frame bytes");
    }
    reader r = {frame, length, 0};
    const uint8_t *magic;
    uint16_t version;
    uint32_t count;
    if (!read_bytes(&r, 4, &magic, error)) {
        return false;
    }
    if (memcmp(magic, PAM_TREE_MAGIC, 4) != 0) {
        return fail(error, PAM_ERR_INVALID_MAGIC, 0, 0);
    }
    if (!read_u16(&r, &version, error)) {
        return false;
    }
    if (version != PAM_PROTOCOL_VERSION) {
        return fail(error, PAM_ERR_UNSUPPORTED_VERSION, version, 0);
    }
    if (!read_u64(&r, &tree->root, error) || !read_u32(&r, &count, error)) {
        return false;
    }
    if (count == 0 || count > PAM_MAX_NODES) {
        return fail_limit(error, "node count");
    }
    /* A node takes at least 23 bytes: never trust the count for memory. */
    size_t plausible = (length - r.offset) / 23 + 1;
    if (!tree_reserve(tree, (uint32_t)(count < plausible ? count : plausible))) {
        return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
    }
    for (uint32_t i = 0; i < count; i++) {
        pam_node node;
        if (!decode_node(&r, &tree->arena, &node, error)) {
            pam_tree_free(tree);
            return false;
        }
        if (node.id == 0) {
            pam_tree_free(tree);
            return fail(error, PAM_ERR_ZERO_NODE_ID, 0, 0);
        }
        if (!tree_append(tree, &node, error)) {
            pam_tree_free(tree);
            return false;
        }
    }
    if (!read_finish(&r, error)) {
        pam_tree_free(tree);
        return false;
    }
    if (!pam_tree_finish(tree)) {
        pam_tree_free(tree);
        return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
    }
    if (!pam_tree_validate(tree, error)) {
        pam_tree_free(tree);
        return false;
    }
    return true;
}

bool pam_tree_validate(const pam_tree *tree, pam_protocol_error *error) {
    if (tree->count == 0 || tree->count > PAM_MAX_NODES) {
        return fail_limit(error, "node count");
    }
    const pam_node *root = pam_tree_get(tree, tree->root);
    if (root == NULL) {
        return fail(error, PAM_ERR_MISSING_ROOT, tree->root, 0);
    }
    if (root->parent != 0) {
        return fail(error, PAM_ERR_ROOT_HAS_PARENT, 0, 0);
    }
    /* Visit order is id order, as in the Rust BTreeMap. */
    uint32_t *order = malloc(sizeof(uint32_t) * tree->count);
    uint8_t *visits = calloc(tree->count, 1);
    uint32_t *depths = malloc(sizeof(uint32_t) * tree->count);
    uint32_t *path = malloc(sizeof(uint32_t) * tree->count);
    pair_set siblings = {0};
    bool result = false;
    if (order == NULL || visits == NULL || depths == NULL || path == NULL || !pair_set_init(&siblings, tree->count)) {
        fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
        goto done;
    }
    for (uint32_t i = 0; i < tree->count; i++) {
        order[i] = i;
    }
    if (!tree->sorted) {
        /* Insertion into a sorted position list (only debug paths are unsorted). */
        for (uint32_t i = 1; i < tree->count; i++) {
            uint32_t value = order[i];
            uint32_t j = i;
            while (j > 0 && tree->nodes[order[j - 1]].id > tree->nodes[value].id) {
                order[j] = order[j - 1];
                j--;
            }
            order[j] = value;
        }
    }
    for (uint32_t k = 0; k < tree->count; k++) {
        const pam_node *node = &tree->nodes[order[k]];
        if (!validate_node(node, error)) {
            goto done;
        }
        if (node->id != tree->root) {
            if (node->parent == 0 || pam_tree_get(tree, node->parent) == NULL) {
                fail(error, PAM_ERR_MISSING_PARENT, node->id, node->parent);
                goto done;
            }
            int inserted = pair_set_insert(&siblings, node->parent, node->index);
            if (inserted < 0) {
                fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
                goto done;
            }
            if (inserted == 0) {
                fail(error, PAM_ERR_DUPLICATE_SIBLING_INDEX, node->parent, node->index);
                goto done;
            }
        }
    }
    enum { VISIT_NONE = 0, VISIT_VISITING = 1, VISIT_VALID = 2 };
    uint32_t root_position = (uint32_t)(root - tree->nodes);
    visits[root_position] = VISIT_VALID;
    depths[root_position] = 0;
    for (uint32_t k = 0; k < tree->count; k++) {
        uint32_t start = order[k];
        if (visits[start] == VISIT_VALID) {
            continue;
        }
        uint64_t start_id = tree->nodes[start].id;
        uint64_t cursor = start_id;
        uint32_t path_length = 0;
        uint32_t cursor_position;
        for (;;) {
            const pam_node *node = pam_tree_get(tree, cursor);
            if (node == NULL) {
                fail(error, PAM_ERR_DISCONNECTED, start_id, 0);
                goto done;
            }
            cursor_position = (uint32_t)(node - tree->nodes);
            if (visits[cursor_position] == VISIT_VALID) {
                break;
            }
            if (visits[cursor_position] == VISIT_VISITING) {
                fail(error, PAM_ERR_CYCLE, start_id, 0);
                goto done;
            }
            visits[cursor_position] = VISIT_VISITING;
            path[path_length++] = cursor_position;
            cursor = node->parent;
        }
        size_t depth = depths[cursor_position];
        while (path_length > 0) {
            uint32_t position = path[--path_length];
            depth++;
            if (depth > PAM_MAX_TREE_DEPTH) {
                fail_limit(error, "tree depth");
                goto done;
            }
            visits[position] = VISIT_VALID;
            depths[position] = (uint32_t)depth;
        }
    }
    result = ok(error);
done:
    free(order);
    free(visits);
    free(depths);
    free(path);
    pair_set_free(&siblings);
    return result;
}

bool pam_tree_encode(const pam_tree *tree, pam_bytes *output, pam_protocol_error *error) {
    if (!pam_tree_validate(tree, error)) {
        return false;
    }
    output->length = 0;
    writer w = {output, false};
    put(&w, PAM_TREE_MAGIC, 4);
    put_u16(&w, PAM_PROTOCOL_VERSION);
    put_u64(&w, tree->root);
    put_u32(&w, tree->count);
    for (uint32_t i = 0; i < tree->count; i++) {
        if (!encode_node(&w, &tree->nodes[i], error)) {
            return false;
        }
    }
    return writer_finish(&w, error);
}

/* ---- patches -------------------------------------------------------------- */

void pam_patch_init(pam_patch *patch) {
    memset(patch, 0, sizeof(*patch));
}

void pam_patch_free(pam_patch *patch) {
    free(patch->operations);
    pam_arena_free(&patch->arena);
    pam_patch_init(patch);
}

static bool patch_push(pam_patch *patch, pam_protocol_error *error) {
    if (patch->count == patch->capacity) {
        size_t capacity = patch->capacity < 16 ? 16 : patch->capacity * 2;
        pam_patch_operation *operations = realloc(patch->operations, sizeof(pam_patch_operation) * capacity);
        if (operations == NULL) {
            return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
        }
        patch->operations = operations;
        patch->capacity = capacity;
    }
    memset(&patch->operations[patch->count], 0, sizeof(pam_patch_operation));
    patch->count++;
    return true;
}

static bool positive_id(reader *r, uint64_t *id, pam_protocol_error *error) {
    if (!read_u64(r, id, error)) {
        return false;
    }
    return *id != 0 || fail(error, PAM_ERR_ZERO_NODE_ID, 0, 0);
}

static bool patch_decode_body(pam_patch *patch, reader *r, pam_protocol_error *error) {
    const uint8_t *magic;
    uint16_t version;
    uint32_t count;
    if (!read_bytes(r, 4, &magic, error)) {
        return false;
    }
    if (memcmp(magic, PAM_PATCH_MAGIC, 4) != 0) {
        return fail(error, PAM_ERR_INVALID_MAGIC, 0, 0);
    }
    if (!read_u16(r, &version, error)) {
        return false;
    }
    if (version != PAM_PROTOCOL_VERSION) {
        return fail(error, PAM_ERR_UNSUPPORTED_VERSION, version, 0);
    }
    if (!read_u32(r, &count, error)) {
        return false;
    }
    if (count > PAM_MAX_NODES * PAM_MAX_PROPERTIES_PER_NODE) {
        return fail_limit(error, "patch operation count");
    }
    pair_set seen;
    if (!pair_set_init(&seen, 16)) {
        return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
    }
    bool result = false;
    for (uint32_t i = 0; i < count; i++) {
        uint8_t kind;
        if (!read_u8(r, &kind, error) || !patch_push(patch, error)) {
            goto done;
        }
        pam_patch_operation *op = &patch->operations[patch->count - 1];
        op->kind = kind;
        switch (kind) {
        case PAM_PATCH_CREATE:
            if (!decode_node(r, &patch->arena, &op->node, error)) {
                goto done;
            }
            if (op->node.id == 0) {
                fail(error, PAM_ERR_ZERO_NODE_ID, 0, 0);
                goto done;
            }
            op->id = op->node.id;
            break;
        case PAM_PATCH_REMOVE:
        case PAM_PATCH_SET_ROOT:
            if (!positive_id(r, &op->id, error)) {
                goto done;
            }
            break;
        case PAM_PATCH_UPDATE: {
            uint8_t tag;
            if (!positive_id(r, &op->id, error) || !read_u16(r, &op->key, error)) {
                goto done;
            }
            if (!pam_prop_key_is_known(op->key)) {
                fail(error, PAM_ERR_UNKNOWN_PROPERTY, op->key, 0);
                goto done;
            }
            int inserted = pair_set_insert(&seen, op->id, op->key);
            if (inserted <= 0) {
                if (inserted < 0) {
                    fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
                } else {
                    fail(error, PAM_ERR_DUPLICATE_PATCH_PROPERTY, op->id, op->key);
                }
                goto done;
            }
            if (!read_u8(r, &tag, error)) {
                goto done;
            }
            if (tag == 1) {
                pam_value value;
                if (!decode_value(r, &value, error)) {
                    goto done;
                }
                if (!value_copy_arena(&patch->arena, &op->value, &value)) {
                    fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
                    goto done;
                }
                op->has_value = 1;
            } else if (tag != 2) {
                fail(error, PAM_ERR_UNKNOWN_VALUE_TAG, tag, 0);
                goto done;
            }
            break;
        }
        case PAM_PATCH_MOVE:
            if (!positive_id(r, &op->id, error) || !read_u64(r, &op->parent, error) ||
                !read_u32(r, &op->index, error)) {
                goto done;
            }
            break;
        default:
            fail(error, PAM_ERR_UNKNOWN_PATCH_OPERATION, kind, 0);
            goto done;
        }
    }
    result = read_finish(r, error);
done:
    pair_set_free(&seen);
    return result;
}

bool pam_patch_decode(pam_patch *patch, const uint8_t *frame, size_t length, pam_protocol_error *error) {
    pam_patch_init(patch);
    if (length > PAM_MAX_FRAME_BYTES) {
        return fail_limit(error, "patch bytes");
    }
    reader r = {frame, length, 0};
    if (!patch_decode_body(patch, &r, error)) {
        pam_patch_free(patch);
        return false;
    }
    return ok(error);
}

bool pam_patch_encode(const pam_patch *patch, pam_bytes *output, pam_protocol_error *error) {
    output->length = 0;
    writer w = {output, false};
    if (patch->count > UINT32_MAX) {
        return fail(error, PAM_ERR_INTEGER_OVERFLOW, 0, 0);
    }
    put(&w, PAM_PATCH_MAGIC, 4);
    put_u16(&w, PAM_PROTOCOL_VERSION);
    put_u32(&w, (uint32_t)patch->count);
    pair_set seen;
    if (!pair_set_init(&seen, 16)) {
        return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
    }
    bool result = false;
    for (size_t i = 0; i < patch->count; i++) {
        const pam_patch_operation *op = &patch->operations[i];
        uint64_t id = op->kind == PAM_PATCH_CREATE ? op->node.id : op->id;
        if (id == 0) {
            fail(error, PAM_ERR_ZERO_NODE_ID, 0, 0);
            goto done;
        }
        switch (op->kind) {
        case PAM_PATCH_CREATE:
            put_u8(&w, 1);
            if (!encode_node(&w, &op->node, error)) {
                goto done;
            }
            break;
        case PAM_PATCH_REMOVE:
            put_u8(&w, 2);
            put_u64(&w, id);
            break;
        case PAM_PATCH_UPDATE: {
            int inserted = pair_set_insert(&seen, id, op->key);
            if (inserted <= 0) {
                if (inserted < 0) {
                    fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
                } else {
                    fail(error, PAM_ERR_DUPLICATE_PATCH_PROPERTY, id, op->key);
                }
                goto done;
            }
            put_u8(&w, 3);
            put_u64(&w, id);
            put_u16(&w, op->key);
            if (op->has_value) {
                put_u8(&w, 1);
                if (!encode_value(&w, &op->value, error)) {
                    goto done;
                }
            } else {
                put_u8(&w, 2);
            }
            break;
        }
        case PAM_PATCH_MOVE:
            put_u8(&w, 4);
            put_u64(&w, id);
            put_u64(&w, op->parent);
            put_u32(&w, op->index);
            break;
        case PAM_PATCH_SET_ROOT:
            put_u8(&w, 5);
            put_u64(&w, id);
            break;
        default:
            fail(error, PAM_ERR_UNKNOWN_PATCH_OPERATION, op->kind, 0);
            goto done;
        }
    }
    result = writer_finish(&w, error);
done:
    pair_set_free(&seen);
    return result;
}

bool pam_patch_is_property_only(const pam_patch *patch) {
    for (size_t i = 0; i < patch->count; i++) {
        if (patch->operations[i].kind != PAM_PATCH_UPDATE) {
            return false;
        }
    }
    return true;
}

/* ---- layouts and batches -------------------------------------------------- */

static bool finite_f32(float value) {
    return value - value == 0.0f;
}

bool pam_layout_is_valid(pam_layout layout) {
    return finite_f32(layout.x) && finite_f32(layout.y) && finite_f32(layout.width) && finite_f32(layout.height) &&
           layout.width >= 0.0f && layout.height >= 0.0f;
}

pam_layout pam_layout_sanitized(pam_layout layout) {
    if (pam_layout_is_valid(layout)) {
        return layout;
    }
    pam_layout result;
    result.x = finite_f32(layout.x) ? layout.x : 0.0f;
    result.y = finite_f32(layout.y) ? layout.y : 0.0f;
    result.width = finite_f32(layout.width) ? (layout.width > 0.0f ? layout.width : 0.0f) : 0.0f;
    result.height = finite_f32(layout.height) ? (layout.height > 0.0f ? layout.height : 0.0f) : 0.0f;
    return result;
}

bool pam_layout_equal(pam_layout left, pam_layout right) {
    return left.x == right.x && left.y == right.y && left.width == right.width && left.height == right.height;
}

#if PAM_ENGINE_DESKTOP
static float layout_unit_grid(float value) {
    return roundf(value * 64.0f) / 64.0f;
}

/* f32::max(value, 0.0): NaN gives 0.0, and so does -0.0. */
static float non_negative(float value) {
    return value > 0.0f ? value : 0.0f;
}

pam_layout pam_layout_layout_units(pam_layout layout) {
    float left = layout_unit_grid(layout.x);
    float top = layout_unit_grid(layout.y);
    pam_layout result;
    result.x = left;
    result.y = top;
    result.width = non_negative(layout_unit_grid(layout.x + layout.width) - left);
    result.height = non_negative(layout_unit_grid(layout.y + layout.height) - top);
    return result;
}
#endif

bool pam_batch_encode_into(pam_bytes *output, const pam_mutation *mutations, size_t count, pam_protocol_error *error) {
    output->length = 0;
    if (count > UINT32_MAX) {
        return fail(error, PAM_ERR_INTEGER_OVERFLOW, 0, 0);
    }
    writer w = {output, false};
    /* One reservation for the common case (layout-heavy batches). */
    if (!pam_bytes_reserve(output, 10 + count * 25)) {
        return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
    }
    put(&w, PAM_BATCH_MAGIC, 4);
    put_u16(&w, PAM_PROTOCOL_VERSION);
    put_u32(&w, (uint32_t)count);
    for (size_t i = 0; i < count; i++) {
        const pam_mutation *m = &mutations[i];
        switch (m->kind) {
        case PAM_MUTATION_CREATE:
            put_u8(&w, 1);
            if (!encode_node(&w, m->u.node, error)) {
                return false;
            }
            break;
        case PAM_MUTATION_REMOVE:
            put_u8(&w, 2);
            put_u64(&w, m->id);
            break;
        case PAM_MUTATION_UPDATE:
            put_u8(&w, 3);
            put_u64(&w, m->id);
            put_u16(&w, m->key);
            if (m->has_value) {
                put_u8(&w, 1);
                if (!encode_value(&w, m->u.value, error)) {
                    return false;
                }
            } else {
                put_u8(&w, 2);
            }
            break;
        case PAM_MUTATION_MOVE:
            put_u8(&w, 4);
            put_u64(&w, m->id);
            put_u64(&w, m->parent);
            put_u32(&w, m->index);
            break;
        case PAM_MUTATION_LAYOUT:
            if (!pam_layout_is_valid(m->u.frame)) {
                return fail(error, PAM_ERR_INVALID_LAYOUT, m->id, 0);
            }
            put_u8(&w, 5);
            put_u64(&w, m->id);
            put_f32(&w, m->u.frame.x);
            put_f32(&w, m->u.frame.y);
            put_f32(&w, m->u.frame.width);
            put_f32(&w, m->u.frame.height);
            break;
        case PAM_MUTATION_SET_ROOT:
            put_u8(&w, 6);
            put_u64(&w, m->id);
            break;
        default: return fail(error, PAM_ERR_UNKNOWN_MUTATION, m->kind, 0);
        }
    }
    return writer_finish(&w, error);
}

void pam_batch_init(pam_batch *batch) {
    memset(batch, 0, sizeof(*batch));
}

void pam_batch_free(pam_batch *batch) {
    free(batch->mutations);
    pam_arena_free(&batch->arena);
    pam_batch_init(batch);
}

static bool batch_decode_body(pam_batch *batch, reader *r, pam_protocol_error *error) {
    const uint8_t *magic;
    uint16_t version;
    uint32_t count;
    if (!read_bytes(r, 4, &magic, error)) {
        return false;
    }
    if (memcmp(magic, PAM_BATCH_MAGIC, 4) != 0) {
        return fail(error, PAM_ERR_INVALID_MAGIC, 0, 0);
    }
    if (!read_u16(r, &version, error)) {
        return false;
    }
    if (version != PAM_PROTOCOL_VERSION) {
        return fail(error, PAM_ERR_UNSUPPORTED_VERSION, version, 0);
    }
    if (!read_u32(r, &count, error)) {
        return false;
    }
    if (count > PAM_MAX_NODES * 8) {
        return fail_limit(error, "mutation count");
    }
    size_t plausible = (r->length - r->offset) / 9 + 1;
    size_t capacity = count < plausible ? count : plausible;
    batch->mutations = malloc(sizeof(pam_mutation) * (capacity == 0 ? 1 : capacity));
    if (batch->mutations == NULL) {
        return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
    }
    for (uint32_t i = 0; i < count; i++) {
        uint8_t kind;
        if (!read_u8(r, &kind, error)) {
            return false;
        }
        if (batch->count == capacity) {
            capacity *= 2;
            pam_mutation *grown = realloc(batch->mutations, sizeof(pam_mutation) * capacity);
            if (grown == NULL) {
                return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
            }
            batch->mutations = grown;
        }
        pam_mutation *m = &batch->mutations[batch->count];
        memset(m, 0, sizeof(*m));
        m->kind = kind;
        switch (kind) {
        case PAM_MUTATION_CREATE: {
            pam_node *node = pam_arena_alloc(&batch->arena, sizeof(pam_node), _Alignof(pam_node));
            if (node == NULL) {
                return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
            }
            if (!decode_node(r, &batch->arena, node, error)) {
                return false;
            }
            m->id = node->id;
            m->u.node = node;
            break;
        }
        case PAM_MUTATION_REMOVE:
        case PAM_MUTATION_SET_ROOT:
            if (!read_u64(r, &m->id, error)) {
                return false;
            }
            break;
        case PAM_MUTATION_UPDATE: {
            uint8_t tag;
            if (!read_u64(r, &m->id, error) || !read_u16(r, &m->key, error)) {
                return false;
            }
            if (!pam_prop_key_is_known(m->key)) {
                return fail(error, PAM_ERR_UNKNOWN_PROPERTY, m->key, 0);
            }
            if (!read_u8(r, &tag, error)) {
                return false;
            }
            if (tag == 1) {
                pam_value value;
                pam_value *stored = pam_arena_alloc(&batch->arena, sizeof(pam_value), _Alignof(pam_value));
                if (stored == NULL) {
                    return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
                }
                if (!decode_value(r, &value, error)) {
                    return false;
                }
                if (!value_copy_arena(&batch->arena, stored, &value)) {
                    return fail(error, PAM_ERR_OUT_OF_MEMORY, 0, 0);
                }
                m->has_value = 1;
                m->u.value = stored;
            } else if (tag != 2) {
                return fail(error, PAM_ERR_UNKNOWN_VALUE_TAG, tag, 0);
            }
            break;
        }
        case PAM_MUTATION_MOVE:
            if (!read_u64(r, &m->id, error) || !read_u64(r, &m->parent, error) || !read_u32(r, &m->index, error)) {
                return false;
            }
            break;
        case PAM_MUTATION_LAYOUT:
            if (!read_u64(r, &m->id, error) || !read_f32(r, &m->u.frame.x, error) ||
                !read_f32(r, &m->u.frame.y, error) || !read_f32(r, &m->u.frame.width, error) ||
                !read_f32(r, &m->u.frame.height, error)) {
                return false;
            }
            if (!pam_layout_is_valid(m->u.frame)) {
                return fail(error, PAM_ERR_INVALID_LAYOUT, m->id, 0);
            }
            break;
        default: return fail(error, PAM_ERR_UNKNOWN_MUTATION, kind, 0);
        }
        batch->count++;
    }
    return read_finish(r, error);
}

bool pam_batch_decode(pam_batch *batch, const uint8_t *frame, size_t length, pam_protocol_error *error) {
    pam_batch_init(batch);
    if (length > PAM_MAX_FRAME_BYTES) {
        return fail_limit(error, "batch bytes");
    }
    reader r = {frame, length, 0};
    if (!batch_decode_body(batch, &r, error)) {
        pam_batch_free(batch);
        return false;
    }
    return ok(error);
}

/* ---- handshake ------------------------------------------------------------ */

pam_handshake pam_handshake_local(void) {
    pam_handshake handshake = {
        PAM_ABI_VERSION, PAM_MINIMUM_PROTOCOL_VERSION, PAM_PROTOCOL_VERSION, PAM_CAPABILITIES, PAM_CAPABILITY_COUNT,
    };
    return handshake;
}

pam_compatibility_report pam_negotiate(const pam_handshake *peer) {
    pam_compatibility_report report = {PAM_COMPATIBLE, 0, 0};
    if (peer->abi_version != PAM_ABI_VERSION) {
        report.status = PAM_ABI_MISMATCH;
        return report;
    }
    uint16_t minimum = peer->minimum_protocol_version > PAM_MINIMUM_PROTOCOL_VERSION ? peer->minimum_protocol_version
                                                                                     : PAM_MINIMUM_PROTOCOL_VERSION;
    uint16_t maximum = peer->maximum_protocol_version < PAM_PROTOCOL_VERSION ? peer->maximum_protocol_version
                                                                             : PAM_PROTOCOL_VERSION;
    if (minimum > maximum) {
        report.status = PAM_PROTOCOL_MISMATCH;
        return report;
    }
    report.protocol_version = maximum;
    for (size_t i = 0; i < PAM_CAPABILITY_COUNT; i++) {
        for (size_t j = 0; j < peer->capability_count; j++) {
            if (strcmp(PAM_CAPABILITIES[i], peer->capabilities[j]) == 0) {
                report.capabilities |= 1u << i;
                break;
            }
        }
    }
    return report;
}

pam_compatibility_report pam_compatibility_require(pam_compatibility_report report, const char *const *required,
                                                   size_t count) {
    if (report.status != PAM_COMPATIBLE) {
        return report;
    }
    for (size_t i = 0; i < count; i++) {
        bool present = false;
        for (size_t k = 0; k < PAM_CAPABILITY_COUNT; k++) {
            if ((report.capabilities & (1u << k)) && strcmp(PAM_CAPABILITIES[k], required[i]) == 0) {
                present = true;
                break;
            }
        }
        if (!present) {
            report.status = PAM_MISSING_CAPABILITY;
            report.protocol_version = 0;
            report.capabilities = 0;
            return report;
        }
    }
    return report;
}
