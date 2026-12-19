#include "runtime_shims.h"

#include <stdatomic.h>
#include <unistd.h>

typedef void (*PamNativeTestCallCallback)(
    uint64_t handle,
    int64_t request_id,
    const char* module,
    const char* method,
    const uint8_t* payload,
    size_t payload_size
);

// Fake bridge for PamRuntime tests (board #797). Off by default: start keeps
// returning 0, so tests that never enable it see the runtime fail to start as
// before. Enabled, start hands out a live handle, stop retires it, and
// dispatch_module_result holds the call for `dispatch_delay_us` before checking
// the handle is still live: a result that reaches the bridge after (or while)
// its state was stopped is what a use-after-free looks like on a device.
static atomic_bool harness_enabled;
static atomic_uint harness_dispatch_delay_us;
static atomic_uint_fast64_t harness_next_handle = 1;
static atomic_uint_fast64_t harness_live_handle;
static _Atomic(PamNativeTestCallCallback) harness_on_call;
static atomic_int harness_dispatch_entered;
static atomic_int harness_delivered;
static atomic_int harness_after_stop;
static atomic_int harness_stopped;

void pam_native_test_runtime_harness_enable(uint32_t dispatch_delay_us) {
    atomic_store(&harness_dispatch_delay_us, dispatch_delay_us);
    atomic_store(&harness_live_handle, 0);
    atomic_store(&harness_on_call, NULL);
    atomic_store(&harness_dispatch_entered, 0);
    atomic_store(&harness_delivered, 0);
    atomic_store(&harness_after_stop, 0);
    atomic_store(&harness_stopped, 0);
    atomic_store(&harness_enabled, true);
}

void pam_native_test_runtime_harness_disable(void) {
    atomic_store(&harness_enabled, false);
    atomic_store(&harness_live_handle, 0);
    atomic_store(&harness_on_call, NULL);
}

PamNativeTestRuntimeHarnessStats pam_native_test_runtime_harness_stats(void) {
    PamNativeTestRuntimeHarnessStats stats;
    stats.dispatch_entered = atomic_load(&harness_dispatch_entered);
    stats.delivered = atomic_load(&harness_delivered);
    stats.after_stop = atomic_load(&harness_after_stop);
    stats.stopped = atomic_load(&harness_stopped);
    return stats;
}

bool pam_native_test_runtime_call(
    int64_t request_id,
    const char* module,
    const char* method,
    const uint8_t* payload,
    size_t payload_size
) {
    const uint64_t handle = atomic_load(&harness_live_handle);
    PamNativeTestCallCallback on_call = atomic_load(&harness_on_call);
    if (handle == 0 || on_call == NULL) {
        return false;
    }
    on_call(handle, request_id, module, method, payload, payload_size);
    return true;
}

uint64_t pam_native_runtime_start(
    const char* entry,
    const char* state_directory,
    float width_dp,
    float height_dp,
    float text_scale,
    bool dark_appearance,
    void* on_batch,
    PamNativeTestCallCallback on_call,
    void* on_typed_call,
    void* on_error
) {
    (void)entry;
    (void)state_directory;
    (void)width_dp;
    (void)height_dp;
    (void)text_scale;
    (void)dark_appearance;
    (void)on_batch;
    (void)on_typed_call;
    (void)on_error;
    if (!atomic_load(&harness_enabled)) {
        return 0;
    }
    const uint64_t handle = atomic_fetch_add(&harness_next_handle, 1);
    atomic_store(&harness_on_call, on_call);
    atomic_store(&harness_live_handle, handle);
    return handle;
}

void pam_native_runtime_relayout(void) {}

void pam_native_runtime_set_keyboard_inset(void) {}
void pam_native_runtime_set_surface_keyboard_inset(void) {}
void pam_native_runtime_set_refresh_rate(void) {}
void pam_native_runtime_set_child_visibility(void) {}

void pam_native_runtime_dispatch_event(void) {}

void pam_native_runtime_dispatch_module_result(
    uint64_t handle,
    int64_t request_id,
    int status,
    const uint8_t* payload,
    size_t payload_size
) {
    (void)request_id;
    (void)status;
    (void)payload;
    (void)payload_size;
    if (!atomic_load(&harness_enabled)) {
        return;
    }
    if (handle == 0 || atomic_load(&harness_live_handle) != handle) {
        atomic_fetch_add(&harness_after_stop, 1);
        return;
    }
    atomic_fetch_add(&harness_dispatch_entered, 1);
    const uint32_t delay = atomic_load(&harness_dispatch_delay_us);
    if (delay > 0) {
        usleep(delay);
    }
    if (atomic_load(&harness_live_handle) != handle) {
        atomic_fetch_add(&harness_after_stop, 1);
    } else {
        atomic_fetch_add(&harness_delivered, 1);
    }
}

void pam_native_runtime_reload(void) {}
void pam_native_runtime_reload_fresh(void) {}

typedef void (*PamNativeReloadPrepareCallback)(void* context);

void pam_native_runtime_reload_prepared(
    uint64_t handle,
    const char* entry,
    PamNativeReloadPrepareCallback prepare,
    void* context
) {
    (void)handle;
    (void)entry;
    if (prepare != 0) {
        prepare(context);
    }
}

void pam_native_runtime_reload_fresh_prepared(
    uint64_t handle,
    const char* entry,
    PamNativeReloadPrepareCallback prepare,
    void* context
) {
    (void)handle;
    (void)entry;
    if (prepare != 0) {
        prepare(context);
    }
}

void pam_native_runtime_remount(void) {}

void pam_native_runtime_stats(void) {}

void pam_native_runtime_release_batch(void) {}

void pam_native_runtime_stop(uint64_t handle) {
    if (!atomic_load(&harness_enabled) || handle == 0) {
        return;
    }
    uint64_t expected = handle;
    if (atomic_compare_exchange_strong(&harness_live_handle, &expected, 0)) {
        atomic_fetch_add(&harness_stopped, 1);
    }
}

void pam_native_ios_set_text_measurer(void) {}
void pam_native_ios_set_switch_size(void) {}
void pam_native_ios_set_crypto_provider(void) {}
void pam_native_ios_set_boot_safe_area_insets(void) {}
void pam_native_runtime_set_safe_area_insets(void) {}
