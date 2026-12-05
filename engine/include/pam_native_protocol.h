/* Pam Native wire protocol (portable C11).
 *
 * Frames are little endian:
 *   tree  "PNT1" u16 version, u64 root, u32 count, node*
 *   patch "PNP1" u16 version, u32 count, (u8 op, ...)*
 *   batch "PNB1" u16 version, u32 count, (u8 mutation, ...)*
 *   node  u64 id, u64 parent, u32 index, u8 kind, u16 count, (u16 key, value)*
 *   value u8 tag: 1 string (u32 length + UTF-8), 2 i64, 3 f64 (finite),
 *         4 bool (u8 0/1), 5 bytes (u32 length + bytes)
 * See PROTOCOL.md. */
#ifndef PAM_NATIVE_PROTOCOL_H
#define PAM_NATIVE_PROTOCOL_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#include "pam_native_keys.h"

#ifdef __cplusplus
extern "C" {
#endif

#define PAM_PROTOCOL_VERSION 1
#define PAM_MINIMUM_PROTOCOL_VERSION 1
#define PAM_ABI_VERSION 1
#define PAM_MAX_FRAME_BYTES ((size_t)16 * 1024 * 1024)
#define PAM_MAX_NODES ((size_t)100000)
#define PAM_MAX_TREE_DEPTH ((size_t)512)
#define PAM_MAX_PROPERTIES_PER_NODE ((size_t)128)
#define PAM_MAX_VALUE_BYTES ((size_t)1024 * 1024)
#define PAM_CORE_PROPERTY_LIMIT 543
#define PAM_CORE_EVENT_LIMIT 80
#define PAM_EXTENSION_BASE 1001
#if PAM_ENGINE_DESKTOP
/* Desktop profile (pam-desktop-wire): the extension keys stop at 1011 and
 * the desktop table runs from DESKTOP_BASE; node kind 32 is `Terminal`. */
#define PAM_EXTENSION_LIMIT 1011
#define PAM_DESKTOP_BASE 2001
#define PAM_DESKTOP_PROPERTY_CEILING 2052
#define PAM_DESKTOP_EVENT_CEILING 2011
#define PAM_NODE_KIND_LIMIT 32
#define PAM_PRODUCT_NAME "Pam Desktop"
#else
#define PAM_EXTENSION_LIMIT 1041
#define PAM_NODE_KIND_LIMIT 31
#define PAM_PRODUCT_NAME "Pam Native"
#endif

extern const uint8_t PAM_TREE_MAGIC[4];
extern const uint8_t PAM_PATCH_MAGIC[4];
extern const uint8_t PAM_BATCH_MAGIC[4];

/* ---- errors -------------------------------------------------------------- */

typedef enum pam_protocol_error_code {
    PAM_PROTOCOL_OK = 0,
    PAM_ERR_INVALID_MAGIC,
    PAM_ERR_UNSUPPORTED_VERSION,     /* a = version */
    PAM_ERR_UNEXPECTED_END,
    PAM_ERR_TRAILING_BYTES,
    PAM_ERR_INVALID_UTF8,
    PAM_ERR_INVALID_BOOLEAN,
    PAM_ERR_INVALID_FLOAT,
    PAM_ERR_INVALID_LAYOUT,          /* a = node id */
    PAM_ERR_UNKNOWN_NODE_KIND,       /* a = kind */
    PAM_ERR_UNKNOWN_PROPERTY,        /* a = key */
    PAM_ERR_UNKNOWN_VALUE_TAG,       /* a = tag */
    PAM_ERR_UNKNOWN_PATCH_OPERATION, /* a = op */
    PAM_ERR_UNKNOWN_MUTATION,        /* a = kind */
    PAM_ERR_DUPLICATE_NODE,          /* a = id */
    PAM_ERR_DUPLICATE_PROPERTY,      /* a = key */
    PAM_ERR_DUPLICATE_PATCH_PROPERTY, /* a = node, b = property */
    PAM_ERR_DUPLICATE_SIBLING_INDEX, /* a = parent, b = index */
    PAM_ERR_ZERO_NODE_ID,
    PAM_ERR_MISSING_ROOT,            /* a = id */
    PAM_ERR_ROOT_HAS_PARENT,
    PAM_ERR_MISSING_PARENT,          /* a = node, b = parent */
    PAM_ERR_CYCLE,                   /* a = id */
    PAM_ERR_DISCONNECTED,            /* a = id */
    PAM_ERR_LIMIT_EXCEEDED,          /* limit = name */
    PAM_ERR_INTEGER_OVERFLOW,
    PAM_ERR_OUT_OF_MEMORY            /* C only: an allocation failed */
} pam_protocol_error_code;

typedef struct pam_protocol_error {
    pam_protocol_error_code code;
    uint64_t a;
    uint64_t b;
    const char *limit;
} pam_protocol_error;

/* Human readable text (Rust Display); returns the full length like snprintf. */
size_t pam_protocol_error_display(const pam_protocol_error *error, char *buffer, size_t capacity);
/* Rust Debug text, e.g. `LimitExceeded("node count")`. */
size_t pam_protocol_error_debug(const pam_protocol_error *error, char *buffer, size_t capacity);

/* ---- growable byte buffer ------------------------------------------------- */

typedef struct pam_bytes {
    uint8_t *data;
    size_t length;
    size_t capacity;
} pam_bytes;

bool pam_bytes_reserve(pam_bytes *bytes, size_t additional);
void pam_bytes_free(pam_bytes *bytes);

/* ---- arena ---------------------------------------------------------------- */

typedef struct pam_arena_block pam_arena_block;
typedef struct pam_arena {
    pam_arena_block *head;
    size_t used_bytes;
} pam_arena;

void *pam_arena_alloc(pam_arena *arena, size_t size, size_t align);
void pam_arena_free(pam_arena *arena);

/* ---- values, nodes, trees ------------------------------------------------- */

typedef enum pam_value_tag {
    PAM_VALUE_STRING = 1,
    PAM_VALUE_INTEGER = 2,
    PAM_VALUE_FLOAT = 3,
    PAM_VALUE_BOOLEAN = 4,
    PAM_VALUE_BYTES = 5
} pam_value_tag;

typedef struct pam_value {
    uint8_t tag;
    uint8_t boolean;
    uint8_t owned; /* payload is a malloc block owned by this value */
    uint32_t length;
    union {
        const uint8_t *bytes;
        int64_t integer;
        double number;
    } u;
} pam_value;

typedef struct pam_property {
    uint16_t key;
    pam_value value;
} pam_property;

typedef struct pam_node {
    uint64_t id;
    uint64_t parent;
    uint32_t index;
    uint8_t kind;
    uint8_t owned_properties; /* properties is a malloc block */
    uint16_t property_count;
    uint16_t property_capacity;
    pam_property *properties; /* sorted by key, keys unique */
} pam_node;

typedef struct pam_tree {
    uint64_t root;
    pam_node *nodes; /* sorted by id once pam_tree_finish ran */
    uint32_t count;
    uint32_t capacity;
    uint32_t *index_slots; /* open addressing id -> position + 1 */
    uint32_t index_capacity;
    bool sorted;
    pam_arena arena;
} pam_tree;

bool pam_node_kind_is_known(uint32_t kind);
bool pam_prop_key_is_known(uint32_t key);

bool pam_value_equal(const pam_value *left, const pam_value *right);
/* Number view of an integer or float value (Rust `PropValue::as_number`).
 * Inline: the layout engine calls it for every numeric property it reads. */
static inline bool pam_value_as_number(const pam_value *value, float *out) {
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
/* Copies the payload into a malloc block (`owned = 1`). */
bool pam_value_clone_owned(pam_value *out, const pam_value *value);
void pam_value_release(pam_value *value);

/* Binary search of the sorted property array. Inline: the layout engine
 * reads tens of properties per node and pass. */
static inline const pam_value *pam_node_get(const pam_node *node, uint16_t key) {
    size_t low = 0, high = node->property_count;
    while (low < high) {
        size_t mid = low + (high - low) / 2;
        uint16_t probe = node->properties[mid].key;
        if (probe == key) {
            return &node->properties[mid].value;
        }
        if (probe < key) {
            low = mid + 1;
        } else {
            high = mid;
        }
    }
    return NULL;
}
/* Sets (value != NULL) or removes (value == NULL) a property. The previous
 * value, if any, moves to `previous` (caller releases it). The new value is
 * cloned into an owned payload. Returns false on allocation failure (the node
 * is unchanged). */
bool pam_node_put(pam_node *node, uint16_t key, const pam_value *value, pam_value *previous,
                  bool *had_previous);

void pam_tree_init(pam_tree *tree);
void pam_tree_free(pam_tree *tree);
bool pam_tree_decode(pam_tree *tree, const uint8_t *frame, size_t length, pam_protocol_error *error);
bool pam_tree_validate(const pam_tree *tree, pam_protocol_error *error);
bool pam_tree_encode(const pam_tree *tree, pam_bytes *output, pam_protocol_error *error);
pam_node *pam_tree_get(const pam_tree *tree, uint64_t id);
/* Deep copy of `source` into an empty tree. */
bool pam_tree_clone(pam_tree *tree, const pam_tree *source);
/* Inserts a deep copy of `node`; false with DuplicateNode when the id
 * exists. The tree becomes unsorted until pam_tree_finish. */
bool pam_tree_insert(pam_tree *tree, const pam_node *node, pam_protocol_error *error);
/* Removes a node; false when the id does not exist. */
bool pam_tree_remove(pam_tree *tree, uint64_t id);
/* Sorts nodes by id and rebuilds the index. */
bool pam_tree_finish(pam_tree *tree);

/* ---- patches -------------------------------------------------------------- */

typedef enum pam_patch_kind {
    PAM_PATCH_CREATE = 1,
    PAM_PATCH_REMOVE = 2,
    PAM_PATCH_UPDATE = 3,
    PAM_PATCH_MOVE = 4,
    PAM_PATCH_SET_ROOT = 5
} pam_patch_kind;

typedef struct pam_patch_operation {
    uint8_t kind;
    uint8_t has_value;
    uint16_t key;
    uint32_t index;
    uint64_t id;
    uint64_t parent;
    pam_value value;
    pam_node node; /* PAM_PATCH_CREATE */
} pam_patch_operation;

typedef struct pam_patch {
    pam_patch_operation *operations;
    size_t count;
    size_t capacity;
    pam_arena arena;
} pam_patch;

void pam_patch_init(pam_patch *patch);
void pam_patch_free(pam_patch *patch);
/* Payloads are copied into the patch arena. */
bool pam_patch_decode(pam_patch *patch, const uint8_t *frame, size_t length, pam_protocol_error *error);
bool pam_patch_encode(const pam_patch *patch, pam_bytes *output, pam_protocol_error *error);
bool pam_patch_is_property_only(const pam_patch *patch);

/* ---- batches -------------------------------------------------------------- */

typedef struct pam_layout {
    float x;
    float y;
    float width;
    float height;
} pam_layout;

bool pam_layout_is_valid(pam_layout layout);
pam_layout pam_layout_sanitized(pam_layout layout);
bool pam_layout_equal(pam_layout left, pam_layout right); /* f32 == per field */
#if PAM_ENGINE_DESKTOP
/* Layout::layout_units: the frame on Blink's LayoutUnit grid (1/64 px). */
pam_layout pam_layout_layout_units(pam_layout layout);
#endif

typedef enum pam_mutation_kind {
    PAM_MUTATION_CREATE = 1,
    PAM_MUTATION_REMOVE = 2,
    PAM_MUTATION_UPDATE = 3,
    PAM_MUTATION_MOVE = 4,
    PAM_MUTATION_LAYOUT = 5,
    PAM_MUTATION_SET_ROOT = 6
} pam_mutation_kind;

typedef struct pam_mutation {
    uint8_t kind;
    uint8_t has_value; /* UPDATE: value present (else removal) */
    uint16_t key;      /* UPDATE */
    uint32_t index;    /* MOVE */
    uint64_t id;       /* every kind but CREATE (node->id) */
    uint64_t parent;   /* MOVE */
    union {
        const pam_node *node;   /* CREATE (borrowed) */
        const pam_value *value; /* UPDATE (borrowed) */
        pam_layout frame;       /* LAYOUT */
    } u;
} pam_mutation;

typedef struct pam_batch {
    pam_mutation *mutations;
    size_t count;
    pam_arena arena;
} pam_batch;

/* Clears `output` and writes a batch. On failure the output content is
 * unspecified (cleared when the frame limit was exceeded). */
bool pam_batch_encode_into(pam_bytes *output, const pam_mutation *mutations, size_t count,
                           pam_protocol_error *error);
void pam_batch_init(pam_batch *batch);
void pam_batch_free(pam_batch *batch);
bool pam_batch_decode(pam_batch *batch, const uint8_t *frame, size_t length, pam_protocol_error *error);

/* ---- handshake ------------------------------------------------------------ */

typedef enum pam_compatibility_status {
    PAM_COMPATIBLE = 1,
    PAM_ABI_MISMATCH = 2,
    PAM_PROTOCOL_MISMATCH = 3,
    PAM_MISSING_CAPABILITY = 4
} pam_compatibility_status;

#define PAM_CAPABILITY_COUNT 5
extern const char *const PAM_CAPABILITIES[PAM_CAPABILITY_COUNT];

typedef struct pam_handshake {
    uint16_t abi_version;
    uint16_t minimum_protocol_version;
    uint16_t maximum_protocol_version;
    const char *const *capabilities;
    size_t capability_count;
} pam_handshake;

typedef struct pam_compatibility_report {
    pam_compatibility_status status;
    uint16_t protocol_version; /* 0: none */
    /* Bit i set: PAM_CAPABILITIES[i] is shared (sorted like Rust's BTreeSet). */
    uint32_t capabilities;
} pam_compatibility_report;

pam_handshake pam_handshake_local(void);
pam_compatibility_report pam_negotiate(const pam_handshake *peer);
pam_compatibility_report pam_compatibility_require(pam_compatibility_report report,
                                                   const char *const *required, size_t count);

#ifdef __cplusplus
}
#endif

#endif
