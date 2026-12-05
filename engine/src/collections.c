/* u64 hash map and child index shared by the engine modules. */
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "engine_internal.h"

static uint32_t hash_key(uint64_t x) {
    x ^= x >> 33;
    x *= 0xff51afd7ed558ccdULL;
    x ^= x >> 33;
    x *= 0xc4ceb9fe1a85ec53ULL;
    x ^= x >> 33;
    return (uint32_t)x;
}

void pam_u64_map_init(pam_u64_map *map) {
    memset(map, 0, sizeof(*map));
}

void pam_u64_map_free(pam_u64_map *map) {
    free(map->keys);
    free(map->values);
    free(map->used);
    pam_u64_map_init(map);
}

void pam_u64_map_clear(pam_u64_map *map) {
    if (map->used != NULL) {
        memset(map->used, 0, map->capacity);
    }
    map->count = 0;
}

static uint32_t find_slot(const pam_u64_map *map, uint64_t key, bool *found) {
    uint32_t mask = map->capacity - 1;
    uint32_t slot = hash_key(key) & mask;
    while (map->used[slot]) {
        if (map->keys[slot] == key) {
            *found = true;
            return slot;
        }
        slot = (slot + 1) & mask;
    }
    *found = false;
    return slot;
}

pam_map_value *pam_u64_map_get(const pam_u64_map *map, uint64_t key) {
    if (map->count == 0) {
        return NULL;
    }
    bool found;
    uint32_t slot = find_slot(map, key, &found);
    return found ? &map->values[slot] : NULL;
}

static bool grow(pam_u64_map *map) {
    uint32_t capacity = map->capacity == 0 ? 16 : map->capacity * 2;
    if (capacity == 0 || capacity > (1u << 30)) {
        return false;
    }
    uint64_t *keys = malloc(sizeof(uint64_t) * capacity);
    pam_map_value *values = malloc(sizeof(pam_map_value) * capacity);
    uint8_t *used = calloc(capacity, 1);
    if (keys == NULL || values == NULL || used == NULL) {
        free(keys);
        free(values);
        free(used);
        return false;
    }
    uint32_t mask = capacity - 1;
    for (uint32_t i = 0; i < map->capacity; i++) {
        if (map->used[i]) {
            uint32_t slot = hash_key(map->keys[i]) & mask;
            while (used[slot]) {
                slot = (slot + 1) & mask;
            }
            used[slot] = 1;
            keys[slot] = map->keys[i];
            values[slot] = map->values[i];
        }
    }
    free(map->keys);
    free(map->values);
    free(map->used);
    map->keys = keys;
    map->values = values;
    map->used = used;
    map->capacity = capacity;
    return true;
}

pam_map_value *pam_u64_map_entry(pam_u64_map *map, uint64_t key, bool *inserted) {
    if (map->capacity > 0) {
        bool found;
        uint32_t slot = find_slot(map, key, &found);
        if (found) {
            if (inserted != NULL) {
                *inserted = false;
            }
            return &map->values[slot];
        }
    }
    if ((uint64_t)(map->count + 1) * 4 > (uint64_t)map->capacity * 3 && !grow(map)) {
        return NULL;
    }
    bool found;
    uint32_t slot = find_slot(map, key, &found);
    map->used[slot] = 1;
    map->keys[slot] = key;
    memset(&map->values[slot], 0, sizeof(pam_map_value));
    map->count++;
    if (inserted != NULL) {
        *inserted = true;
    }
    return &map->values[slot];
}

bool pam_u64_map_put(pam_u64_map *map, uint64_t key, pam_map_value value) {
    pam_map_value *slot = pam_u64_map_entry(map, key, NULL);
    if (slot == NULL) {
        return false;
    }
    *slot = value;
    return true;
}

