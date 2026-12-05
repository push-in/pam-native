/* pam-native-layout: engine layout queries for the PHP developer CLI.
 *
 *   pam-native-layout safe-area-lint WIDTH HEIGHT POLICY AUTOMATIC LEFT TOP RIGHT BOTTOM FRAME...
 *
 * Floats are the hexadecimal bits of the f32 values (the CLI parses them like
 * Rust); POLICY is 0 in-window, 1 system windows, 2 edge-to-edge; AUTOMATIC is
 * 1 or 0 (--explicit-only). Each FRAME file is committed in order. Output, one
 * record per line, strings hex-encoded:
 *
 *   error STAGE DEBUG          (stage 1 viewport, 2 insets, 3 frame, 4 memory)
 *   violation ID NODE_KIND CONTENT_KIND EDGE INTRUSION_BITS TEST_ID LABEL
 *
 * NODE_KIND and CONTENT_KIND are the Rust Debug names; TEST_ID and LABEL are
 * "-" when absent. Exit status 0 when the lint ran, 2 on usage or I/O errors.
 *
 * Build: make -C engine tools (or cc with the engine sources, as the CLI does).
 */
#include <errno.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "engine_internal.h"

static const char *node_kind_name(uint8_t kind) {
    switch (kind) {
#define PAM_KIND_NAME(value, name) \
    case value: return name;
        PAM_NATIVE_KIND_NAMES(PAM_KIND_NAME)
#undef PAM_KIND_NAME
    default: return "Unknown";
    }
}

static const char *content_kind_name(uint8_t kind) {
    static const char *const names[] = {"Text", "Interactive", "ScrollEnd"};
    return kind < 3 ? names[kind] : "Unknown";
}

static void print_hex(const char *text, size_t length) {
    if (length == 0) {
        fputs("\"\"", stdout);
        return;
    }
    for (size_t i = 0; i < length; i++) {
        printf("%02x", (unsigned char)text[i]);
    }
}

static int parse_bits(const char *text, float *value) {
    char *end = NULL;
    errno = 0;
    unsigned long bits = strtoul(text, &end, 16);
    if (errno != 0 || end == text || *end != '\0' || bits > 0xFFFFFFFFul) {
        return 0;
    }
    uint32_t raw = (uint32_t)bits;
    memcpy(value, &raw, sizeof(raw));
    return 1;
}

static uint8_t *read_file(const char *path, size_t *length) {
    FILE *file = fopen(path, "rb");
    if (file == NULL) {
        return NULL;
    }
    size_t capacity = 4096;
    size_t used = 0;
    uint8_t *data = malloc(capacity);
    while (data != NULL) {
        size_t read = fread(data + used, 1, capacity - used, file);
        used += read;
        if (used < capacity) {
            break;
        }
        uint8_t *grown = realloc(data, capacity * 2);
        if (grown == NULL) {
            free(data);
            data = NULL;
            break;
        }
        data = grown;
        capacity *= 2;
    }
    int failed = ferror(file);
    fclose(file);
    if (failed) {
        free(data);
        return NULL;
    }
    *length = used;
    return data;
}

int main(int argc, char **argv) {
    if (argc < 11 || strcmp(argv[1], "safe-area-lint") != 0) {
        fputs("usage: pam-native-layout safe-area-lint WIDTH HEIGHT POLICY AUTOMATIC LEFT TOP RIGHT BOTTOM FRAME...\n",
              stderr);
        return 2;
    }
    float width;
    float height;
    float insets[4];
    if (!parse_bits(argv[2], &width) || !parse_bits(argv[3], &height) || !parse_bits(argv[6], &insets[0]) ||
        !parse_bits(argv[7], &insets[1]) || !parse_bits(argv[8], &insets[2]) || !parse_bits(argv[9], &insets[3])) {
        fputs("pam-native-layout: floats must be hexadecimal f32 bits\n", stderr);
        return 2;
    }
    uint32_t policy = (uint32_t)strtoul(argv[4], NULL, 10);
    if (policy > PAM_SURFACE_EDGE_TO_EDGE_WINDOWS) {
        fputs("pam-native-layout: unknown surface policy\n", stderr);
        return 2;
    }
    bool automatic = strcmp(argv[5], "0") != 0;
    size_t frame_count = (size_t)(argc - 10);
    const uint8_t **frames = calloc(frame_count, sizeof(*frames));
    size_t *lengths = calloc(frame_count, sizeof(*lengths));
    if (frames == NULL || lengths == NULL) {
        fputs("pam-native-layout: out of memory\n", stderr);
        return 2;
    }
    for (size_t i = 0; i < frame_count; i++) {
        frames[i] = read_file(argv[10 + i], &lengths[i]);
        if (frames[i] == NULL) {
            fprintf(stderr, "pam-native-layout: cannot read %s\n", argv[10 + i]);
            return 2;
        }
    }
    pam_safe_area_lint_result result;
    if (!pam_engine_lint_safe_area(frames, lengths, frame_count, width, height, policy, insets, automatic,
                                   &result)) {
        printf("error %d ", result.stage);
        print_hex(result.error, strlen(result.error));
        putchar('\n');
    } else {
        for (size_t i = 0; i < result.count; i++) {
            const pam_safe_area_violation *violation = &result.violations[i];
            uint32_t bits;
            memcpy(&bits, &violation->intrusion, sizeof(bits));
            printf("violation %llu %s %s %u %08x ", (unsigned long long)violation->node,
                   node_kind_name(result.node_kinds[i]), content_kind_name(violation->kind), violation->edge, bits);
            if (violation->has_test_id) {
                print_hex(violation->test_id, strlen(violation->test_id));
            } else {
                putchar('-');
            }
            putchar(' ');
            if (violation->has_label) {
                print_hex(violation->label, strlen(violation->label));
            } else {
                putchar('-');
            }
            putchar('\n');
        }
        free(result.violations);
        free(result.node_kinds);
    }
    for (size_t i = 0; i < frame_count; i++) {
        free((void *)frames[i]);
    }
    free(frames);
    free(lengths);
    return ferror(stdout) ? 2 : 0;
}
