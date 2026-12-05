/* Unicode case mapping parity with Rust's str::to_lowercase/to_uppercase over
 * fixtures/unicode_case.tsv (input, lower, upper as UTF-8 hex, from Rust). */
#define _POSIX_C_SOURCE 200809L
#include "unicode.h"

#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include "portable_getline.h"

static void to_hex(const pam_bytes *bytes, char *out) {
    for (size_t i = 0; i < bytes->length; i++) {
        sprintf(out + 2 * i, "%02x", bytes->data[i]);
    }
    out[2 * bytes->length] = '\0';
}

int main(int argc, char **argv) {
    FILE *file = fopen(argc > 1 ? argv[1] : "tests/fixtures/unicode_case.tsv", "rb");
    if (file == NULL) {
        fprintf(stderr, "missing fixture\n");
        return 1;
    }
    char *line = NULL;
    size_t capacity = 0;
    int cases = 0, failures = 0;
    while (getline(&line, &capacity, file) > 0) {
        char *input = strtok(line, "\t\n");
        char *lower = strtok(NULL, "\t\n");
        char *upper = strtok(NULL, "\t\n");
        if (input == NULL) {
            continue;
        }
        size_t n = strlen(input) / 2;
        uint8_t *text = malloc(n + 1);
        for (size_t i = 0; i < n; i++) {
            unsigned v;
            sscanf(input + 2 * i, "%2x", &v);
            text[i] = (uint8_t)v;
        }
        pam_bytes out = {0};
        char *hex = malloc(n * 6 + 8);
        pam_str_to_lower(text, n, &out);
        to_hex(&out, hex);
        if (strcmp(hex, lower ? lower : "") != 0) {
            failures++;
            if (failures < 5) fprintf(stderr, "lower %s: %s != %s\n", input, hex, lower);
        }
        out.length = 0;
        pam_str_to_upper(text, n, &out);
        to_hex(&out, hex);
        if (strcmp(hex, upper ? upper : "") != 0) {
            failures++;
            if (failures < 5) fprintf(stderr, "upper %s: %s != %s\n", input, hex, upper);
        }
        pam_bytes_free(&out);
        free(hex);
        free(text);
        cases++;
    }
    free(line);
    fclose(file);
    printf("unicode: %d cases, %d failures\n", cases, failures);
    return failures == 0 && cases > 0 ? 0 : 1;
}
