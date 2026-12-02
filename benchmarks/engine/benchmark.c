/* Engine performance contract: the scenarios, budgets and output of the former
 * Rust example (crates/pam-native-engine/examples/benchmark.rs), run through
 * the exported ABI of the C engine (native/pam_native_engine.h).
 *
 *   full-tree       a 250-node tree (Screen + 249 Text rows) committed 2,000
 *                   times, alternating the first row's text between A and B
 *   property-patch  a one-property PNP1 patch of that row committed 2,000
 *                   times on a fresh engine
 *
 * `--check` fails when the mean or p99 commit time exceeds its budget
 * (PAM_PERF_ENGINE_{FULL_TREE,PATCH}{,_P99}_NS, defaults 1/0.5/2/1 ms).
 * `--frames` prints the four input frames as hex and exits (the frames are
 * byte-identical to the Rust example's). Build: scripts/build-performance.sh. */
#define _POSIX_C_SOURCE 199309L

#include <inttypes.h>
#include <stdbool.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <time.h>

#include "pam_native_engine.h"
#include "pam_native_protocol.h"

#define NODE_COUNT 250u
#define ITERATIONS 2000u

#define DEFAULT_FULL_TREE_BUDGET_NS 1000000ull
#define DEFAULT_PATCH_BUDGET_NS 500000ull
#define DEFAULT_FULL_TREE_P99_BUDGET_NS 2000000ull
#define DEFAULT_PATCH_P99_BUDGET_NS 1000000ull

static void die(const char *message) {
    fprintf(stderr, "benchmark: %s\n", message);
    exit(1);
}

static pam_value string_value(const char *text) {
    pam_value value;
    memset(&value, 0, sizeof(value));
    value.tag = PAM_VALUE_STRING;
    value.length = (uint32_t)strlen(text);
    value.u.bytes = (const uint8_t *)text;
    return value;
}

static pam_bytes frame(const char *label) {
    pam_tree tree;
    pam_protocol_error error;
    pam_tree_init(&tree);
    tree.root = 1;
    pam_node node;
    memset(&node, 0, sizeof(node));
    node.id = 1;
    node.kind = PAM_KIND_SCREEN;
    if (!pam_tree_insert(&tree, &node, &error)) {
        die("cannot build the benchmark tree");
    }
    char row[32];
    for (uint64_t id = 2; id <= NODE_COUNT; id++) {
        if (id == 2) {
            snprintf(row, sizeof(row), "%s", label);
        } else {
            snprintf(row, sizeof(row), "Static row %" PRIu64, id);
        }
        pam_property property = {.key = PAM_PROP_TEXT, .value = string_value(row)};
        memset(&node, 0, sizeof(node));
        node.id = id;
        node.parent = 1;
        node.index = (uint32_t)(id - 2);
        node.kind = PAM_KIND_TEXT;
        node.property_count = 1;
        node.property_capacity = 1;
        node.properties = &property;
        if (!pam_tree_insert(&tree, &node, &error)) {
            die("cannot build the benchmark tree");
        }
    }
    pam_bytes encoded = {0};
    if (!pam_tree_finish(&tree) || !pam_tree_encode(&tree, &encoded, &error)) {
        die("invalid benchmark tree");
    }
    pam_tree_free(&tree);
    return encoded;
}

static pam_bytes patch(const char *label) {
    pam_patch_operation operation;
    memset(&operation, 0, sizeof(operation));
    operation.kind = PAM_PATCH_UPDATE;
    operation.id = 2;
    operation.key = PAM_PROP_TEXT;
    operation.has_value = 1;
    operation.value = string_value(label);
    pam_patch value;
    pam_patch_init(&value);
    value.operations = &operation;
    value.count = 1;
    value.capacity = 1;
    pam_bytes encoded = {0};
    pam_protocol_error error;
    if (!pam_patch_encode(&value, &encoded, &error)) {
        die("invalid patch");
    }
    return encoded;
}

static uint64_t now_ns(void) {
    struct timespec time;
    clock_gettime(CLOCK_MONOTONIC, &time);
    return (uint64_t)time.tv_sec * 1000000000ull + (uint64_t)time.tv_nsec;
}

static int compare_u64(const void *left, const void *right) {
    uint64_t a = *(const uint64_t *)left;
    uint64_t b = *(const uint64_t *)right;
    return (a > b) - (a < b);
}

/* Nearest rank, as the Rust example: index ceil(len * p / 100) - 1. */
static uint64_t percentile(const uint64_t *sorted, size_t length, size_t percentile) {
    size_t rank = (length * percentile + 99) / 100;
    size_t index = rank > 0 ? rank - 1 : 0;
    return sorted[index < length ? index : length - 1];
}

static uint64_t budget(const char *name, uint64_t fallback) {
    const char *value = getenv(name);
    if (value == NULL || *value == '\0') {
        return fallback;
    }
    char *end = NULL;
    unsigned long long parsed = strtoull(value, &end, 10);
    return end != NULL && *end == '\0' && value[0] != '-' ? (uint64_t)parsed : fallback;
}

typedef struct result {
    uint64_t total_ns;
    uint64_t mean_ns;
    uint64_t p50_ns;
    uint64_t p95_ns;
    uint64_t p99_ns;
    size_t output_bytes;
} result;

/* Commits `warm_up`, then ITERATIONS commits alternating inputs[0] and
 * inputs[1]; each sample times one commit, the total also covers returning
 * the output buffer (the Rust example dropped its Vec there). */