bool pam_u64_map_remove(pam_u64_map *map, uint64_t key) {
    if (map->count == 0) {
        return false;
    }
    bool found;
    uint32_t hole = find_slot(map, key, &found);
    if (!found) {
        return false;
    }
    uint32_t mask = map->capacity - 1;
    map->used[hole] = 0;
    uint32_t next = (hole + 1) & mask;
    while (map->used[next]) {
        uint32_t home = hash_key(map->keys[next]) & mask;
        bool movable = hole <= next ? (home <= hole || home > next) : (home <= hole && home > next);
        if (movable) {
            map->used[hole] = 1;
            map->keys[hole] = map->keys[next];
            map->values[hole] = map->values[next];
            map->used[next] = 0;
            hole = next;
        }
        next = (next + 1) & mask;
    }
    map->count--;
    return true;
}

bool pam_u64_map_clone(pam_u64_map *dst, const pam_u64_map *src) {
    pam_u64_map_init(dst);
    if (src->capacity == 0) {
        return true;
    }
    dst->keys = malloc(sizeof(uint64_t) * src->capacity);
    dst->values = malloc(sizeof(pam_map_value) * src->capacity);
    dst->used = malloc(src->capacity);
    if (dst->keys == NULL || dst->values == NULL || dst->used == NULL) {
        pam_u64_map_free(dst);
        return false;
    }
    memcpy(dst->keys, src->keys, sizeof(uint64_t) * src->capacity);
    memcpy(dst->values, src->values, sizeof(pam_map_value) * src->capacity);
    memcpy(dst->used, src->used, src->capacity);
    dst->capacity = src->capacity;
    dst->count = src->count;
    return true;
}

void pam_u64_map_swap(pam_u64_map *a, pam_u64_map *b) {
    pam_u64_map t = *a;
    *a = *b;
    *b = t;
}

static int compare_u64(const void *left, const void *right) {
    uint64_t a = *(const uint64_t *)left;
    uint64_t b = *(const uint64_t *)right;
    return a < b ? -1 : a > b ? 1 : 0;
}

uint64_t *pam_u64_map_sorted_keys(const pam_u64_map *map, size_t *count) {
    *count = 0;
    if (map->count == 0) {
        return NULL;
    }
    uint64_t *keys = malloc(sizeof(uint64_t) * map->count);
    if (keys == NULL) {
        return NULL;
    }
    size_t n = 0;
    for (uint32_t i = 0; i < map->capacity; i++) {
        if (map->used[i]) {
            keys[n++] = map->keys[i];
        }
    }
    qsort(keys, n, sizeof(uint64_t), compare_u64);
    *count = n;
    return keys;
}

bool pam_u64_map_equal_layouts(const pam_u64_map *a, const pam_u64_map *b) {
    if (a->count != b->count) {
        return false;
    }
    for (uint32_t i = 0; i < a->capacity; i++) {
        if (a->used[i]) {
            const pam_map_value *other = pam_u64_map_get(b, a->keys[i]);
            if (other == NULL || !pam_layout_equal(a->values[i].layout, other->layout)) {
                return false;
            }
        }
    }
    return true;
}

/* ---- child index ----------------------------------------------------------- */

