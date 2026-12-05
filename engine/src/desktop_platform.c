/* File-system helpers of the desktop profile (std::path / std::fs). */
#if !defined(_WIN32)
#define _POSIX_C_SOURCE 200809L
#endif
#include "engine_internal.h"

#if PAM_ENGINE_DESKTOP

#include <stdlib.h>
#include <string.h>

#if defined(_WIN32)
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>

static wchar_t *widen(const char *utf8) {
    int n = MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, utf8, -1, NULL, 0);
    if (n <= 0) {
        return NULL;
    }
    wchar_t *wide = malloc((size_t)n * sizeof(wchar_t));
    if (wide != NULL && MultiByteToWideChar(CP_UTF8, MB_ERR_INVALID_CHARS, utf8, -1, wide, n) != n) {
        free(wide);
        wide = NULL;
    }
    return wide;
}

/* std::fs::canonicalize on Windows: GetFinalPathNameByHandleW of the opened
 * path (symlinks and junctions resolved, `\\?\` form), as UTF-8. */
char *pam_desktop_canonical_path(const char *path) {
    wchar_t *wide = widen(path);
    if (wide == NULL) {
        return NULL;
    }
    HANDLE file = CreateFileW(wide, 0, FILE_SHARE_READ | FILE_SHARE_WRITE | FILE_SHARE_DELETE, NULL, OPEN_EXISTING,
                              FILE_FLAG_BACKUP_SEMANTICS, NULL);
    free(wide);
    if (file == INVALID_HANDLE_VALUE) {
        return NULL;
    }
    char *out = NULL;
    DWORD n = GetFinalPathNameByHandleW(file, NULL, 0, FILE_NAME_NORMALIZED);
    wchar_t *final = n > 0 ? malloc(((size_t)n + 1) * sizeof(wchar_t)) : NULL;
    if (final != NULL) {
        DWORD written = GetFinalPathNameByHandleW(file, final, n + 1, FILE_NAME_NORMALIZED);
        if (written > 0 && written <= n) {
            int bytes = WideCharToMultiByte(CP_UTF8, 0, final, -1, NULL, 0, NULL, NULL);
            out = bytes > 0 ? malloc((size_t)bytes) : NULL;
            if (out != NULL && WideCharToMultiByte(CP_UTF8, 0, final, -1, out, bytes, NULL, NULL) != bytes) {
                free(out);
                out = NULL;
            }
        }
        free(final);
    }
    CloseHandle(file);
    return out;
}

bool pam_desktop_is_regular_file(const char *path) {
    wchar_t *wide = widen(path);
    if (wide == NULL) {
        return false;
    }
    DWORD attributes = GetFileAttributesW(wide);
    free(wide);
    return attributes != INVALID_FILE_ATTRIBUTES && (attributes & FILE_ATTRIBUTE_DIRECTORY) == 0;
}
#else
#include <sys/stat.h>

/* Path::is_file: follows symlinks. */
bool pam_desktop_is_regular_file(const char *path) {
    struct stat info;
    return stat(path, &info) == 0 && S_ISREG(info.st_mode);
}
#endif

#endif
