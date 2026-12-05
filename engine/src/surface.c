/* Presentation surfaces and their safe areas (port of surface.rs). */
#include <string.h>

#include "layout_internal.h"

#define PRESENTATION_SHEET 3
#define NAVIGATION_MODAL 2
#define NAVIGATION_FORM_SHEET 7

#if PAM_ENGINE_DESKTOP
/* Sizes of the surfaces (Modal node ids) the host presents in windows of
 * their own (Rust thread_local SURFACE_SIZES): id -> (width, height). */
static _Thread_local pam_u64_map surface_sizes;

/* surface::set_surface_size: an invalid size is None. */
static bool set_surface_size(uint64_t surface, float width, float height) {
    if (pam_finitef(width) && pam_finitef(height) && width > 0.0f && height > 0.0f) {
        pam_map_value *previous = pam_u64_map_get(&surface_sizes, surface);
        bool changed = previous == NULL || previous->f4[0] != width || previous->f4[1] != height;
        pam_map_value value;
        memset(&value, 0, sizeof(value));
        value.f4[0] = width;
        value.f4[1] = height;
        (void)pam_u64_map_put(&surface_sizes, surface, value); /* out of memory: the size is not kept */
        return changed;
    }
    return pam_u64_map_remove(&surface_sizes, surface);
}

PamStatus pam_desktop_engine_set_surface_size(uint64_t surface, float width, float height, uint8_t *changed) {
    bool value = set_surface_size(surface, width, height);
    if (changed != NULL) {
        *changed = (uint8_t)value;
    }
    return PAM_STATUS_SUCCESS;
}
#endif

pam_surface pam_modal_surface(const pam_node *modal, pam_layout window, const float *window_insets, uint32_t policy) {
    pam_surface surface;
#if PAM_ENGINE_DESKTOP
    /* A surface in its own window is laid out against that window, which has
     * no system bars over its content. */
    const pam_map_value *size = pam_u64_map_get(&surface_sizes, modal->id);
    if (size != NULL) {
        surface.viewport.x = 0.0f;
        surface.viewport.y = 0.0f;
        surface.viewport.width = size->f4[0];
        surface.viewport.height = size->f4[1];
        surface.has_insets = window_insets != NULL;
        surface.insets[0] = surface.insets[1] = surface.insets[2] = surface.insets[3] = 0.0f;
        return surface;
    }
#endif
    if (window_insets == NULL) {
        surface.viewport = window;
        surface.has_insets = false;
        surface.insets[0] = surface.insets[1] = surface.insets[2] = surface.insets[3] = 0.0f;
        return surface;
    }
    int64_t presentation;
    bool sheet = layout_integer(modal, PAM_PROP_MODAL_PRESENTATION, &presentation) &&
                 presentation == PRESENTATION_SHEET;
    bool extends_under_system_bars;
    switch (policy) {
    case PAM_SURFACE_SYSTEM_WINDOWS:
        extends_under_system_bars = sheet || layout_boolean(modal, PAM_PROP_MODAL_STATUS_BAR_TRANSLUCENT) ||
                                    layout_boolean(modal, PAM_PROP_MODAL_NAVIGATION_BAR_TRANSLUCENT);
        break;
    default:
        extends_under_system_bars = true;
        break;
    }
    float left = window_insets[0], top = window_insets[1], right = window_insets[2], bottom = window_insets[3];
    if (extends_under_system_bars) {
        surface.viewport = window;
        surface.has_insets = true;
        surface.insets[0] = left;
        surface.insets[1] = sheet ? 0.0f : top;
        surface.insets[2] = right;
        surface.insets[3] = bottom;
        return surface;
    }
    surface.viewport.x = window.x + left;
    surface.viewport.y = window.y + top;
    surface.viewport.width = pam_maxf(window.width - left - right, 0.0f);
    surface.viewport.height = pam_maxf(window.height - top - bottom, 0.0f);
    surface.has_insets = true;
    surface.insets[0] = surface.insets[1] = surface.insets[2] = surface.insets[3] = 0.0f;
    return surface;
}

bool pam_navigation_route_insets(const pam_node *host, const float *window_insets, uint32_t policy, float out[4]) {
    if (window_insets == NULL) {
        return false;
    }
    int64_t presentation;
    if (!layout_integer(host, PAM_PROP_NAVIGATION_PRESENTATION, &presentation)) {
        return false;
    }
    bool sheet;
    if (policy == PAM_SURFACE_IN_WINDOW) {
        sheet = presentation == NAVIGATION_MODAL || presentation == NAVIGATION_FORM_SHEET;
    } else {
        sheet = presentation == NAVIGATION_FORM_SHEET;
    }
    if (!sheet) {
        return false;
    }
    out[0] = window_insets[0];
    out[1] = 0.0f;
    out[2] = window_insets[2];
    out[3] = window_insets[3];
    return true;
}
