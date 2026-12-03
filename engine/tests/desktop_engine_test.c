/* Desktop profile unit tests: ports of the pam-desktop-engine Rust tests that
 * the golden scripts cannot reach (font_family.rs, font_metrics.rs). */
#define _XOPEN_SOURCE 700 /* realpath (XSI), mkdtemp, symlink */
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#if defined(_WIN32)
#include <direct.h>
#include <io.h>
#include <process.h>
#else
#include <unistd.h>
#endif

#include "engine_internal.h"

static int failures = 0;
static int checks = 0;
#define CHECK(cond)                                                                \
    do {                                                                           \
        checks++;                                                                  \
        if (!(cond)) {                                                             \
            failures++;                                                            \
            fprintf(stderr, "%s:%d: check failed: %s\n", __FILE__, __LINE__, #cond); \
        }                                                                          \
    } while (0)

static bool family_is(const PamDesktopFontFamily *family, PamDesktopFontFamilyKind kind, const char *name) {
    if (family->kind != kind) {
        return false;
    }
    if (name == NULL) {
        return family->name == NULL;
    }
    return family->name_length == strlen(name) && memcmp(family->name, name, family->name_length) == 0;
}

static void test_lists_keep_their_order_and_map_the_generic_families(void) {
    const char *list = "\"Segoe UI\", system-ui, -apple-system, BlinkMacSystemFont, ui-monospace, "
                       "Menlo, monospace, serif, ui-rounded, asset://fonts/Inter.ttf, , sans-serif";
    struct {
        PamDesktopFontFamilyKind kind;
        const char *name;
    } expected[] = {
        {PAM_DESKTOP_FONT_FAMILY_NAMED, "Segoe UI"},
        {PAM_DESKTOP_FONT_FAMILY_SYSTEM_UI, NULL},
        {PAM_DESKTOP_FONT_FAMILY_NAMED, "-apple-system"},
#if defined(__APPLE__)
        {PAM_DESKTOP_FONT_FAMILY_SYSTEM_UI, NULL},
#else
        {PAM_DESKTOP_FONT_FAMILY_NAMED, "BlinkMacSystemFont"},
#endif
        {PAM_DESKTOP_FONT_FAMILY_NAMED, "ui-monospace"},
        {PAM_DESKTOP_FONT_FAMILY_NAMED, "Menlo"},
        {PAM_DESKTOP_FONT_FAMILY_MONOSPACE, NULL},
        {PAM_DESKTOP_FONT_FAMILY_SERIF, NULL},
        {PAM_DESKTOP_FONT_FAMILY_NAMED, "ui-rounded"},
        {PAM_DESKTOP_FONT_FAMILY_ASSET, "asset://fonts/Inter.ttf"},
        {PAM_DESKTOP_FONT_FAMILY_SYSTEM_UI, NULL},
    };
    size_t cursor = 0, count = 0;
    PamDesktopFontFamily family;
    while (pam_desktop_font_family_next((const uint8_t *)list, strlen(list), &cursor, &family)) {
        CHECK(count < sizeof(expected) / sizeof(expected[0]));
        if (count < sizeof(expected) / sizeof(expected[0])) {
            CHECK(family_is(&family, expected[count].kind, expected[count].name));
        }
        count++;
    }
    CHECK(count == sizeof(expected) / sizeof(expected[0]));
    const uint8_t *asset;
    size_t asset_length;
    CHECK(pam_desktop_font_family_first_asset((const uint8_t *)list, strlen(list), &asset, &asset_length));
    CHECK(asset_length == strlen("asset://fonts/Inter.ttf") && memcmp(asset, "asset://fonts/Inter.ttf", asset_length) == 0);
    CHECK(!pam_desktop_font_family_first_asset((const uint8_t *)"DejaVu Sans", 11, &asset, &asset_length));
    CHECK(pam_desktop_font_family_is_generic(PAM_DESKTOP_FONT_FAMILY_MONOSPACE));
    CHECK(!pam_desktop_font_family_is_generic(PAM_DESKTOP_FONT_FAMILY_NAMED));
    /* Edge cases of split(',') + trim. */
    cursor = 0;
    CHECK(!pam_desktop_font_family_next((const uint8_t *)"", 0, &cursor, &family));
    cursor = 0;
    CHECK(!pam_desktop_font_family_next((const uint8_t *)" , '' ,\"\"", 9, &cursor, &family));
    cursor = 0;
    CHECK(pam_desktop_font_family_next((const uint8_t *)" ' Inter ' ", 11, &cursor, &family) &&
          family_is(&family, PAM_DESKTOP_FONT_FAMILY_NAMED, "Inter"));
    cursor = 0;
    CHECK(pam_desktop_font_family_next((const uint8_t *)"SANS-SERIF", 10, &cursor, &family) &&
          family_is(&family, PAM_DESKTOP_FONT_FAMILY_SYSTEM_UI, NULL));
}

static char *resolve(pam_font_metrics_cache *cache, const char *family) {
    return pam_desktop_resolve_asset_font(cache, (const uint8_t *)family, strlen(family));
}

static void write_file(const char *path, const char *text) {
    FILE *file = fopen(path, "wb");
    if (file != NULL) {
        fputs(text, file);
        fclose(file);
    }
}

#if !defined(_WIN32)
static void test_rejects_asset_paths_that_escape_the_application_root(void) {
    char base[256], root[300], path[400];
    snprintf(base, sizeof(base), "%s/pam-font-root-%ld", getenv("TMPDIR") ? getenv("TMPDIR") : "/tmp", (long)getpid());
    snprintf(root, sizeof(root), "%s/app", base);
    mkdir(base, 0700);
    mkdir(root, 0700);
    snprintf(path, sizeof(path), "%s/assets", root);
    mkdir(path, 0700);
    snprintf(path, sizeof(path), "%s/assets/font.ttf", root);
    write_file(path, "font");
    snprintf(path, sizeof(path), "%s/private.ttf", base);
    write_file(path, "secret");

    pam_font_metrics_cache *cache = pam_font_metrics_new();
    CHECK(resolve(cache, "asset://assets/font.ttf") == NULL); /* no root yet */
    CHECK(pam_font_metrics_set_asset_root(cache, root, strlen(root)));
    char *resolved = resolve(cache, "asset://assets/font.ttf");
    snprintf(path, sizeof(path), "%s/assets/font.ttf", root);
    char *expected = realpath(path, NULL);
    CHECK(resolved != NULL && expected != NULL && strcmp(resolved, expected) == 0);
    free(resolved);
    free(expected);
    /* The first family of a list is used only when it is an asset. */
    resolved = resolve(cache, " 'asset://assets/font.ttf' , serif");
    CHECK(resolved != NULL);
    free(resolved);
    CHECK(resolve(cache, "Inter, asset://assets/font.ttf") == NULL);
    CHECK(resolve(cache, "asset://../private.ttf") == NULL);
    CHECK(resolve(cache, "/private/font.ttf") == NULL);
    CHECK(resolve(cache, "asset:///etc/passwd") == NULL);
    CHECK(resolve(cache, "asset://assets/missing.ttf") == NULL);
    CHECK(resolve(cache, "asset://assets") == NULL); /* a directory */

    /* A symlink inside the application that points outside it. */
    char link[400], target[400];
    snprintf(target, sizeof(target), "%s/private.ttf", base);
    snprintf(link, sizeof(link), "%s/assets/link.ttf", root);
    CHECK(symlink(target, link) == 0);
    snprintf(link, sizeof(link), "%s/assets/up", root);
    CHECK(symlink(base, link) == 0);
    CHECK(resolve(cache, "asset://assets/link.ttf") == NULL);
    CHECK(resolve(cache, "asset://assets/up/private.ttf") == NULL);
    /* A symlink that stays inside is fine. */
    snprintf(link, sizeof(link), "%s/assets/alias.ttf", root);
    CHECK(symlink("font.ttf", link) == 0);
    resolved = resolve(cache, "asset://assets/alias.ttf");
    CHECK(resolved != NULL);
    free(resolved);
    /* A root that is a prefix of a sibling directory is not its parent. */
    snprintf(path, sizeof(path), "%s/app2", base);
    mkdir(path, 0700);
    snprintf(path, sizeof(path), "%s/app2/x.ttf", base);
    write_file(path, "x");
    snprintf(link, sizeof(link), "%s/assets/sibling.ttf", root);
    CHECK(symlink(path, link) == 0);
    CHECK(resolve(cache, "asset://assets/sibling.ttf") == NULL);
    pam_font_metrics_free(cache);

    const char *names[] = {"app/assets/font.ttf", "app/assets/link.ttf", "app/assets/up", "app/assets/alias.ttf",
                           "app/assets/sibling.ttf", "app2/x.ttf", "private.ttf"};
    for (size_t i = 0; i < sizeof(names) / sizeof(names[0]); i++) {
        snprintf(path, sizeof(path), "%s/%s", base, names[i]);
        unlink(path);
    }
    const char *dirs[] = {"app/assets", "app", "app2", ""};
    for (size_t i = 0; i < sizeof(dirs) / sizeof(dirs[0]); i++) {
        snprintf(path, sizeof(path), "%s/%s", base, dirs[i]);
        rmdir(path);
    }
}

#else
/* Windows: no symlinks without privileges; the lexical checks (`\` as a
 * separator, drive prefixes, `..`) and a file inside the root. */
static void test_rejects_asset_paths_that_escape_the_application_root(void) {
    char base[256], root[300], path[400];
    const char *temp = getenv("TEMP") ? getenv("TEMP") : ".";
    snprintf(base, sizeof(base), "%s\\pam-font-root-%d", temp, _getpid());
    snprintf(root, sizeof(root), "%s\\app", base);
    _mkdir(base);
    _mkdir(root);
    snprintf(path, sizeof(path), "%s\\assets", root);
    _mkdir(path);
    snprintf(path, sizeof(path), "%s\\assets\\font.ttf", root);
    write_file(path, "font");
    snprintf(path, sizeof(path), "%s\\private.ttf", base);
    write_file(path, "secret");

    pam_font_metrics_cache *cache = pam_font_metrics_new();
    CHECK(resolve(cache, "asset://assets/font.ttf") == NULL); /* no root yet */
    CHECK(pam_font_metrics_set_asset_root(cache, root, strlen(root)));
    char *resolved = resolve(cache, "asset://assets/font.ttf");
    CHECK(resolved != NULL);
    free(resolved);
    resolved = resolve(cache, "asset://assets\\font.ttf");
    CHECK(resolved != NULL);
    free(resolved);
    CHECK(resolve(cache, "asset://../private.ttf") == NULL);
    CHECK(resolve(cache, "asset://..\\private.ttf") == NULL);
    CHECK(resolve(cache, "asset://assets\\..\\..\\private.ttf") == NULL);
    CHECK(resolve(cache, "asset://\\private.ttf") == NULL);
    CHECK(resolve(cache, "asset://C:/Windows/win.ini") == NULL);
    CHECK(resolve(cache, "asset://C:private.ttf") == NULL);
    CHECK(resolve(cache, "asset://assets/missing.ttf") == NULL);
    CHECK(resolve(cache, "asset://assets") == NULL); /* a directory */
    pam_font_metrics_free(cache);

    snprintf(path, sizeof(path), "%s\\assets\\font.ttf", root);
    _unlink(path);
    snprintf(path, sizeof(path), "%s\\private.ttf", base);
    _unlink(path);
    snprintf(path, sizeof(path), "%s\\assets", root);
    _rmdir(path);
    _rmdir(root);
    _rmdir(base);
}
#endif

static void test_surface_sizes_report_changes(void) {
    uint8_t changed = 9;
    CHECK(pam_desktop_engine_set_surface_size(77, 480.0f, 360.0f, &changed) == PAM_DESKTOP_STATUS_SUCCESS);
    CHECK(changed == 1);
    CHECK(pam_desktop_engine_set_surface_size(77, 480.0f, 360.0f, &changed) == PAM_DESKTOP_STATUS_SUCCESS);
    CHECK(changed == 0);
    CHECK(pam_desktop_engine_set_surface_size(77, 0.0f, 360.0f, &changed) == PAM_DESKTOP_STATUS_SUCCESS);
    CHECK(changed == 1);
    CHECK(pam_desktop_engine_set_surface_size(77, -1.0f, 1.0f, &changed) == PAM_DESKTOP_STATUS_SUCCESS);
    CHECK(changed == 0);
    CHECK(pam_desktop_engine_set_surface_size(77, 1.0f, 1.0f, NULL) == PAM_DESKTOP_STATUS_SUCCESS);
    CHECK(pam_desktop_engine_set_surface_size(77, 1.0f / 0.0f, 1.0f, &changed) == PAM_DESKTOP_STATUS_SUCCESS);
    CHECK(changed == 1);
}

int main(void) {
    test_lists_keep_their_order_and_map_the_generic_families();
    test_rejects_asset_paths_that_escape_the_application_root();
    test_surface_sizes_report_changes();
    printf("desktop engine: %d checks, %d failures\n", checks, failures);
    return failures == 0 ? 0 : 1;
}