bool pam_children_build(pam_children *children, const pam_tree *tree) {
    memset(children, 0, sizeof(*children));
    children->tree = tree;
    uint32_t n = tree->count;
    if (n == 0) {
        return true;
    }
    children->items = malloc(sizeof(pam_node *) * n);
    children->first = calloc(n, sizeof(uint32_t));
    children->count = calloc(n, sizeof(uint32_t));
    uint32_t *parent_position = malloc(sizeof(uint32_t) * n);
    if (children->items == NULL || children->first == NULL || children->count == NULL || parent_position == NULL) {
        free(parent_position);
        pam_children_free(children);
        return false;
    }
    /* Count, then place in id order (the Rust BTreeMap push order). */
    const uint32_t ORPHAN = UINT32_MAX, ROOT = UINT32_MAX - 1;
    for (uint32_t i = 0; i < n; i++) {
        const pam_node *node = &tree->nodes[i];
        if (node->parent == 0) {
            parent_position[i] = ROOT;
            children->root_count++;
            continue;
        }
        const pam_node *parent = pam_tree_get(tree, node->parent);
        if (parent == NULL) {
            parent_position[i] = ORPHAN;
            continue;
        }
        parent_position[i] = (uint32_t)(parent - tree->nodes);
        children->count[parent_position[i]]++;
    }
    uint32_t offset = children->root_count;
    children->root_first = 0;
    for (uint32_t i = 0; i < n; i++) {
        children->first[i] = offset;
        offset += children->count[i];
        children->count[i] = 0;
    }
    uint32_t root_fill = 0;
    for (uint32_t i = 0; i < n; i++) {
        uint32_t p = parent_position[i];
        if (p == ORPHAN) {
            continue;
        }
        if (p == ROOT) {
            children->items[root_fill++] = &tree->nodes[i];
        } else {
            children->items[children->first[p] + children->count[p]++] = &tree->nodes[i];
        }
    }
    free(parent_position);
    /* Stable insertion sort by index inside each group. */
    for (uint32_t g = 0; g <= n; g++) {
        uint32_t first = g == n ? children->root_first : children->first[g];
        uint32_t count = g == n ? children->root_count : children->count[g];
        for (uint32_t i = first + 1; i < first + count; i++) {
            const pam_node *value = children->items[i];
            uint32_t j = i;
            while (j > first && children->items[j - 1]->index > value->index) {
                children->items[j] = children->items[j - 1];
                j--;
            }
            children->items[j] = value;
        }
    }
    return true;
}

void pam_children_free(pam_children *children) {
    free(children->items);
    free(children->first);
    free(children->count);
    memset(children, 0, sizeof(*children));
}

#if PAM_ENGINE_DESKTOP
const pam_node *const *pam_children_overlay_of(const struct pam_children_overlay *overlay, uint64_t parent,
                                               size_t *count, bool *found);
#endif

const pam_node *const *pam_children_of(const pam_children *children, uint64_t parent, size_t *count) {
    *count = 0;
#if PAM_ENGINE_DESKTOP
    if (children->overlay != NULL) {
        bool found;
        const pam_node *const *items = pam_children_overlay_of(children->overlay, parent, count, &found);
        if (found) {
            return items;
        }
    }
#endif
    if (children->items == NULL) {
        return NULL;
    }
    if (parent == 0) {
        *count = children->root_count;
        return children->root_count ? &children->items[children->root_first] : NULL;
    }
    const pam_node *node = pam_tree_get(children->tree, parent);
    if (node == NULL) {
        return NULL;
    }
    uint32_t position = (uint32_t)(node - children->tree->nodes);
    *count = children->count[position];
    return *count ? &children->items[children->first[position]] : NULL;
}

size_t pam_layout_error_debug(const pam_layout_error *error, char *buffer, size_t capacity) {
    int n;
    switch (error->code) {
    case PAM_LAYOUT_INVALID_GRID_TEMPLATE: n = snprintf(buffer, capacity, "InvalidGridTemplate"); break;
    case PAM_LAYOUT_INVALID_DIMENSION: n = snprintf(buffer, capacity, "InvalidDimension"); break;
    case PAM_LAYOUT_DEPTH_EXCEEDED: n = snprintf(buffer, capacity, "DepthExceeded"); break;
    case PAM_LAYOUT_MISSING_NODE:
        n = snprintf(buffer, capacity, "MissingNode(%llu)", (unsigned long long)error->node);
        break;
    case PAM_LAYOUT_OUT_OF_MEMORY: n = snprintf(buffer, capacity, "OutOfMemory"); break;
    default: n = snprintf(buffer, capacity, "Ok"); break;
    }
    return n < 0 ? 0 : (size_t)n;
}
