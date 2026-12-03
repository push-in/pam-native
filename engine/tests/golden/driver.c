/* Golden driver: replays an engine script through the exported C ABI
 * (native/pam_native_engine.h only) and prints every result.
 *
 * It is linked against the reference engine to record outputs and against
 * the C engine to verify them, so the comparison happens at the ABI the
 * Android and iOS hosts use.
 *
 * Script lines (floats in C hex or decimal notation, ids in decimal):
 *   viewport W H            set_viewport
 *   insets L T R B          set_safe_area_insets
 *   policy N                set_surface_policy
 *   keyboard B              set_keyboard_inset
 *   surface_keyboard ID B   set_surface_keyboard_inset
 *   refresh HZ              set_refresh_rate
 *   switch W H              set_switch_size (process wide)
 *   text_scale S            set_text_scale
 *   measurer on|off         install/remove the deterministic fake measurer
 *   asset_root PATH         set_asset_root
 *   commit HEX              commit
 *   relayout W H            relayout
 *   relayout_metrics W H S  relayout_with_metrics
 *   remount                 remount
 *   child OWNER CHILD V     set_native_child_visibility
 *   invalidate              invalidate_text_measurements
 *   stats                   the deterministic stats fields
 *   new                     free the engine and start a new one
 * Lines starting with # are ignored. */
#define _POSIX_C_SOURCE 200809L
#include <inttypes.h>
#include <stdbool.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "pam_native_engine.h"

static void print_hex(const uint8_t *data, size_t length) {
    static const char digits[] = "0123456789abcdef";
    for (size_t i = 0; i < length; i++) {
        putchar(digits[data[i] >> 4]);
        putchar(digits[data[i] & 15]);
    }
}

static uint32_t f32_bits(float value) {
    uint32_t bits;
    memcpy(&bits, &value, sizeof(bits));
    return bits;
}

static uint64_t fnv(const uint8_t *data, size_t length) {
    uint64_t hash = 1469598103934665603ULL;
    for (size_t i = 0; i < length; i++) {
        hash = (hash ^ data[i]) * 1099511628211ULL;
    }
    return hash;
}

static int measure_calls = 0;

/* The x86-64 result of `(uint32_t)value` (truncate to int64, keep the low 32
 * bits; NaN and out-of-range give 0) without the undefined float-to-integer
 * cast, so every compiler and arm64 print what the recorded goldens hold. */
static uint32_t line_count(float value) {
    if (!(value > -9223372036854775808.0f && value < 9223372036854775808.0f)) {
        return 0;
    }
    return (uint32_t)(int64_t)value;
}

/* A deterministic stand-in for the platform measurer: every request field
 * changes the result, and every call is printed. */
static int32_t fake_measure(void *context, const PamTextMeasureRequest *r, PamTextMeasureResult *result) {
    (void)context;
    measure_calls++;
    uint64_t text_hash = fnv(r->text, r->text_length);
    printf("  measure node=%" PRIu64 " text=%016" PRIx64 "/%zu spans=%016" PRIx64 "/%zu family=%016" PRIx64
           "/%zu features=%016" PRIx64 "/%zu size=%08x scale=%08x spacing=%08x line=%08x avail=%08x weight=%u"
           " italic=%u pad=%u transform=%u break=%u hyph=%u res=%u lines=%u\n",
           r->node_id, text_hash, r->text_length, fnv(r->spans, r->spans_length), r->spans_length,
           fnv(r->font_family, r->font_family_length), r->font_family_length,
           fnv(r->font_features, r->font_features_length), r->font_features_length, f32_bits(r->font_size),
           f32_bits(r->font_scale), f32_bits(r->letter_spacing), f32_bits(r->line_height),
           f32_bits(r->available_width), r->font_weight, r->italic, r->include_font_padding, r->text_transform,
           r->break_strategy, r->hyphenation, r->reserved, r->max_lines);
    /* Code points, not bytes. */
    size_t characters = 0;
    for (size_t i = 0; i < r->text_length; i++) {
        characters += (r->text[i] & 0xC0) != 0x80;
    }
    if (text_hash % 23 == 0) {
        return 0; /* host declines: engine falls back to its estimate */
    }
    float advance = r->font_size * r->font_scale * 0.55f + r->letter_spacing + (float)(r->font_weight % 7) * 0.25f +
                    (r->italic ? 0.5f : 0.0f);
    float natural = (float)characters * advance;
    float width = natural < r->available_width ? natural : r->available_width;
    float line = r->line_height > 0.0f ? r->line_height : r->font_size * r->font_scale * 1.25f;
    float lines = width > 0.0f ? (float)line_count((natural + width - 0.001f) / width) : 1.0f;
    if (lines < 1.0f) {
        lines = 1.0f;
    }
    if (r->max_lines > 0 && lines > (float)r->max_lines) {
        lines = (float)r->max_lines;
    }
    result->width = width;
    result->height = lines * line + (r->include_font_padding ? 3.0f : 0.0f);
    result->first_baseline = text_hash % 5 == 0 ? (float)(1.0 / 0.0) : line * 0.8f;
    result->line_count = (uint32_t)lines;
    if (text_hash % 29 == 0) {
        result->width = -1.0f; /* invalid result: ignored by the engine */
    }
    return 1;
}

