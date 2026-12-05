/* POSIX getline for the test programs on Windows (MSVC CRT and MinGW lack
 * it); elsewhere the C library's. */
#ifndef PAM_PORTABLE_GETLINE_H
#define PAM_PORTABLE_GETLINE_H

#if defined(_WIN32)
#include <stdio.h>
#include <stdlib.h>

typedef long long pam_ssize_t;

static pam_ssize_t pam_getline(char **line, size_t *capacity, FILE *stream) {
    if (*line == NULL || *capacity == 0) {
        *capacity = 256;
        *line = malloc(*capacity);
        if (*line == NULL) {
            return -1;
        }
    }
    size_t length = 0;
    int c;
    while ((c = fgetc(stream)) != EOF) {
        if (length + 2 > *capacity) {
            size_t next = *capacity * 2;
            char *grown = realloc(*line, next);
            if (grown == NULL) {
                return -1;
            }
            *line = grown;
            *capacity = next;
        }
        (*line)[length++] = (char)c;
        if (c == '\n') {
            break;
        }
    }
    if (length == 0) {
        return -1;
    }
    (*line)[length] = '\0';
    return (pam_ssize_t)length;
}
#define getline pam_getline
#endif

#endif
