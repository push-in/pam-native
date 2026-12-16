#pragma once

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

/// Counters of the fake bridge that PamRuntime tests can enable (board #797).
typedef struct {
    int32_t dispatch_entered;
    int32_t delivered;
    int32_t after_stop;
    int32_t stopped;
} PamNativeTestRuntimeHarnessStats;

/// Makes `pam_native_runtime_start` hand out a live handle; each module result
/// that reaches the bridge waits `dispatch_delay_us` before it checks the
/// handle was not stopped meanwhile.
void pam_native_test_runtime_harness_enable(uint32_t dispatch_delay_us);
void pam_native_test_runtime_harness_disable(void);
PamNativeTestRuntimeHarnessStats pam_native_test_runtime_harness_stats(void);

/// Calls the runtime's native-call callback as the PHP worker would.
bool pam_native_test_runtime_call(
    int64_t request_id,
    const char* module,
    const char* method,
    const uint8_t* payload,
    size_t payload_size
);
