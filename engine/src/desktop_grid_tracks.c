/* Weighted CSS grid tracks with minimums (C port of pam-desktop-engine
 * grid_tracks.rs): `GridTracks` is "min,weight;min,weight;...", like
 * `grid-template-columns: minmax(min, weight fr) ...`. */
#include "layout_internal.h"

#if PAM_ENGINE_DESKTOP

#define GRID_TRACKS_MAX 64
#define GRID_TRACKS_MAX_BYTES 8192

bool layout_grid_tracks_parse(const uint8_t *wire, size_t length, layout_grid_tracks *out) {
    out->count = 0;
    if (length > GRID_TRACKS_MAX_BYTES) {
        return false;
    }
    size_t start = 0;
    while (start <= length) {
        size_t end = start;
        while (end < length && wire[end] != ';') {
            end++;
        }
        size_t comma = start;
        while (comma < end && wire[comma] != ',') {
            comma++;
        }
        if (comma == end) {
            return false;
        }
        float minimum, weight;
        if (!layout_parse_f32(wire + start, comma - start, &minimum) ||
            !layout_parse_f32(wire + comma + 1, end - comma - 1, &weight)) {
            return false;
        }
        if (!pam_finitef(minimum) || !pam_finitef(weight) || !(minimum >= 0.0f && minimum <= 1000000.0f) ||
            weight <= 0.0f || weight > 1000000.0f || out->count >= GRID_TRACKS_MAX) {
            return false;
        }
        out->minimum[out->count] = minimum;
        out->weight[out->count] = weight;
        out->count++;
        start = end + 1;
    }
    return out->count > 0;
}

void layout_grid_tracks_widths(const layout_grid_tracks *tracks, float available, float *widths) {
    bool frozen[GRID_TRACKS_MAX] = {false};
    for (size_t i = 0; i < tracks->count; i++) {
        widths[i] = 0.0f;
    }
    float remaining = pam_maxf(available, 0.0f);
    for (;;) {
        float weight = -0.0f;
        for (size_t i = 0; i < tracks->count; i++) {
            if (!frozen[i]) {
                weight += tracks->weight[i];
            }
        }
        if (weight <= 0.0f) {
            break;
        }
        float unit = pam_maxf(remaining, 0.0f) / weight;
        bool changed = false;
        for (size_t i = 0; i < tracks->count; i++) {
            if (!frozen[i] && tracks->minimum[i] > unit * tracks->weight[i]) {
                widths[i] = tracks->minimum[i];
                frozen[i] = true;
                remaining -= tracks->minimum[i];
                changed = true;
            }
        }
        if (!changed) {
            for (size_t i = 0; i < tracks->count; i++) {
                if (!frozen[i]) {
                    widths[i] = unit * tracks->weight[i];
                }
            }
            break;
        }
    }
}

#endif
