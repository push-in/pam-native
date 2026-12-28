#define _POSIX_C_SOURCE 200809L
/* Protocol tests: the Rust crate's unit tests, ported, plus a differential
 * run over fixtures/protocol_v1.tsv. Each fixture line was produced by the
 * Rust protocol crate (its generator left with the crates, see git history):
 *   <T|P|B> \t <input hex> \t ok|err \t <canonical dump | Rust Debug error> \t <re-encoded hex | !error | ->
 * The C decoder must accept and reject exactly the same frames, decode them
 * to the same values and re-encode them to the same bytes. */
#include "pam_native_protocol.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include "portable_getline.h"

static int failures = 0;
static int checks = 0;

#define CHECK(condition)                                                                 \
    do {                                                                                 \
        checks++;                                                                        \
        if (!(condition)) {                                                              \
            failures++;                                                                  \
            fprintf(stderr, "%s:%d: check failed: %s\n", __FILE__, __LINE__, #condition); \
        }                                                                                \
    } while (0)

/* ---- small dynamic string ------------------------------------------------- */

typedef struct text {
    char *data;
    size_t length;
    size_t capacity;
} text;

static void text_append(text *t, const char *s, size_t n) {
    if (t->length + n + 1 > t->capacity) {
        size_t capacity = t->capacity < 256 ? 256 : t->capacity;
        while (capacity < t->length + n + 1) {
            capacity *= 2;
        }
        t->data = realloc(t->data, capacity);
        if (t->data == NULL) {
            abort();
        }
        t->capacity = capacity;
    }
    memcpy(t->data + t->length, s, n);
    t->length += n;
    t->data[t->length] = '\0';
}

static void text_printf(text *t, const char *format, ...) __attribute__((format(printf, 2, 3)));
#include <stdarg.h>
static void text_printf(text *t, const char *format, ...) {
    char buffer[512];
    va_list args;
    va_start(args, format);
    int n = vsnprintf(buffer, sizeof(buffer), format, args);
    va_end(args);
    if (n >= (int)sizeof(buffer)) {
        char *big = malloc((size_t)n + 1);
        va_start(args, format);
        vsnprintf(big, (size_t)n + 1, format, args);
        va_end(args);
        text_append(t, big, (size_t)n);
        free(big);
    } else {
        text_append(t, buffer, (size_t)n);
    }
}

static void text_hex(text *t, const uint8_t *bytes, size_t n) {
    static const char digits[] = "0123456789abcdef";
    for (size_t i = 0; i < n; i++) {
        char pair[2] = {digits[bytes[i] >> 4], digits[bytes[i] & 15]};
        text_append(t, pair, 2);
    }
}

static char *hex_string(const uint8_t *bytes, size_t n) {
    text t = {0};
    text_append(&t, "", 0);
    text_hex(&t, bytes, n);
    return t.data;
}

/* ---- canonical dumps (same format as the generator) ----------------------- */

static void dump_value(text *t, const pam_value *v) {
    switch (v->tag) {
    case PAM_VALUE_STRING:
        text_append(t, "s", 1);
        text_hex(t, v->u.bytes, v->length);
        break;
    case PAM_VALUE_INTEGER: text_printf(t, "i%lld", (long long)v->u.integer); break;
    case PAM_VALUE_FLOAT: {
        uint64_t bits;
        memcpy(&bits, &v->u.number, 8);
        text_printf(t, "f%016llx", (unsigned long long)bits);
        break;
    }
    case PAM_VALUE_BOOLEAN: text_printf(t, "b%u", v->boolean); break;
    case PAM_VALUE_BYTES:
        text_append(t, "y", 1);
        text_hex(t, v->u.bytes, v->length);
        break;
    }
}

static void dump_node(text *t, const pam_node *n) {
    text_printf(t, "%llu,%llu,%u,%u:", (unsigned long long)n->id, (unsigned long long)n->parent, n->index, n->kind);
    for (uint16_t i = 0; i < n->property_count; i++) {
        if (i > 0) {
            text_append(t, ",", 1);
        }
        text_printf(t, "%u=", n->properties[i].key);
        dump_value(t, &n->properties[i].value);
    }
}

static void dump_error(text *t, const pam_protocol_error *e) {
    char buffer[256];
    pam_protocol_error_debug(e, buffer, sizeof(buffer));
    text_append(t, buffer, strlen(buffer));
}

static uint8_t *unhex(const char *s, size_t n, size_t *out_length) {
    uint8_t *bytes = malloc(n / 2 + 1);
    for (size_t i = 0; i < n / 2; i++) {
        unsigned value;
        sscanf(s + 2 * i, "%2x", &value);
        bytes[i] = (uint8_t)value;
    }
    *out_length = n / 2;
    return bytes;
}

/* Produces "ok\t<dump>\t<reencoded>" or "err\t<debug>\t-". */
static void run_case(char kind, const uint8_t *input, size_t length, text *out) {
    pam_protocol_error error;
    pam_bytes encoded = {0};
#if PAM_ENGINE_DESKTOP
    if (kind == 'U') {
        /* Layout::layout_units of the four f32 of `input`. */
        float f[4] = {0};
        if (length == 16) {
            memcpy(f, input, 16);
        }
        pam_layout layout = {f[0], f[1], f[2], f[3]};
        pam_layout snapped = pam_layout_layout_units(layout);
        uint32_t bits[4];
        memcpy(&bits[0], &snapped.x, 4);
        memcpy(&bits[1], &snapped.y, 4);
        memcpy(&bits[2], &snapped.width, 4);
        memcpy(&bits[3], &snapped.height, 4);
        text_printf(out, "%08x,%08x,%08x,%08x", bits[0], bits[1], bits[2], bits[3]);
        return;
    }
#endif
    if (kind == 'T') {
        pam_tree tree;
        if (!pam_tree_decode(&tree, input, length, &error)) {
            text_append(out, "err\t", 4);
            dump_error(out, &error);
            text_append(out, "\t-", 2);
            return;
        }
        text_printf(out, "ok\troot=%llu", (unsigned long long)tree.root);
        for (uint32_t i = 0; i < tree.count; i++) {
            text_append(out, "|", 1);
            dump_node(out, &tree.nodes[i]);
        }
        text_append(out, "\t", 1);
        if (pam_tree_encode(&tree, &encoded, &error)) {
            text_hex(out, encoded.data, encoded.length);
        } else {
            text_append(out, "!", 1);
            dump_error(out, &error);
        }
        pam_tree_free(&tree);
    } else if (kind == 'P') {
        pam_patch patch;
        if (!pam_patch_decode(&patch, input, length, &error)) {
            text_append(out, "err\t", 4);
            dump_error(out, &error);
            text_append(out, "\t-", 2);
            return;
        }
        text_append(out, "ok\t", 3);
        for (size_t i = 0; i < patch.count; i++) {
            const pam_patch_operation *op = &patch.operations[i];
            if (i > 0) {
                text_append(out, "|", 1);
            }
            switch (op->kind) {
            case PAM_PATCH_CREATE:
                text_append(out, "C", 1);
                dump_node(out, &op->node);
                break;
            case PAM_PATCH_REMOVE: text_printf(out, "R%llu", (unsigned long long)op->id); break;
            case PAM_PATCH_UPDATE:
                text_printf(out, "U%llu,%u=", (unsigned long long)op->id, op->key);
                if (op->has_value) {
                    dump_value(out, &op->value);
                } else {
                    text_append(out, "-", 1);
                }
                break;
            case PAM_PATCH_MOVE:
                text_printf(out, "M%llu,%llu,%u", (unsigned long long)op->id, (unsigned long long)op->parent, op->index);
                break;
            case PAM_PATCH_SET_ROOT: text_printf(out, "S%llu", (unsigned long long)op->id); break;
            }
        }
        text_append(out, "\t", 1);
        if (pam_patch_encode(&patch, &encoded, &error)) {
            text_hex(out, encoded.data, encoded.length);
        } else {
            text_append(out, "!", 1);
            dump_error(out, &error);
        }
        pam_patch_free(&patch);
    } else {
        pam_batch batch;
        if (!pam_batch_decode(&batch, input, length, &error)) {
            text_append(out, "err\t", 4);
            dump_error(out, &error);
            text_append(out, "\t-", 2);
            return;
        }
        text_append(out, "ok\t", 3);
        for (size_t i = 0; i < batch.count; i++) {
            const pam_mutation *m = &batch.mutations[i];
            if (i > 0) {
                text_append(out, "|", 1);
            }
            switch (m->kind) {
            case PAM_MUTATION_CREATE:
                text_append(out, "C", 1);
                dump_node(out, m->u.node);
                break;
            case PAM_MUTATION_REMOVE: text_printf(out, "R%llu", (unsigned long long)m->id); break;
            case PAM_MUTATION_UPDATE:
                text_printf(out, "U%llu,%u=", (unsigned long long)m->id, m->key);
                if (m->has_value) {
                    dump_value(out, m->u.value);
                } else {
                    text_append(out, "-", 1);
                }
                break;
            case PAM_MUTATION_MOVE:
                text_printf(out, "M%llu,%llu,%u", (unsigned long long)m->id, (unsigned long long)m->parent, m->index);
                break;
            case PAM_MUTATION_LAYOUT: {
                uint32_t bits[4];
                memcpy(&bits[0], &m->u.frame.x, 4);
                memcpy(&bits[1], &m->u.frame.y, 4);
                memcpy(&bits[2], &m->u.frame.width, 4);
                memcpy(&bits[3], &m->u.frame.height, 4);
                text_printf(out, "L%llu,%08x,%08x,%08x,%08x", (unsigned long long)m->id, bits[0], bits[1], bits[2], bits[3]);
                break;
            }
            case PAM_MUTATION_SET_ROOT: text_printf(out, "S%llu", (unsigned long long)m->id); break;
            }
        }
        text_append(out, "\t", 1);
        if (pam_batch_encode_into(&encoded, batch.mutations, batch.count, &error)) {
            text_hex(out, encoded.data, encoded.length);
        } else {
            text_append(out, "!", 1);
            dump_error(out, &error);
        }
        pam_batch_free(&batch);
    }
    pam_bytes_free(&encoded);
}

static void fixture_test(const char *path) {
    FILE *file = fopen(path, "rb");
    if (file == NULL) {
        fprintf(stderr, "cannot open %s\n", path);
        failures++;
        return;
    }
    char *line = NULL;
    size_t capacity = 0;
    ssize_t read;
    int cases = 0, mismatches = 0;
    while ((read = getline(&line, &capacity, file)) > 0) {
        while (read > 0 && (line[read - 1] == '\n' || line[read - 1] == '\r')) {
            line[--read] = '\0';
        }
        char *first_tab = strchr(line, '\t');
        char *second_tab = first_tab ? strchr(first_tab + 1, '\t') : NULL;
        if (first_tab == NULL || second_tab == NULL) {
            continue;
        }
        size_t length;
        uint8_t *input = unhex(first_tab + 1, (size_t)(second_tab - first_tab - 1), &length);
        text actual = {0};
        text_append(&actual, "", 0);
        run_case(line[0], input, length, &actual);
        cases++;
        checks++;
        if (strcmp(actual.data, second_tab + 1) != 0) {
            mismatches++;
            failures++;
            if (mismatches <= 5) {
                fprintf(stderr, "fixture %d (%c) mismatch\n  expected: %.300s\n  actual:   %.300s\n", cases, line[0],
                        second_tab + 1, actual.data);
            }
        }
        free(actual.data);
        free(input);
    }
    free(line);
    fclose(file);
    printf("protocol fixtures: %d cases, %d mismatches\n", cases, mismatches);
    CHECK(cases > 0);
}

/* ---- ported Rust unit tests ----------------------------------------------- */

static pam_value string_value(const char *s) {
    pam_value v;
    memset(&v, 0, sizeof(v));
    v.tag = PAM_VALUE_STRING;
    v.u.bytes = (const uint8_t *)s;
    v.length = (uint32_t)strlen(s);
    return v;
}

static pam_value bool_value(bool b) {
    pam_value v;
    memset(&v, 0, sizeof(v));
    v.tag = PAM_VALUE_BOOLEAN;
    v.boolean = b;
    return v;
}

/* A root Screen (1) with one Text (2). */
static void sample_tree(pam_tree *tree, pam_property *text_property, const char *value) {
    pam_tree_init(tree);
    tree->root = 1;
    pam_node root = {.id = 1, .parent = 0, .index = 0, .kind = PAM_KIND_SCREEN};
    text_property->key = PAM_PROP_TEXT;
    text_property->value = string_value(value);
    pam_node child = {.id = 2, .parent = 1, .index = 0, .kind = PAM_KIND_TEXT, .property_count = 1,
                      .property_capacity = 1, .properties = text_property};
    CHECK(pam_tree_insert(tree, &root, NULL));
    CHECK(pam_tree_insert(tree, &child, NULL));
    CHECK(pam_tree_finish(tree));
}

static bool error_is(const pam_protocol_error *error, const char *debug) {
    char buffer[256];
    pam_protocol_error_debug(error, buffer, sizeof(buffer));
    if (strcmp(buffer, debug) != 0) {
        fprintf(stderr, "  expected error %s, got %s\n", debug, buffer);
        return false;
    }
    return true;
}

#if PAM_ENGINE_DESKTOP
/* pam-desktop-wire: kinds 1..=32, core 1..=543, extension 1001..=1011 and
 * the desktop table 2001..=2052; product name in the error texts. */
static void test_enums_are_sequential_and_append_only(void) {
    for (uint32_t value = 1; value <= 32; value++) {
        CHECK(pam_node_kind_is_known(value));
    }
    CHECK(!pam_node_kind_is_known(33));
    for (uint32_t value = 1; value <= 543; value++) {
        CHECK(pam_prop_key_is_known(value));
    }
    for (uint32_t value = PAM_CORE_PROPERTY_LIMIT + 1; value < PAM_EXTENSION_BASE; value++) {
        CHECK(!pam_prop_key_is_known(value));
    }
    for (uint32_t value = PAM_EXTENSION_BASE; value <= 1011; value++) {
        CHECK(pam_prop_key_is_known(value));
    }
    for (uint32_t value = 1012; value < PAM_DESKTOP_BASE; value++) {
        CHECK(!pam_prop_key_is_known(value));
    }
    for (uint32_t value = PAM_DESKTOP_BASE; value <= PAM_DESKTOP_PROPERTY_CEILING; value++) {
        CHECK(pam_prop_key_is_known(value));
    }
    CHECK(!pam_prop_key_is_known(2053));
    CHECK(PAM_PROP_ON_KEY_DOWN == 2007);
    CHECK(PAM_PROP_CAPTURE_KEYS == 2017);
    CHECK(PAM_PROP_ON_TERMINAL_BELL == 2052);
    CHECK(PAM_KIND_TERMINAL == 32);
    char buffer[128];
    pam_protocol_error error = {PAM_ERR_INVALID_MAGIC, 0, 0, NULL};
    pam_protocol_error_display(&error, buffer, sizeof(buffer));
    CHECK(strcmp(buffer, "invalid Pam Desktop frame magic") == 0);
    error.code = PAM_ERR_UNSUPPORTED_VERSION;
    error.a = 9;
    pam_protocol_error_display(&error, buffer, sizeof(buffer));
    CHECK(strcmp(buffer, "unsupported Pam Desktop protocol version 9") == 0);
}
#else
static void test_enums_are_sequential_and_append_only(void) {
    for (uint32_t value = 1; value <= 31; value++) {
        CHECK(pam_node_kind_is_known(value));
    }
    CHECK(!pam_node_kind_is_known(32));
    for (uint32_t value = 1; value <= 543; value++) {
        CHECK(pam_prop_key_is_known(value));
    }
    CHECK(!pam_prop_key_is_known(544));
    for (uint32_t value = PAM_CORE_PROPERTY_LIMIT + 1; value < PAM_EXTENSION_BASE; value++) {
        CHECK(!pam_prop_key_is_known(value));
    }
    for (uint32_t value = PAM_EXTENSION_BASE; value <= 1043; value++) {
        CHECK(pam_prop_key_is_known(value));
    }
    CHECK(!pam_prop_key_is_known(1044));
    CHECK(PAM_PROP_LIST_FOLLOW_END_ON_RESIZE == 1001);
    CHECK(PAM_PROP_ON_MEDIA_TRACKS == 1041);
    CHECK(PAM_PROP_SENSITIVE == 1042);
    CHECK(PAM_PROP_SCROLL_DRIVER == 1043);
    CHECK(PAM_KIND_CANVAS == 31);
}
#endif

static void test_extension_properties_use_the_ordinary_u16_field(void) {
    pam_value value = bool_value(true);
    pam_mutation m = {.kind = PAM_MUTATION_UPDATE, .has_value = 1, .key = PAM_PROP_LIST_FOLLOW_END_ON_RESIZE, .id = 7};
    m.u.value = &value;
    pam_bytes bytes = {0};
    CHECK(pam_batch_encode_into(&bytes, &m, 1, NULL));
    const uint8_t needle[] = {0xE9, 0x03, 1, 4, 1};
    bool found = false;
    for (size_t i = 0; i + sizeof(needle) <= bytes.length; i++) {
        found |= memcmp(bytes.data + i, needle, sizeof(needle)) == 0;
    }
    CHECK(found);
    pam_batch batch;
    CHECK(pam_batch_decode(&batch, bytes.data, bytes.length, NULL));
    CHECK(batch.count == 1 && batch.mutations[0].key == 1001 && batch.mutations[0].u.value->boolean == 1);
    pam_batch_free(&batch);
    pam_bytes_free(&bytes);
}

static void test_batch_encoder_reuses_the_callers_allocation(void) {
    pam_mutation m = {.kind = PAM_MUTATION_SET_ROOT, .id = 7};
    pam_bytes output = {0};
    CHECK(pam_bytes_reserve(&output, 4096));
    CHECK(pam_batch_encode_into(&output, &m, 1, NULL));
    uint8_t *allocation = output.data;
    size_t capacity = output.capacity;
    CHECK(pam_batch_encode_into(&output, &m, 1, NULL));
    CHECK(output.data == allocation);
    CHECK(output.capacity == capacity);
    pam_bytes_free(&output);
}

static void test_tree_round_trip_is_lossless(void) {
    pam_property property;
    pam_tree tree, decoded;
    sample_tree(&tree, &property, "Pam Native");
    pam_bytes encoded = {0};
    CHECK(pam_tree_encode(&tree, &encoded, NULL));
    CHECK(pam_tree_decode(&decoded, encoded.data, encoded.length, NULL));
    CHECK(decoded.count == 2 && decoded.root == 1);
    const pam_value *v = pam_node_get(pam_tree_get(&decoded, 2), PAM_PROP_TEXT);
    pam_value expected = string_value("Pam Native");
    CHECK(v != NULL && pam_value_equal(v, &expected));
    pam_tree_free(&decoded);
    pam_tree_free(&tree);
    pam_bytes_free(&encoded);
}

static void test_handshake_negotiates_common_contract_and_fails_closed(void) {
    const char *capabilities[] = {"wire.binary.v1", "peer.future.v1"};
    pam_handshake peer = {1, 1, 2, capabilities, 2};
    pam_compatibility_report report = pam_negotiate(&peer);
    CHECK(report.status == PAM_COMPATIBLE);
    CHECK(report.protocol_version == 1);
    CHECK(report.capabilities == (1u << 4));
    const char *wire[] = {"wire.binary.v1"};
    const char *gpu[] = {"renderer.gpu.v1"};
    CHECK(pam_compatibility_require(report, wire, 1).status == PAM_COMPATIBLE);
    CHECK(pam_compatibility_require(report, gpu, 1).status == PAM_MISSING_CAPABILITY);
    pam_handshake abi = peer;
    abi.abi_version = 2;
    CHECK(pam_negotiate(&abi).status == PAM_ABI_MISMATCH);
    pam_handshake protocol = peer;
    protocol.minimum_protocol_version = 2;
    protocol.maximum_protocol_version = 3;
    CHECK(pam_negotiate(&protocol).status == PAM_PROTOCOL_MISMATCH);
}

static void test_producer_never_exceeds_native_host_property_limit(void) {
    pam_property properties[129];
    for (uint16_t i = 0; i < 129; i++) {
        properties[i].key = (uint16_t)(i + 1);
        properties[i].value = bool_value(true);
    }
    for (uint16_t count = 128; count <= 129; count++) {
        pam_tree tree;
        pam_tree_init(&tree);
        tree.root = 1;
        pam_node root = {.id = 1, .kind = PAM_KIND_SCREEN, .property_count = count, .property_capacity = count,
                         .properties = properties};
        CHECK(pam_tree_insert(&tree, &root, NULL));
        pam_bytes bytes = {0};
        pam_protocol_error error;
        bool encoded = pam_tree_encode(&tree, &bytes, &error);
        if (count == 128) {
            CHECK(encoded);
        } else {
            CHECK(!encoded && error_is(&error, "LimitExceeded(\"properties per node\")"));
        }
        pam_bytes_free(&bytes);
        pam_tree_free(&tree);
    }
}

static void test_producer_enforces_shared_property_byte_limit(void) {
    for (size_t size = PAM_MAX_VALUE_BYTES; size <= PAM_MAX_VALUE_BYTES + 1; size++) {
        char *big = malloc(size + 1);
        memset(big, 'a', size);
        big[size] = '\0';
        pam_property property;
        pam_tree tree;
        sample_tree(&tree, &property, big);
        pam_bytes bytes = {0};
        pam_protocol_error error;
        bool encoded = pam_tree_encode(&tree, &bytes, &error);
        if (size == PAM_MAX_VALUE_BYTES) {
            CHECK(encoded);
        } else {
            CHECK(!encoded && error_is(&error, "LimitExceeded(\"property bytes\")"));
        }
        pam_bytes_free(&bytes);
        pam_tree_free(&tree);
        free(big);
    }
}

static void test_decoder_rejects_malformed_utf8_text(void) {
    pam_property property;
    pam_tree tree, decoded;
    sample_tree(&tree, &property, "x");
    pam_bytes bytes = {0};
    CHECK(pam_tree_encode(&tree, &bytes, NULL));
    bytes.data[bytes.length - 1] = 0xff;
    pam_protocol_error error;
    CHECK(!pam_tree_decode(&decoded, bytes.data, bytes.length, &error) && error_is(&error, "InvalidUtf8"));
    pam_bytes_free(&bytes);
    pam_tree_free(&tree);
}

static void test_rejects_non_finite_properties(void) {
    pam_property property = {.key = PAM_PROP_WIDTH};
    property.value.tag = PAM_VALUE_FLOAT;
    property.value.u.number = 0.0 / 0.0;
    pam_tree tree;
    pam_tree_init(&tree);
    tree.root = 1;
    pam_node root = {.id = 1, .kind = PAM_KIND_SCREEN, .property_count = 1, .property_capacity = 1,
                     .properties = &property};
    CHECK(pam_tree_insert(&tree, &root, NULL));
    pam_bytes bytes = {0};
    pam_protocol_error error;
    CHECK(!pam_tree_encode(&tree, &bytes, &error) && error_is(&error, "InvalidFloat"));
    pam_tree_free(&tree);
    property.value.u.number = 1.0;
    pam_tree_init(&tree);
    tree.root = 1;
    CHECK(pam_tree_insert(&tree, &root, NULL));
    CHECK(pam_tree_encode(&tree, &bytes, NULL));
    double infinity = 1.0 / 0.0;
    memcpy(bytes.data + bytes.length - 8, &infinity, 8);
    pam_tree decoded;
    CHECK(!pam_tree_decode(&decoded, bytes.data, bytes.length, &error) && error_is(&error, "InvalidFloat"));
    pam_tree_free(&tree);
    pam_bytes_free(&bytes);
}

static void test_layout_origin_may_be_negative_but_size_must_be_finite_non_negative(void) {
    pam_mutation negative = {.kind = PAM_MUTATION_LAYOUT, .id = 2};
    negative.u.frame = (pam_layout){-34.0f, -200.0f, 390.0f, 200.0f};
    pam_bytes bytes = {0};
    CHECK(pam_batch_encode_into(&bytes, &negative, 1, NULL));
    char *hex = hex_string(bytes.data, bytes.length);
    CHECK(strcmp(hex, "504e4231010001000000050200000000000000000008c2000048c30000c34300004843") == 0);
    free(hex);
    float nan = 0.0f / 0.0f, inf = 1.0f / 0.0f;
    pam_layout invalid[] = {
        {nan, 0, 1, 1}, {0, -inf, 1, 1}, {0, 0, -1, 1}, {0, 0, 1, -0.01f}, {0, 0, inf, 1}, {0, 0, 1, nan},
    };
    for (size_t i = 0; i < sizeof(invalid) / sizeof(invalid[0]); i++) {
        pam_mutation m = {.kind = PAM_MUTATION_LAYOUT, .id = 7};
        m.u.frame = invalid[i];
        pam_protocol_error error;
        CHECK(!pam_batch_encode_into(&bytes, &m, 1, &error) && error_is(&error, "InvalidLayout(7)"));
        m.u.frame = (pam_layout){0, 0, 0, 0};
        CHECK(pam_batch_encode_into(&bytes, &m, 1, NULL));
        memcpy(bytes.data + bytes.length - 16, &invalid[i], 16);
        pam_batch batch;
        CHECK(!pam_batch_decode(&batch, bytes.data, bytes.length, &error) && error_is(&error, "InvalidLayout(7)"));
        CHECK(pam_layout_is_valid(pam_layout_sanitized(invalid[i])));
    }
    pam_layout kept = {-1.0e6f, -0.5f, 0.0f, 0.0f};
    CHECK(pam_layout_equal(pam_layout_sanitized(kept), kept));
    pam_bytes_free(&bytes);
}

static void test_v1_golden_frames_are_stable(void) {
    pam_tree tree;
    pam_tree_init(&tree);
    tree.root = 1;
    pam_node root = {.id = 1, .kind = PAM_KIND_SCREEN};
    CHECK(pam_tree_insert(&tree, &root, NULL));
    pam_bytes bytes = {0};
    CHECK(pam_tree_encode(&tree, &bytes, NULL));
    char *hex = hex_string(bytes.data, bytes.length);
    CHECK(strcmp(hex, "504e543101000100000000000000010000000100000000000000000000000000000000000000010000") == 0);
    free(hex);
    pam_tree_free(&tree);

    pam_patch_operation op = {.kind = PAM_PATCH_UPDATE, .id = 1, .key = PAM_PROP_TEXT};
    pam_patch patch = {.operations = &op, .count = 1};
    CHECK(pam_patch_encode(&patch, &bytes, NULL));
    hex = hex_string(bytes.data, bytes.length);
    CHECK(strcmp(hex, "504e5031010001000000030100000000000000010002") == 0);
    free(hex);

    pam_mutation set_root = {.kind = PAM_MUTATION_SET_ROOT, .id = 1};
    CHECK(pam_batch_encode_into(&bytes, &set_root, 1, NULL));
    hex = hex_string(bytes.data, bytes.length);
    CHECK(strcmp(hex, "504e4231010001000000060100000000000000") == 0);
    free(hex);
    pam_bytes_free(&bytes);
}

static void test_batch_round_trip_is_lossless(void) {
    pam_property property;
    pam_tree tree;
    sample_tree(&tree, &property, "Pam");
    pam_mutation mutations[3] = {
        {.kind = PAM_MUTATION_SET_ROOT, .id = 1},
        {.kind = PAM_MUTATION_CREATE, .id = 1},
        {.kind = PAM_MUTATION_LAYOUT, .id = 1},
    };
    mutations[1].u.node = pam_tree_get(&tree, 1);
    mutations[2].u.frame = (pam_layout){0, 0, 360, 800};
    pam_bytes bytes = {0}, again = {0};
    CHECK(pam_batch_encode_into(&bytes, mutations, 3, NULL));
    pam_batch batch;
    CHECK(pam_batch_decode(&batch, bytes.data, bytes.length, NULL));
    CHECK(batch.count == 3);
    CHECK(pam_batch_encode_into(&again, batch.mutations, batch.count, NULL));
    CHECK(again.length == bytes.length && memcmp(again.data, bytes.data, bytes.length) == 0);
    pam_batch_free(&batch);
    pam_bytes_free(&bytes);
    pam_bytes_free(&again);
    pam_tree_free(&tree);
}

static void test_patch_round_trip_is_lossless(void) {
    pam_patch_operation ops[5];
    memset(ops, 0, sizeof(ops));
    ops[0] = (pam_patch_operation){.kind = PAM_PATCH_UPDATE, .id = 2, .key = PAM_PROP_TEXT, .has_value = 1};
    ops[0].value = string_value("Updated");
    ops[1] = (pam_patch_operation){.kind = PAM_PATCH_UPDATE, .id = 2, .key = PAM_PROP_ENABLED};
    ops[2] = (pam_patch_operation){.kind = PAM_PATCH_CREATE, .id = 3};
    ops[2].node = (pam_node){.id = 3, .parent = 1, .index = 1, .kind = PAM_KIND_BUTTON};
    ops[3] = (pam_patch_operation){.kind = PAM_PATCH_MOVE, .id = 2, .parent = 1, .index = 1};
    ops[4] = (pam_patch_operation){.kind = PAM_PATCH_REMOVE, .id = 3};
    pam_patch patch = {.operations = ops, .count = 5};
    pam_bytes bytes = {0}, again = {0};
    CHECK(pam_patch_encode(&patch, &bytes, NULL));
    pam_patch decoded;
    CHECK(pam_patch_decode(&decoded, bytes.data, bytes.length, NULL));
    CHECK(decoded.count == 5 && !pam_patch_is_property_only(&decoded));
    CHECK(pam_patch_encode(&decoded, &again, NULL));
    CHECK(again.length == bytes.length && memcmp(again.data, bytes.data, bytes.length) == 0);
    pam_patch_free(&decoded);
    pam_bytes_free(&bytes);
    pam_bytes_free(&again);
}

static void test_rejects_cycles_and_trailing_data(void) {
    pam_property property;
    pam_tree tree;
    sample_tree(&tree, &property, "cycle");
    pam_tree_get(&tree, 1)->parent = 2;
    pam_protocol_error error;
    CHECK(!pam_tree_validate(&tree, &error) && error_is(&error, "RootHasParent"));
    pam_tree_free(&tree);

    sample_tree(&tree, &property, "extra");
    pam_bytes bytes = {0};
    CHECK(pam_tree_encode(&tree, &bytes, NULL));
    uint8_t zero = 0;
    CHECK(pam_bytes_reserve(&bytes, 1));
    bytes.data[bytes.length++] = zero;
    pam_tree decoded;
    CHECK(!pam_tree_decode(&decoded, bytes.data, bytes.length, &error) && error_is(&error, "TrailingBytes"));
    pam_bytes_free(&bytes);
    pam_tree_free(&tree);
}

static void test_node_put_and_tree_edits(void) {
    pam_property property;
    pam_tree tree;
    sample_tree(&tree, &property, "Pam");
    pam_node *text_node = pam_tree_get(&tree, 2);
    pam_value updated = string_value("Updated");
    pam_value previous;
    bool had;
    CHECK(pam_node_put(text_node, PAM_PROP_TEXT, &updated, &previous, &had) && had);
    pam_value_release(&previous);
    pam_value width = {.tag = PAM_VALUE_INTEGER};
    width.u.integer = 40;
    for (uint16_t key = 200; key < 260; key++) {
        CHECK(pam_node_put(text_node, key, &width, &previous, &had) && !had);
    }
    CHECK(text_node->property_count == 61);
    for (uint16_t i = 1; i < text_node->property_count; i++) {
        CHECK(text_node->properties[i - 1].key < text_node->properties[i].key);
    }
    CHECK(pam_node_put(text_node, 230, NULL, &previous, &had) && had);
    pam_value_release(&previous);
    CHECK(pam_node_get(text_node, 230) == NULL && text_node->property_count == 60);
    pam_tree clone;
    CHECK(pam_tree_clone(&clone, &tree));
    for (uint64_t id = 100; id > 2; id--) {
        pam_node node = {.id = id, .parent = 1, .index = (uint32_t)id, .kind = PAM_KIND_VIEW};
        CHECK(pam_tree_insert(&clone, &node, NULL));
    }
    for (uint64_t id = 3; id <= 100; id += 2) {
        CHECK(pam_tree_remove(&clone, id));
    }
    CHECK(!pam_tree_remove(&clone, 3));
    for (uint64_t id = 4; id <= 100; id += 2) {
        CHECK(pam_tree_get(&clone, id) != NULL && pam_tree_get(&clone, id)->id == id);
    }
    CHECK(pam_tree_finish(&clone) && pam_tree_validate(&clone, NULL));
    for (uint32_t i = 1; i < clone.count; i++) {
        CHECK(clone.nodes[i - 1].id < clone.nodes[i].id);
    }
    pam_tree_free(&clone);
    pam_tree_free(&tree);
}

int main(int argc, char **argv) {
    test_enums_are_sequential_and_append_only();
    test_extension_properties_use_the_ordinary_u16_field();
    test_batch_encoder_reuses_the_callers_allocation();
    test_tree_round_trip_is_lossless();
    test_handshake_negotiates_common_contract_and_fails_closed();
    test_producer_never_exceeds_native_host_property_limit();
    test_producer_enforces_shared_property_byte_limit();
    test_decoder_rejects_malformed_utf8_text();
    test_rejects_non_finite_properties();
    test_layout_origin_may_be_negative_but_size_must_be_finite_non_negative();
    test_v1_golden_frames_are_stable();
    test_batch_round_trip_is_lossless();
    test_patch_round_trip_is_lossless();
    test_rejects_cycles_and_trailing_data();
    test_node_put_and_tree_edits();
#if PAM_ENGINE_DESKTOP
    fixture_test(argc > 1 ? argv[1] : "tests/fixtures/desktop_wire_v1.tsv");
#else
    fixture_test(argc > 1 ? argv[1] : "tests/fixtures/protocol_v1.tsv");
#endif
    printf("protocol: %d checks, %d failures\n", checks, failures);
    return failures == 0 ? 0 : 1;
}