static result run(const pam_bytes *warm_up, const pam_bytes inputs[2], const char *name) {
    static uint64_t samples[ITERATIONS];
    PamNativeEngineHandle *engine = pam_native_engine_new();
    if (engine == NULL) {
        die("cannot create the engine");
    }
    PamNativeBuffer output;
    if (pam_native_engine_commit(engine, warm_up->data, warm_up->length, &output) != PAM_STATUS_SUCCESS) {
        die("warm-up commit failed");
    }
    pam_native_buffer_free(output);
    result outcome = {0};
    uint64_t started = now_ns();
    for (uint32_t iteration = 0; iteration < ITERATIONS; iteration++) {
        const pam_bytes *input = &inputs[iteration & 1u];
        uint64_t sample_started = now_ns();
        PamStatus status = pam_native_engine_commit(engine, input->data, input->length, &output);
        samples[iteration] = now_ns() - sample_started;
        if (status != PAM_STATUS_SUCCESS) {
            fprintf(stderr, "benchmark: %s commit failed with status %d\n", name, (int)status);
            exit(1);
        }
        outcome.output_bytes += output.length;
        pam_native_buffer_free(output);
    }
    outcome.total_ns = now_ns() - started;
    outcome.mean_ns = outcome.total_ns / ITERATIONS;
    qsort(samples, ITERATIONS, sizeof(samples[0]), compare_u64);
    outcome.p50_ns = percentile(samples, ITERATIONS, 50);
    outcome.p95_ns = percentile(samples, ITERATIONS, 95);
    outcome.p99_ns = percentile(samples, ITERATIONS, 99);
    pam_native_engine_free(engine);
    printf("%s: nodes=%u iterations=%u total_ms=%.3f ns_per_commit=%" PRIu64 " p50_ns=%" PRIu64
           " p95_ns=%" PRIu64 " p99_ns=%" PRIu64 " output_bytes=%zu\n",
           name, NODE_COUNT, ITERATIONS, (double)outcome.total_ns / 1e6, outcome.mean_ns, outcome.p50_ns,
           outcome.p95_ns, outcome.p99_ns, outcome.output_bytes);
    return outcome;
}

static void print_hex(const char *name, const pam_bytes *bytes) {
    printf("%s ", name);
    for (size_t i = 0; i < bytes->length; i++) {
        printf("%02x", bytes->data[i]);
    }
    printf("\n");
}

int main(int argc, char **argv) {
    bool check = false;
    bool frames_only = false;
    for (int i = 1; i < argc; i++) {
        if (strcmp(argv[i], "--check") == 0) {
            check = true;
        } else if (strcmp(argv[i], "--frames") == 0) {
            frames_only = true;
        }
    }
    pam_bytes frames[2] = {frame("A"), frame("B")};
    pam_bytes patches[2] = {patch("A"), patch("B")};
    if (frames_only) {
        print_hex("frame-A", &frames[0]);
        print_hex("frame-B", &frames[1]);
        print_hex("patch-A", &patches[0]);
        print_hex("patch-B", &patches[1]);
        return 0;
    }

    result full_tree = run(&frames[0], frames, "full-tree");
    result property_patch = run(&frames[0], patches, "property-patch");

    int status = 0;
    if (check) {
        uint64_t full_tree_budget = budget("PAM_PERF_ENGINE_FULL_TREE_NS", DEFAULT_FULL_TREE_BUDGET_NS);
        uint64_t patch_budget = budget("PAM_PERF_ENGINE_PATCH_NS", DEFAULT_PATCH_BUDGET_NS);
        uint64_t full_tree_p99_budget = budget("PAM_PERF_ENGINE_FULL_TREE_P99_NS", DEFAULT_FULL_TREE_P99_BUDGET_NS);
        uint64_t patch_p99_budget = budget("PAM_PERF_ENGINE_PATCH_P99_NS", DEFAULT_PATCH_P99_BUDGET_NS);
        char failures[512] = "";
        size_t used = 0;
#define FAILURE(...)                                                                                 \
    used += (size_t)snprintf(failures + used, sizeof(failures) - used, "%s", used > 0 ? ", " : ""); \
    used += (size_t)snprintf(failures + used, sizeof(failures) - used, __VA_ARGS__)
        if (full_tree.mean_ns > full_tree_budget) {
            FAILURE("full-tree %" PRIu64 "ns exceeds %" PRIu64 "ns", full_tree.mean_ns, full_tree_budget);
        }
        if (property_patch.mean_ns > patch_budget) {
            FAILURE("property-patch %" PRIu64 "ns exceeds %" PRIu64 "ns", property_patch.mean_ns, patch_budget);
        }
        if (full_tree.p99_ns > full_tree_p99_budget) {
            FAILURE("full-tree p99 %" PRIu64 "ns exceeds %" PRIu64 "ns", full_tree.p99_ns, full_tree_p99_budget);
        }
        if (property_patch.p99_ns > patch_p99_budget) {
            FAILURE("property-patch p99 %" PRIu64 "ns exceeds %" PRIu64 "ns", property_patch.p99_ns, patch_p99_budget);
        }
#undef FAILURE
        if (used > 0) {
            fprintf(stderr, "PAM engine performance contract failed: %s\n", failures);
            status = 1;
        } else {
            printf("performance-contract: passed full_tree_budget_ns=%" PRIu64 " full_tree_p99_budget_ns=%" PRIu64
                   " patch_budget_ns=%" PRIu64 " patch_p99_budget_ns=%" PRIu64 "\n",
                   full_tree_budget, full_tree_p99_budget, patch_budget, patch_p99_budget);
        }
    }
    for (size_t i = 0; i < 2; i++) {
        pam_bytes_free(&frames[i]);
        pam_bytes_free(&patches[i]);
    }
    return status;
}