static void print_buffer(const char *op, PamStatus status, PamNativeBuffer buffer) {
    printf("%s %d ", op, (int)status);
    if (buffer.length > 0) {
        print_hex(buffer.data, buffer.length);
    } else {
        putchar('-');
    }
    putchar('\n');
    pam_native_buffer_free(buffer);
}

static uint8_t *unhex(const char *s, size_t *length) {
    size_t n = strlen(s) / 2;
    uint8_t *bytes = malloc(n + 1);
    if (bytes == NULL) {
        abort();
    }
    for (size_t i = 0; i < n; i++) {
        unsigned value;
        if (sscanf(s + 2 * i, "%2x", &value) != 1) {
            value = 0;
        }
        bytes[i] = (uint8_t)value;
    }
    *length = n;
    return bytes;
}

int main(int argc, char **argv) {
    FILE *input = argc > 1 ? fopen(argv[1], "rb") : stdin;
    if (input == NULL) {
        fprintf(stderr, "cannot open %s\n", argv[1]);
        return 2;
    }
    PamNativeEngineHandle *engine = pam_native_engine_new();
    char *line = NULL;
    size_t capacity = 0;
    ssize_t read;
    while ((read = getline(&line, &capacity, input)) > 0) {
        while (read > 0 && (line[read - 1] == '\n' || line[read - 1] == '\r')) {
            line[--read] = '\0';
        }
        if (read == 0 || line[0] == '#') {
            continue;
        }
        char op[32] = {0};
        int consumed = 0;
        if (sscanf(line, "%31s %n", op, &consumed) < 1) {
            continue;
        }
        const char *args = line + consumed;
        PamNativeBuffer buffer = {0};
        PamStatus status;
        uint8_t changed = 7;
        if (strcmp(op, "viewport") == 0) {
            float w = 0, h = 0;
            sscanf(args, "%f %f", &w, &h);
            printf("viewport %d\n", (int)pam_native_engine_set_viewport(engine, w, h));
        } else if (strcmp(op, "insets") == 0) {
            float l = 0, t = 0, r = 0, b = 0;
            sscanf(args, "%f %f %f %f", &l, &t, &r, &b);
            printf("insets %d\n", (int)pam_native_engine_set_safe_area_insets(engine, l, t, r, b));
        } else if (strcmp(op, "policy") == 0) {
            unsigned policy = 0;
            sscanf(args, "%u", &policy);
            status = pam_native_engine_set_surface_policy(engine, policy, &changed);
            printf("policy %d %u\n", (int)status, changed);
        } else if (strcmp(op, "keyboard") == 0) {
            float b = 0;
            sscanf(args, "%f", &b);
            status = pam_native_engine_set_keyboard_inset(engine, b, &changed);
            printf("keyboard %d %u\n", (int)status, changed);
        } else if (strcmp(op, "surface_keyboard") == 0) {
            unsigned long long id = 0;
            float b = 0;
            sscanf(args, "%llu %f", &id, &b);
            status = pam_native_engine_set_surface_keyboard_inset(engine, (uint64_t)id, b, &changed);
            printf("surface_keyboard %d %u\n", (int)status, changed);
        } else if (strcmp(op, "refresh") == 0) {
            double hz = 0;
            sscanf(args, "%lf", &hz);
            printf("refresh %d\n", (int)pam_native_engine_set_refresh_rate(engine, hz));
        } else if (strcmp(op, "switch") == 0) {
            float w = 0, h = 0;
            sscanf(args, "%f %f", &w, &h);
            printf("switch %d\n", (int)pam_native_engine_set_switch_size(w, h));
        } else if (strcmp(op, "text_scale") == 0) {
            float s = 0;
            sscanf(args, "%f", &s);
            printf("text_scale %d\n", (int)pam_native_engine_set_text_scale(engine, s));
        } else if (strcmp(op, "measurer") == 0) {
            bool on = strncmp(args, "on", 2) == 0;
            printf("measurer %d\n", (int)pam_native_engine_set_text_measurer(engine, on ? fake_measure : NULL, NULL));
        } else if (strcmp(op, "asset_root") == 0) {
            printf("asset_root %d\n",
                   (int)pam_native_engine_set_asset_root(engine, (const uint8_t *)args, strlen(args)));
        } else if (strcmp(op, "commit") == 0) {
            size_t length;
            uint8_t *frame = unhex(args, &length);
            status = pam_native_engine_commit(engine, frame, length, &buffer);
            free(frame);
            print_buffer("commit", status, buffer);
            if (status != PAM_STATUS_SUCCESS) {
                PamNativeBuffer error = {0};
                pam_native_engine_last_error(engine, &error);
                printf("error %.*s\n", (int)error.length, error.length ? (const char *)error.data : "");
                pam_native_buffer_free(error);
            }
        } else if (strcmp(op, "relayout") == 0) {
            float w = 0, h = 0;
            sscanf(args, "%f %f", &w, &h);
            print_buffer("relayout", pam_native_engine_relayout(engine, w, h, &buffer), buffer);
        } else if (strcmp(op, "relayout_metrics") == 0) {
            float w = 0, h = 0, s = 0;
            sscanf(args, "%f %f %f", &w, &h, &s);
            print_buffer("relayout_metrics", pam_native_engine_relayout_with_metrics(engine, w, h, s, &buffer), buffer);
        } else if (strcmp(op, "remount") == 0) {
            print_buffer("remount", pam_native_engine_remount(engine, &buffer), buffer);
        } else if (strcmp(op, "child") == 0) {
            unsigned long long owner = 0, child = 0;
            unsigned visible = 0;
            sscanf(args, "%llu %llu %u", &owner, &child, &visible);
            status = pam_native_engine_set_native_child_visibility(engine, (uint64_t)owner, (uint64_t)child,
                                                                    (uint8_t)visible, &buffer);
            print_buffer("child", status, buffer);
        } else if (strcmp(op, "invalidate") == 0) {
            printf("invalidate %d\n", (int)pam_native_engine_invalidate_text_measurements(engine));
        } else if (strcmp(op, "stats") == 0) {
            PamNativeStats s;
            memset(&s, 0, sizeof(s));
            status = pam_native_engine_stats(engine, &s);
            printf("stats %d commits=%" PRIu64 " nodes=%" PRIu64 " created=%" PRIu64 " removed=%" PRIu64
                   " updated=%" PRIu64 " retained=%" PRIu64 " full=%" PRIu64 " patch=%" PRIu64 " in=%" PRIu64
                   " out=%" PRIu64 " coalesced=%" PRIu64 " frames=%" PRIu64 " reuses=%" PRIu64 "\n",
                   (int)status, s.commits, s.nodes, s.created, s.removed, s.updated, s.retained_bytes,
                   s.full_commits, s.patch_commits, s.input_bytes, s.output_bytes, s.coalesced_commands,
                   s.measured_frames, s.buffer_reuses);
        } else if (strcmp(op, "new") == 0) {
            pam_native_engine_free(engine);
            engine = pam_native_engine_new();
            printf("new\n");
        } else {
            printf("unknown %s\n", op);
        }
    }
    printf("measure_calls %d\n", measure_calls);
    free(line);
    pam_native_engine_free(engine);
    if (input != stdin) {
        fclose(input);
    }
    return 0;
}
