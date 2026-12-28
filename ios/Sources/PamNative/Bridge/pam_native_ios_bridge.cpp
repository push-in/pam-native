#include <array>
#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdio>
#include <cstddef>
#include <cstdint>
#include <cstdlib>
#include <cstring>
#include <deque>
#include <memory>
#include <mutex>
#include <string>
#include <thread>
#include <utility>
#include <unordered_map>

#include <os/log.h>
#include <sys/stat.h>
#include <sys/sysctl.h>
#include <sys/time.h>
#include <unistd.h>

#include <sapi/embed/php_embed.h>
#include <Zend/zend_alloc.h>
// Staged next to this file by the CLI (android/app/src/main/cpp).
#include "pam_tree_encoder.h"
#include <Zend/zend_exceptions.h>
#include <Zend/zend_execute.h>
#include <Zend/zend_gc.h>

#include "pam_native_ios_bridge.h"
#include "pam_native_engine.h"

#ifdef PAM_BENCH
// Bench builds only (GCC_PREPROCESSOR_DEFINITIONS=PAM_BENCH=1, see
// scripts/ios-scroll-bench.sh): time spent in the engine on the way to the
// first frame, read by PamBenchScroll through pam_native_bench_engine_time.
namespace pam_bench {
std::atomic<std::int64_t> pre_main_us{-1};
std::atomic<std::int64_t> engine_init_ns{0};
std::atomic<std::int64_t> engine_commit_ns{0};
std::atomic<std::int64_t> measure_ns{0};

struct Timer {
    std::atomic<std::int64_t>& total;
    std::chrono::steady_clock::time_point start = std::chrono::steady_clock::now();
    explicit Timer(std::atomic<std::int64_t>& into) : total(into) {}
    ~Timer() {
        total += std::chrono::duration_cast<std::chrono::nanoseconds>(
            std::chrono::steady_clock::now() - start
        ).count();
    }
};

// Process start to static initializers: dyld mapping and binding of the
// executable, which links the engine statically (there is no separate load).
__attribute__((constructor)) void record_pre_main() {
    kinfo_proc info{};
    std::size_t size = sizeof(info);
    int mib[4] = {CTL_KERN, KERN_PROC, KERN_PROC_PID, getpid()};
    if (sysctl(mib, 4, &info, &size, nullptr, 0) != 0) {
        return;
    }
    timeval now{};
    gettimeofday(&now, nullptr);
    const auto started = info.kp_proc.p_un.__p_starttime;
    pre_main_us = (static_cast<std::int64_t>(now.tv_sec) - started.tv_sec) * 1000000
        + (static_cast<std::int64_t>(now.tv_usec) - started.tv_usec);
}
}  // namespace pam_bench

// out: pre-main µs, engine init ns, engine commit/relayout/remount ns
// (including host text measurement), host text measurement ns.
extern "C" void pam_native_bench_engine_time(std::int64_t* out) {
    out[0] = pam_bench::pre_main_us.load();
    out[1] = pam_bench::engine_init_ns.load();
    out[2] = pam_bench::engine_commit_ns.load();
    out[3] = pam_bench::measure_ns.load();
}

#define PAM_BENCH_TIME(total) pam_bench::Timer pam_bench_timer{pam_bench::total}
#else
#define PAM_BENCH_TIME(total) static_cast<void>(0)
#endif

namespace {

constexpr std::size_t kMaxEventBytes = 1024 * 1024;
// Module results (file reads, base64 media, large JSON) may legitimately be
// bigger than UI events. Anything above this is never dropped silently: PHP
// receives a failure so its callback always runs.
constexpr std::size_t kMaxModuleResultBytes = 32 * 1024 * 1024;
constexpr std::int32_t kModuleResultFailure = 2;
// EventKind::MemoryPressure (PHP) / NativeViewEventKind.memoryPressure.
constexpr std::int32_t kMemoryPressureEventKind = 18;
constexpr std::size_t kIdleHeapSlackBytes = 8 * 1024 * 1024;

void release_php_memory_caches();

std::string oversized_module_result_message(std::size_t size) {
    return "Native module result exceeds the bridge limit (" + std::to_string(size)
        + " bytes > " + std::to_string(kMaxModuleResultBytes) + " bytes)";
}
constexpr std::size_t kMaxQueuedEvents = 1024;

enum class EventType : std::uint8_t {
    Ui = 1,
    ModuleResult = 2,
    // `first` is kReloadFresh for App::reload() (no hot reload checkpoint).
    Reload = 3,
    // A recreated host view attached to the live runtime: publish the
    // retained tree as a full mount, in order with other batches.
    Remount = 5,
};

// Reload event `first`: a fresh relaunch (App::reload()) skips the hot
// reload state checkpoint; 0 (hot reload, overlay reload) records it.
constexpr std::int64_t kReloadFresh = 1;

struct Event {
    EventType type;
    std::int64_t first;
    std::int32_t second;
    std::string payload;
};

// Finish a burst after an already dispatched discrete interaction. This
// does not change the event queue order or promote generic native events.
// Private subset of packages/native/src/EventKind.php; preserve its wire IDs.
// Contract tests verify parity. This does not introduce a new event protocol.
enum class InteractiveEventKind : std::int32_t {
    Press = 1,
    Change = 2,
    Back = 3,
    LongPress = 5,
    Submit = 8,
    Refresh = 10,
    Toggle = 11,
    InputKeyPress = 27,
    ModalRequestClose = 31,
    Drop = 57,
    MenuAction = 58,
    NavigationGesturePop = 59,
    AccessibilityAction = 65,
    SpanPress = 66,
    DoubleTap = 70,
    GestureSettle = 71,
};

bool is_interactive_event(std::int32_t kind) {
    switch (static_cast<InteractiveEventKind>(kind)) {
        case InteractiveEventKind::Press:
        case InteractiveEventKind::Change:
        case InteractiveEventKind::Back:
        case InteractiveEventKind::LongPress:
        case InteractiveEventKind::Submit:
        case InteractiveEventKind::Refresh:
        case InteractiveEventKind::Toggle:
        case InteractiveEventKind::InputKeyPress:
        case InteractiveEventKind::ModalRequestClose:
        case InteractiveEventKind::Drop:
        case InteractiveEventKind::MenuAction:
        case InteractiveEventKind::NavigationGesturePop:
        case InteractiveEventKind::AccessibilityAction:
        case InteractiveEventKind::SpanPress:
        case InteractiveEventKind::DoubleTap:
        case InteractiveEventKind::GestureSettle:
            return true;
        default:
            return false;
    }
}

struct RuntimeState;

struct PublishedBatch {
    explicit PublishedBatch(PamNativeBuffer value) : buffer(value) {}

    ~PublishedBatch() {
        pam_native_buffer_free(buffer);
    }

    PamNativeBuffer buffer;
};

struct RuntimeState {
    std::string entry;
    std::string state_dir;
    std::string php_executable = "pam-native";
    std::string php_entry_argument;
    std::array<char*, 3> php_arguments = {nullptr, nullptr, nullptr};
    bool dark_appearance = false;
    float width = 0.0f;
    float height = 0.0f;
    float text_scale = 0.0f;
    PamNativeEngineHandle* engine = nullptr;
    PamNativeRuntimeCallbacks callbacks;
    std::atomic<PamNativeBatchCallback> on_remount{nullptr};

    std::mutex queue_mutex;
    std::condition_variable queue_ready;
    std::deque<Event> events;
    // Only the PHP worker accesses this map. Native completions enqueue opaque
    // tokens; a new PHP request invalidates old callbacks before reusing IDs.
    std::int64_t next_module_token = 1;
    std::unordered_map<std::int64_t, std::int64_t> module_requests;

    std::mutex engine_mutex;
    std::thread worker;

    std::atomic<bool> stopping = false;

    // Cold start phases (PHP worker only): embed init and the first batch.
    std::chrono::steady_clock::time_point boot_started;
    std::chrono::steady_clock::time_point embed_ready;
    bool first_batch_logged = false;

    // Hot reload: runs between two PHP requests (see runtime_loop).
    std::mutex reload_prepare_mutex;
    PamNativeReloadPrepareCallback reload_prepare = nullptr;
    void* reload_prepare_context = nullptr;
};

thread_local RuntimeState* active_runtime = nullptr;

void run_reload_prepare(RuntimeState* state) {
    PamNativeReloadPrepareCallback prepare = nullptr;
    void* context = nullptr;
    {
        std::lock_guard<std::mutex> lock(state->reload_prepare_mutex);
        prepare = state->reload_prepare;
        context = state->reload_prepare_context;
        state->reload_prepare = nullptr;
        state->reload_prepare_context = nullptr;
    }
    if (prepare != nullptr) {
        prepare(context);
    }
}

std::atomic<PamNativeMeasureTextCallback> host_text_measurer{nullptr};
std::atomic<PamNativeCryptoCallback> host_crypto_provider{nullptr};
std::mutex boot_safe_area_mutex;
bool boot_safe_area_set = false;
std::array<float, 4> boot_safe_area{0.0F, 0.0F, 0.0F, 0.0F};

// Text boxes are measured by the same CoreText pipeline that draws them
// (PamTextLayout.swift), like React Native's Yoga measure functions.
std::int32_t measure_text(
    void* /* context */,
    const PamTextMeasureRequest* request,
    PamTextMeasureResult* result
) {
    const auto callback = host_text_measurer.load();
    if (callback == nullptr || request == nullptr || result == nullptr) {
        return 0;
    }
    PAM_BENCH_TIME(measure_ns);
    std::array<float, 4> output{0.0F, 0.0F, 0.0F, 0.0F};
    const auto measured = callback(
        request->node_id,
        request->text,
        request->text_length,
        request->spans,
        request->spans_length,
        request->font_family,
        request->font_family_length,
        request->font_features,
        request->font_features_length,
        request->font_size,
        request->font_scale,
        request->letter_spacing,
        request->line_height,
        request->available_width,
        static_cast<std::int32_t>(request->font_weight),
        static_cast<std::int32_t>(request->italic),
        static_cast<std::int32_t>(request->text_transform),
        request->max_lines,
        output.data()
    );
    if (measured == 0) {
        return 0;
    }
    result->width = output[0];
    result->height = output[1];
    result->first_baseline = output[2];
    result->line_count = static_cast<std::uint32_t>(output[3] > 0.0F ? output[3] : 0.0F);
    return 1;
}

void log_debug(const char* message) {
    fprintf(stdout, "%s\n", message);
}

void log_error(const char* message) {
    fprintf(stderr, "%s\n", message);
}

// The host logs every report (PamRuntime): the whole report in debug builds,
// only the error class, phase and fingerprint in release, where a PHP message
// may carry a token or a URL with its query string.
void report_error(RuntimeState* state, const std::string& message) {
    if (state == nullptr || message.empty()) {
        return;
    }
#if defined(DEBUG) && DEBUG
    log_error(message.c_str());
#endif
    if (state->callbacks.on_error != nullptr) {
        state->callbacks.on_error(
            reinterpret_cast<std::uint64_t>(state),
            message.c_str()
        );
    }
}

// OPcache state for the first batch perf line, so a real-world app shows
// whether compiled scripts came from the cache: "off", "file-only" (no
// shared memory) or "shm", plus cached scripts, hits and misses.
std::string opcache_summary() {
    if (!zend_hash_str_exists(EG(function_table), "opcache_get_status", sizeof("opcache_get_status") - 1)) {
        return "unavailable";
    }
    zval name;
    zval argument;
    zval result;
    ZVAL_STRING(&name, "opcache_get_status");
    ZVAL_FALSE(&argument);
    ZVAL_UNDEF(&result);
    const int status = call_user_function(EG(function_table), nullptr, &name, &result, 1, &argument);
    zval_ptr_dtor(&name);
    std::string summary = "off";
    if (status == SUCCESS && !EG(exception) && Z_TYPE(result) == IS_ARRAY) {
        HashTable* table = Z_ARRVAL(result);
        const auto number = [](HashTable* from, const char* key) -> long long {
            zval* value = zend_hash_str_find(from, key, std::strlen(key));
            return value != nullptr && Z_TYPE_P(value) == IS_LONG ? static_cast<long long>(Z_LVAL_P(value)) : -1;
        };
        zval* enabled = zend_hash_str_find(table, "opcache_enabled", sizeof("opcache_enabled") - 1);
        zval* file_only = zend_hash_str_find(table, "file_cache_only", sizeof("file_cache_only") - 1);
        if (file_only != nullptr && Z_TYPE_P(file_only) == IS_TRUE) {
            summary = "file-only";
        } else if (enabled != nullptr && Z_TYPE_P(enabled) == IS_TRUE) {
            summary = "shm";
        }
        zval* statistics = zend_hash_str_find(table, "opcache_statistics", sizeof("opcache_statistics") - 1);
        if (statistics != nullptr && Z_TYPE_P(statistics) == IS_ARRAY) {
            summary += " scripts=" + std::to_string(number(Z_ARRVAL_P(statistics), "num_cached_scripts"));
            summary += " hits=" + std::to_string(number(Z_ARRVAL_P(statistics), "hits"));
            summary += " misses=" + std::to_string(number(Z_ARRVAL_P(statistics), "misses"));
        }
    }
    if (EG(exception)) {
        zend_clear_exception();
    }
    if (!Z_ISUNDEF(result)) {
        zval_ptr_dtor(&result);
    }
    summary += " included=" + std::to_string(zend_hash_num_elements(&EG(included_files)));
    return summary;
}

void publish_batch(RuntimeState* state, PamNativeBuffer buffer) {
    if (state == nullptr || state->callbacks.on_batch == nullptr) {
        return;
    }
    if (buffer.data == nullptr || buffer.length == 0 || buffer.length > kMaxEventBytes) {
        return;
    }

    if (!state->first_batch_logged) {
        state->first_batch_logged = true;
        const auto now = std::chrono::steady_clock::now();
        const auto ms = [](auto from, auto to) {
            return static_cast<long long>(
                std::chrono::duration_cast<std::chrono::milliseconds>(to - from).count()
            );
        };
        os_log(
            OS_LOG_DEFAULT,
            "[PamNativePerf] phpEmbedMs=%lld phpFirstBatchMs=%lld phpHeapKiB=%zu opcache=%{public}s",
            ms(state->boot_started, state->embed_ready),
            ms(state->boot_started, now),
            zend_memory_usage(true) / 1024,
            opcache_summary().c_str()
        );
    }
    auto published = std::make_unique<PublishedBatch>(buffer);
    const auto handle = reinterpret_cast<std::uint64_t>(published.get());
    const auto accepted = state->callbacks.on_batch(
        reinterpret_cast<std::uint64_t>(state),
        static_cast<const std::uint8_t*>(buffer.data),
        buffer.length,
        handle
    );
    if (accepted) {
        published.release();
    }
}

// Always calls back (NULL bytes when there is no tree yet) so the host can
// close its remount window. A full mount may exceed the event size limit.
void publish_remount(RuntimeState* state) {
    const PamNativeBatchCallback callback = state->on_remount.load();
    if (callback == nullptr) {
        return;
    }
    PamNativeBuffer buffer{nullptr, 0, 0};
    PamStatus status;
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        PAM_BENCH_TIME(engine_commit_ns);
        status = pam_native_engine_remount(state->engine, &buffer);
    }
    if (status != PAM_STATUS_SUCCESS) {
        pam_native_buffer_free(buffer);
        buffer = PamNativeBuffer{nullptr, 0, 0};
    }
    auto published = std::make_unique<PublishedBatch>(buffer);
    const bool empty = buffer.data == nullptr || buffer.length == 0;
    const auto handle = empty ? std::uint64_t{0} : reinterpret_cast<std::uint64_t>(published.get());
    const auto accepted = callback(
        reinterpret_cast<std::uint64_t>(state),
        empty ? nullptr : static_cast<const std::uint8_t*>(buffer.data),
        empty ? 0 : buffer.length,
        handle
    );
    if (accepted && !empty) {
        published.release();
    }
}

std::int64_t retain_module_request(RuntimeState* state, std::int64_t request_id) {
    const auto token = state->next_module_token++;
    state->module_requests.emplace(token, request_id);
    return token;
}

void publish_call(
    RuntimeState* state,
    std::int64_t request_id,
    const char* module,
    const char* method,
    const char* payload,
    std::size_t payload_length
) {
    if (
        state == nullptr ||
        state->callbacks.on_call == nullptr ||
        module == nullptr ||
        method == nullptr
    ) {
        return;
    }
    if (payload_length > kMaxEventBytes) {
        return;
    }
    state->callbacks.on_call(
        reinterpret_cast<std::uint64_t>(state),
        retain_module_request(state, request_id),
        module,
        method,
        reinterpret_cast<const std::uint8_t*>(payload),
        payload_length
    );
}

void publish_typed_call(
    RuntimeState* state,
    std::int64_t request_id,
    std::int32_t operation,
    const char* payload,
    std::size_t payload_length
) {
    if (state == nullptr || state->callbacks.on_typed_call == nullptr) {
        return;
    }
    if (payload_length > kMaxEventBytes) {
        return;
    }
    state->callbacks.on_typed_call(
        reinterpret_cast<std::uint64_t>(state),
        retain_module_request(state, request_id),
        operation,
        reinterpret_cast<const std::uint8_t*>(payload),
        payload_length
    );
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_commit, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, frame, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(pam_native_commit) {
    char* frame = nullptr;
    size_t frame_length = 0;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STRING(frame, frame_length)
    ZEND_PARSE_PARAMETERS_END();

    RuntimeState* state = active_runtime;
    if (state == nullptr || frame_length == 0) {
        RETURN_FALSE;
    }

    PamNativeBuffer batch{nullptr, 0, 0};
    PamStatus status;
    std::string detail;
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        PAM_BENCH_TIME(engine_commit_ns);
        status = pam_native_engine_commit(
            state->engine,
            reinterpret_cast<const std::uint8_t*>(frame),
            frame_length,
            &batch
        );
        if (status != PAM_STATUS_SUCCESS) {
            PamNativeBuffer error_buffer{nullptr, 0, 0};
            if (
                pam_native_engine_last_error(state->engine, &error_buffer)
                    == PAM_STATUS_SUCCESS
                && error_buffer.data != nullptr
                && error_buffer.length > 0
            ) {
                detail.assign(
                    reinterpret_cast<const char*>(error_buffer.data),
                    error_buffer.length
                );
            }
            pam_native_buffer_free(error_buffer);
        }
    }

    if (status != PAM_STATUS_SUCCESS) {
        const bool is_patch =
            frame_length >= 4 && std::memcmp(frame, "PNP1", 4) == 0;
        if (is_patch) {
            log_error(
                (
                    "Pam Native rejected an incremental render frame; "
                    "requesting a full-tree recovery. " + detail
                ).c_str()
            );
        } else {
            report_error(
                state,
                "Pam Native rejected an invalid render frame. " + detail
            );
        }
        RETURN_FALSE;
    }
    publish_batch(state, batch);
    RETURN_TRUE;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_call, 0, 4, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, request_id, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, module, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, method, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, payload, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(pam_native_call) {
    zend_long request_id = 0;
    char* module = nullptr;
    size_t module_length = 0;
    char* method = nullptr;
    size_t method_length = 0;
    char* payload = nullptr;
    size_t payload_length = 0;

    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_LONG(request_id)
        Z_PARAM_STRING(module, module_length)
        Z_PARAM_STRING(method, method_length)
        Z_PARAM_STRING(payload, payload_length)
    ZEND_PARSE_PARAMETERS_END();

    RuntimeState* state = active_runtime;
    if (state == nullptr || module_length == 0 || method_length == 0) {
        RETURN_FALSE;
    }
    publish_call(
        state,
        static_cast<std::int64_t>(request_id),
        module,
        method,
        payload,
        payload_length
    );
    RETURN_TRUE;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_call_typed, 0, 3, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, request_id, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, operation, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, payload, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(pam_native_call_typed) {
    zend_long request_id = 0;
    zend_long operation = 0;
    char* payload = nullptr;
    size_t payload_length = 0;

    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_LONG(request_id)
        Z_PARAM_LONG(operation)
        Z_PARAM_STRING(payload, payload_length)
    ZEND_PARSE_PARAMETERS_END();

    RuntimeState* state = active_runtime;
    if (state == nullptr || operation <= 0 || operation > INT32_MAX) {
        RETURN_FALSE;
    }
    publish_typed_call(
        state,
        static_cast<std::int64_t>(request_id),
        static_cast<std::int32_t>(operation),
        payload,
        payload_length
    );
    RETURN_TRUE;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_error, 0, 1, IS_VOID, 0)
    ZEND_ARG_TYPE_INFO(0, message, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(pam_native_error) {
    char* message = nullptr;
    size_t message_length = 0;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STRING(message, message_length)
    ZEND_PARSE_PARAMETERS_END();

    RuntimeState* state = active_runtime;
    if (state == nullptr || message == nullptr) {
        return;
    }
    report_error(state, std::string(message, message_length));
}

// Pam\Native\Crypto on the device: see PamNativeCryptoCallback in
// pam_native_ios_bridge.h (CryptoKit, PamCrypto.swift). Ed25519 verify returns
// a bool, AES-256-GCM a string; false rejects; null means no provider.
constexpr zend_long kCryptoEd25519Verify = 1;
constexpr zend_long kCryptoAes256GcmEncrypt = 2;
constexpr zend_long kCryptoAes256GcmDecrypt = 3;
constexpr std::size_t kMaxCryptoInputBytes = 64 * 1024 * 1024;
constexpr std::size_t kCryptoTagBytes = 16;

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(arginfo_pam_native_crypto, 0, 5, MAY_BE_STRING | MAY_BE_BOOL | MAY_BE_NULL)
    ZEND_ARG_TYPE_INFO(0, operation, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, nonce, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, aad, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, input, IS_STRING, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(pam_native_crypto) {
    zend_long operation = 0;
    char* key = nullptr;
    size_t key_length = 0;
    char* nonce = nullptr;
    size_t nonce_length = 0;
    char* aad = nullptr;
    size_t aad_length = 0;
    char* input = nullptr;
    size_t input_length = 0;
    ZEND_PARSE_PARAMETERS_START(5, 5)
        Z_PARAM_LONG(operation)
        Z_PARAM_STRING(key, key_length)
        Z_PARAM_STRING(nonce, nonce_length)
        Z_PARAM_STRING(aad, aad_length)
        Z_PARAM_STRING(input, input_length)
    ZEND_PARSE_PARAMETERS_END();

    const auto provider = host_crypto_provider.load();
    if (provider == nullptr) {
        RETURN_NULL();
    }
    if (operation < kCryptoEd25519Verify || operation > kCryptoAes256GcmDecrypt
        || key_length > 64 || nonce_length > 64 || aad_length > kMaxCryptoInputBytes
        || input_length > kMaxCryptoInputBytes
        || (operation == kCryptoAes256GcmDecrypt && input_length < kCryptoTagBytes)) {
        RETURN_FALSE;
    }
    const std::size_t capacity = operation == kCryptoAes256GcmEncrypt ? input_length + kCryptoTagBytes
        : operation == kCryptoAes256GcmDecrypt ? input_length - kCryptoTagBytes
        : 0;
    zend_string* output = zend_string_alloc(capacity, 0);
    std::size_t output_length = 0;
    const auto accepted = provider(
        static_cast<std::int32_t>(operation),
        reinterpret_cast<const std::uint8_t*>(key),
        key_length,
        reinterpret_cast<const std::uint8_t*>(nonce),
        nonce_length,
        reinterpret_cast<const std::uint8_t*>(aad),
        aad_length,
        reinterpret_cast<const std::uint8_t*>(input),
        input_length,
        reinterpret_cast<std::uint8_t*>(ZSTR_VAL(output)),
        capacity,
        &output_length
    );
    if (operation == kCryptoEd25519Verify) {
        zend_string_efree(output);
        RETURN_BOOL(accepted == 1);
    }
    if (accepted != 1 || output_length != capacity) {
        zend_string_efree(output);
        RETURN_FALSE;
    }
    ZSTR_VAL(output)[capacity] = '\0';
    RETURN_NEW_STR(output);
}

const zend_function_entry pam_native_functions[] = {
    PHP_FE(pam_native_call, arginfo_pam_native_call)
    PHP_FE(pam_native_call_typed, arginfo_pam_native_call_typed)
    PHP_FE(pam_native_commit, arginfo_pam_native_commit)
    PHP_FE(pam_native_error, arginfo_pam_native_error)
    PHP_FE(pam_native_crypto, arginfo_pam_native_crypto)
    PHP_FE_END
};

bool register_php_runtime_api(RuntimeState* state) {
    // Like PHP registers a SAPI's additional functions: under the standard
    // module. Registered without one, OPcache's optimizer dereferenced the
    // NULL module when it folded a literal function_exists('pam_native_…') or
    // is_callable() call in global code, and the worker crashed (SIGSEGV)
    // compiling that file. The PAM runtime does the same (native/pam_php.c).
    EG(current_module) = static_cast<zend_module_entry*>(
        zend_hash_str_find_ptr(&module_registry, "standard", sizeof("standard") - 1));
    const bool registered = zend_register_functions(
            nullptr,
            pam_native_functions,
            nullptr,
            MODULE_TEMPORARY
        ) == SUCCESS;
    // The native tree encoder (same frames as Pam\\Native\\Internal\\TreeEncoder).
    const bool encoder = registered && zend_register_functions(
            nullptr,
            pam_tree_encoder_functions,
            nullptr,
            MODULE_TEMPORARY
        ) == SUCCESS;
    EG(current_module) = nullptr;
    if (!registered) {
        report_error(state, "Pam Native failed to register its PHP runtime API.");
        return false;
    }
    if (!encoder) {
        report_error(state, "Pam Native failed to register its native tree encoder.");
        return false;
    }
    return true;
}

bool call_runtime(
    const char* method,
    std::uint32_t argument_count,
    zval* arguments,
    bool* boolean_result = nullptr
) {
    zval callable;
    zval result;
    array_init(&callable);
    add_next_index_string(&callable, "Pam\\Native\\Internal\\Runtime");
    add_next_index_string(&callable, method);
    ZVAL_UNDEF(&result);

    const int status = call_user_function(
        EG(function_table),
        nullptr,
        &callable,
        &result,
        static_cast<uint32_t>(argument_count),
        arguments
    );
    zval_ptr_dtor(&callable);
    if (boolean_result != nullptr) {
        *boolean_result = status == SUCCESS && !EG(exception) && Z_TYPE(result) == IS_TRUE;
    }
    if (!Z_ISUNDEF(result)) {
        zval_ptr_dtor(&result);
    }

    return status == SUCCESS && !EG(exception);
}

bool runtime_has_method(const char* method) {
    zend_string* name = zend_string_init(
        "Pam\\Native\\Internal\\Runtime",
        sizeof("Pam\\Native\\Internal\\Runtime") - 1,
        0
    );
    zend_class_entry* entry = zend_lookup_class(name);
    zend_string_release(name);
    if (entry == nullptr) {
        return false;
    }
    return zend_hash_str_exists(&entry->function_table, method, std::strlen(method));
}

bool enable_deferred_rendering() {
    if (!runtime_has_method("deferrendering") || !runtime_has_method("flush")) {
        return false;
    }
    zval argument;
    ZVAL_TRUE(&argument);
    const bool enabled = call_runtime("deferRendering", 1, &argument);
    if (EG(exception)) {
        zend_clear_exception();
        return false;
    }
    return enabled;
}

void dispatch_event(RuntimeState* state, const Event& event) {
    if (event.type == EventType::Ui) {
        zval arguments[3];
        ZVAL_LONG(&arguments[0], event.first);
        ZVAL_LONG(&arguments[1], event.second);
        ZVAL_STRINGL(&arguments[2], event.payload.data(), event.payload.size());
        call_runtime("dispatchEvent", 3, arguments);
        zval_ptr_dtor(&arguments[2]);
        if (event.first == 0 && event.second == kMemoryPressureEventKind) {
            // PHP handlers already dropped their caches for this pressure.
            release_php_memory_caches();
        }
    } else if (event.type == EventType::ModuleResult) {
        const auto pending = state->module_requests.find(event.first);
        if (pending == state->module_requests.end()) return;
        const auto request_id = pending->second;
        state->module_requests.erase(pending);
        zval arguments[3];
        ZVAL_LONG(&arguments[0], request_id);
        ZVAL_LONG(&arguments[1], event.second);
        ZVAL_STRINGL(&arguments[2], event.payload.data(), event.payload.size());
        call_runtime("dispatchModuleResult", 3, arguments);
        zval_ptr_dtor(&arguments[2]);
    }
}

void set_ini(HashTable* configuration, const char* name, const std::string& value) {
    // The configuration hash is persistent and php_shutdown_config() frees it
    // with free(): a request-allocator (emalloc) string here corrupts the heap
    // at shutdown.
    zval entry;
    ZVAL_NEW_STR(&entry, zend_string_init(value.data(), value.size(), 1));
    zend_hash_str_update(configuration, name, std::strlen(name), &entry);
}

std::string environment_value(const char* name) {
    const char* value = std::getenv(name);
    return value == nullptr ? std::string() : std::string(value);
}

std::uint64_t physical_memory_mb() {
    std::uint64_t bytes = 0;
    std::size_t size = sizeof(bytes);
    if (sysctlbyname("hw.memsize", &bytes, &size, nullptr, 0) != 0) return 0;
    return bytes / (1024u * 1024u);
}

// Safety net only: a long session must keep the PHP heap flat (the leak
// validators gate that). Mirrors Android's 128/192/256M tiers so a burst (a
// huge first frame, an image-heavy screen) cannot fatal the runtime, while
// the whole process stays far below the jetsam limit. The Swift host computes
// the same tiers (capped by os_proc_available_memory) and exports
// PAM_NATIVE_MEMORY_LIMIT; this fallback only runs for hosts that do not.
std::string php_memory_limit() {
    std::string forced = environment_value("PAM_NATIVE_MEMORY_LIMIT");
    if (!forced.empty()) return forced;
    const std::uint64_t ram_mb = physical_memory_mb();
    if (ram_mb >= 6u * 1024u) return "256M";
    if (ram_mb >= 3u * 1024u + 512u) return "192M";
    return "128M";
}

// The opcache file cache lives in Library/Caches (never backed up, purgeable
// by the system) when the host exports PAM_NATIVE_OPCACHE_DIR, otherwise in
// the state directory like Android.
std::string opcache_directory(const RuntimeState* state) {
    std::string directory = environment_value("PAM_NATIVE_OPCACHE_DIR");
    if (!directory.empty()) return directory;
    if (state == nullptr || state->state_dir.empty()) return std::string();
    return state->state_dir + "/opcache";
}

void apply_php_ini_defaults(HashTable* configuration) {
    // php_embed_init() already hardcodes max_execution_time=0 and
    // max_input_time=-1 (its ini_entries win over these defaults).
    set_ini(configuration, "memory_limit", php_memory_limit());
    // OPcache keeps compiled scripts in shared memory for the life of the
    // process and in a file cache, so a cold start reuses the opcodes
    // compiled by the previous launch instead of recompiling the framework
    // and app sources. iOS forbids W^X transitions: JIT stays off (the
    // runtime is also built without it).
    const std::string cache = opcache_directory(active_runtime);
    const bool enabled = !cache.empty() && environment_value("PAM_NATIVE_OPCACHE") != "0";
    set_ini(configuration, "opcache.enable", enabled ? "1" : "0");
    set_ini(configuration, "opcache.enable_cli", enabled ? "1" : "0");
    set_ini(configuration, "opcache.jit", "disable");
    set_ini(configuration, "opcache.jit_buffer_size", "0");
    // Untouched shared memory is never resident, so memory_consumption costs
    // only what the scripts use. The interned strings buffer is different:
    // its hash table takes the first quarter (4 MiB of 16, 2 MiB of PHP's
    // default 8) and is filled at start-up, so it is resident in full and
    // counts in the app's memory footprint. The showcase interns about
    // 600 KiB of strings. A full buffer only logs "Interned string buffer
    // overflow"; further strings stay per script.
    const std::string shared_memory = environment_value("PAM_NATIVE_OPCACHE_MEMORY");
    set_ini(configuration, "opcache.memory_consumption", shared_memory.empty() ? "128" : shared_memory);
    set_ini(configuration, "opcache.interned_strings_buffer", "8");
    set_ini(configuration, "opcache.max_accelerated_files", "16000");
    // Bundles are read-only (app bundle) or activated by rename (OTA):
    // fresh mtimes never mean a half-written file, so cache on first launch.
    set_ini(configuration, "opcache.file_update_protection", "0");
    // Release sources never change under a path (app bundle, content-addressed
    // ota-releases/<digest>), so no include stats its source. Debug builds hot
    // reload into the same paths and revalidate on every include.
    const bool revalidate = environment_value("PAM_NATIVE_IMMUTABLE_SOURCES") != "1";
    set_ini(configuration, "opcache.validate_timestamps", revalidate ? "1" : "0");
    set_ini(configuration, "opcache.revalidate_freq", "0");
    set_ini(configuration, "opcache.enable_file_override", "1");
    if (enabled) {
#if !defined(HAVE_SHM_MMAP_ANON) && !defined(HAVE_SHM_MMAP_POSIX) && !defined(HAVE_SHM_IPC)
        // Runtimes cross-compiled before the builder forced the mmap(MAP_ANON)
        // probe have no shared memory model: OPcache would refuse to start.
        // The file cache alone still skips recompilation on cold start.
        set_ini(configuration, "opcache.file_cache_only", "1");
#endif
        set_ini(configuration, "opcache.lockfile_path", cache);
        set_ini(configuration, "opcache.file_cache", cache);
        set_ini(configuration, "opcache.file_cache_consistency_checks", "1");
    }
}

// Returns the Zend MM free pages (cached chunks) to the system after a
// cycle collection. Runs on the PHP worker between two events, never inside
// a frame, so it is the iOS counterpart of gc_mem_caches() on onTrimMemory.
void release_php_memory_caches() {
    const std::size_t before = zend_memory_usage(true);
    zend_gc_collect_cycles();
    zend_mm_gc(zend_mm_get_heap());
    os_log(
        OS_LOG_DEFAULT,
        "[PamNativePerf] memory pressure: PHP heap %zu KiB -> %zu KiB",
        before / 1024,
        zend_memory_usage(true) / 1024
    );
}

bool initialize_php(RuntimeState* state) {
    setenv("PAM_NATIVE_STATE_DIR", state->state_dir.c_str(), 1);
    setenv("PAM_SYSTEM_DARK", state->dark_appearance ? "1" : "0", 1);
    const std::string cache = opcache_directory(state);
    if (!cache.empty()) {
        mkdir(cache.c_str(), 0700);
    }
    php_embed_module.ini_defaults = apply_php_ini_defaults;

    state->php_entry_argument = state->entry;
    state->php_arguments = {
        state->php_executable.data(),
        state->php_entry_argument.data(),
        nullptr,
    };

    if (php_embed_init(2, state->php_arguments.data()) == FAILURE) {
        report_error(state, "PHP Embed failed to initialize on iOS.");
        return false;
    }
    if (!register_php_runtime_api(state)) {
        pam_tree_encoder_shutdown();
        php_embed_shutdown();
        return false;
    }

    zend_unset_timeout();
    return true;
}

// --- PHP bailout guard ------------------------------------------------------
// A PHP fatal error (memory limit, uncaught exception reaching the worker,
// E_USER_ERROR, compile errors) and exit()/die() end the request with
// zend_bailout(). Outside php_execute_script() nothing installed a bailout
// address, so PHP called exit(-1): the whole app died with code 255 and the
// C++ static destructors ran on the PHP thread while UIKit and
// Metal still ran (on Android: "~EglManager() leaked an EGL context", then
// FORTIFY "pthread_mutex_lock called on a destroyed mutex"). Every PHP entry point of
// the worker runs under this guard instead: the failed request is reported as
// a fatal runtime error (debug overlay / release recovery) and the worker
// waits for the next reload. A PHP error never ends the process.

enum class RequestOutcome : std::uint8_t {
    // close(): the worker stops.
    Stop,
    // Hot reload or error recovery: start the next request.
    Reload,
    // PHP bailed out (fatal error or exit()): the request is unusable.
    Failed,
};

// Lets a bailout tell a fatal error from exit(): a fatal error replaces
// PG(last_error_message), exit() does not. Holding a reference keeps the
// previous string alive so a new message can never reuse its address.
struct LastErrorMark {
    zend_string* message = nullptr;
};

LastErrorMark mark_last_error() {
    LastErrorMark mark;
    if (PG(last_error_message) != nullptr) {
        mark.message = zend_string_copy(PG(last_error_message));
    }
    EG(exit_status) = 0;
    return mark;
}

void release_last_error(LastErrorMark& mark) {
    if (mark.message != nullptr) {
        zend_string_release(mark.message);
        mark.message = nullptr;
    }
}

std::string json_escape(const char* text, std::size_t length) {
    std::string escaped;
    escaped.reserve(length + 16);
    for (std::size_t index = 0; index < length; ++index) {
        const auto character = static_cast<unsigned char>(text[index]);
        switch (character) {
            case '"': escaped += "\\\""; break;
            case '\\': escaped += "\\\\"; break;
            case '\n': escaped += "\\n"; break;
            case '\r': escaped += "\\r"; break;
            case '\t': escaped += "\\t"; break;
            default:
                if (character < 0x20) {
                    static constexpr char kHex[] = "0123456789abcdef";
                    escaped += "\\u00";
                    escaped += kHex[character >> 4];
                    escaped += kHex[character & 0x0f];
                } else {
                    escaped += static_cast<char>(character);
                }
        }
    }
    return escaped;
}

std::string json_escape(const std::string& text) {
    return json_escape(text.data(), text.size());
}

// PAMERR1 payload (the PHP SDK's RuntimeError format) for a request PHP
// abandoned. Always fatal: release builds recover, debug builds show it.
void report_bailout(RuntimeState* state, const char* where, LastErrorMark& mark) {
    zend_string* message = PG(last_error_message);
    const bool fatal_error = message != nullptr && message != mark.message;
    std::string type;
    std::string text;
    std::string file;
    std::int64_t line = 0;
    if (fatal_error) {
        type = PG(last_error_type) == E_PARSE ? "PHP Parse error" : "PHP Fatal error";
        text.assign(ZSTR_VAL(message), ZSTR_LEN(message));
        if (PG(last_error_file) != nullptr) {
            file.assign(ZSTR_VAL(PG(last_error_file)), ZSTR_LEN(PG(last_error_file)));
        }
        line = PG(last_error_lineno);
    } else {
        type = "PHP exit";
        text = "exit(" + std::to_string(EG(exit_status))
            + ") ended the PHP request. A Pam Native app keeps running: return "
              "from the handler instead of calling exit() or die().";
        file = "Native runtime";
    }
    release_last_error(mark);
    text += std::string(" (while running ") + where + ")";
    report_error(
        state,
        "PAMERR1\n{\"type\":\"" + json_escape(type)
            + "\",\"message\":\"" + json_escape(text)
            + "\",\"file\":\"" + json_escape(file)
            + "\",\"line\":" + std::to_string(line)
            + ",\"phase\":\"terminated\",\"fatal\":true,\"frames\":[]}"
    );
}

// Runs `body` with a bailout address. Returns false (after reporting) when
// PHP bailed out. Only trivially destructible locals may live in the frames
// a bailout unwinds (call_runtime, dispatch_event, the PHP engine).
template <typename Body>
bool run_guarded(RuntimeState* state, const char* where, Body&& body) {
    LastErrorMark mark = mark_last_error();
    volatile bool completed = false;
    zend_try {
        body();
        completed = true;
    } zend_end_try();
    if (!completed) {
        report_bailout(state, where, mark);
        return false;
    }
    release_last_error(mark);
    return true;
}

// Waits on a failed request for the reload (release recovery or the debug
// overlay's Reload). Everything else belongs to the abandoned request.
bool await_reload(RuntimeState* state) {
    while (true) {
        std::unique_lock<std::mutex> lock(state->queue_mutex);
        state->queue_ready.wait(lock, [&] {
            return state->stopping.load(std::memory_order_acquire)
                || !state->events.empty();
        });
        if (state->stopping.load(std::memory_order_acquire)) {
            return false;
        }
        Event event = std::move(state->events.front());
        state->events.pop_front();
        if (event.type == EventType::Reload) {
            if (!event.payload.empty()) {
                state->entry = event.payload;
            }
            return true;
        }
    }
}

RequestOutcome run_php_request(RuntimeState* state) {
    // Shutdown can still invoke native cleanup. Its queued or delayed results
    // belong to the old PHP request, even when the new SDK starts IDs at one.
    state->module_requests.clear();
    zend_file_handle file_handle;
    zend_stream_init_filename(&file_handle, state->entry.c_str());
    // php_execute_script() installs its own bailout address: a fatal error
    // or exit() in the entry returns here with the request already over.
    LastErrorMark entry_mark = mark_last_error();
    CG(unclean_shutdown) = 0;
    const bool executed = php_execute_script(&file_handle);
    log_debug("PHP entry execution returned.");
    if (CG(unclean_shutdown) || (!executed && !EG(exception))) {
        report_bailout(state, "the app entry", entry_mark);
        return RequestOutcome::Failed;
    }
    release_last_error(entry_mark);
    if (EG(exception)) {
        report_error(state, "The Pam Native PHP entry failed during execution.");
        zend_clear_exception();
    }

    bool deferred = false;
    bool supports_continuation = false;
    bool pending_work = false;
    if (!run_guarded(state, "Runtime::deferRendering", [&] {
            deferred = enable_deferred_rendering();
            supports_continuation = deferred && runtime_has_method("haspendingwork");
            if (supports_continuation && !EG(exception)) {
                call_runtime("hasPendingWork", 0, nullptr, &pending_work);
            }
        })) {
        return RequestOutcome::Failed;
    }
    bool reload = false;
    bool preserve_state = false;
    bool draining = false;
    int events_since_gc = 0;
    auto drain_started = std::chrono::steady_clock::now();
    auto last_gc = drain_started;
    auto next_continuation = drain_started;
    while (!state->stopping.load(std::memory_order_acquire)) {
        Event event{};
        bool has_event = false;
        bool queue_empty = false;
        {
            std::unique_lock<std::mutex> lock(state->queue_mutex);
            const auto ready = [&] {
                return state->stopping.load(std::memory_order_acquire)
                    || !state->events.empty();
            };
            if (pending_work) {
                // A bounded PHP turn left work. Yield briefly before the
                // next turn; input/reload/shutdown still wakes it at once.
                // With no work the untimed wait below has zero idle polling.
                state->queue_ready.wait_until(lock, next_continuation, ready);
            } else {
                state->queue_ready.wait(lock, ready);
            }
            if (state->stopping.load(std::memory_order_acquire)) {
                break;
            }
            if (!state->events.empty()) {
                has_event = true;
                event = std::move(state->events.front());
                state->events.pop_front();
            }
            queue_empty = state->events.empty();
        }
        if (has_event && event.type == EventType::Reload) {
            if (!event.payload.empty()) {
                state->entry = event.payload;
            }
            reload = true;
            preserve_state = event.first != kReloadFresh;
            break;
        }
        const auto now = std::chrono::steady_clock::now();
        if (!draining) {
            draining = true;
            drain_started = now;
        }
        if (has_event) {
            if (event.type == EventType::Remount) {
                publish_remount(state);
            } else {
                const Event* current = &event;
                if (!run_guarded(state, "a Pam Native event", [&] {
                        dispatch_event(state, *current);
                    })) {
                    return RequestOutcome::Failed;
                }
            }
        }
        if (EG(exception)) {
            report_error(state, "Unhandled PHP exception in a Pam Native event.");
            zend_clear_exception();
        }
        if (has_event) ++events_since_gc;
        const bool interactive = has_event && event.type == EventType::Ui
            && is_interactive_event(event.second);
        if (deferred
            && !interactive
            && !queue_empty
            && std::chrono::steady_clock::now() - drain_started < std::chrono::milliseconds(12)) {
            continue;
        }
        if (deferred) {
            // Preserve queue order, but do not make the response to a
            // discrete input wait for the remaining progress/result traffic.
            if (!run_guarded(state, "Runtime::flush", [&] {
                    call_runtime("flush", 0, nullptr);
                    pending_work = false;
                    if (supports_continuation && !EG(exception)) {
                        call_runtime("hasPendingWork", 0, nullptr, &pending_work);
                    }
                })) {
                return RequestOutcome::Failed;
            }
            if (EG(exception)) {
                report_error(state, "Unhandled PHP exception while rendering.");
                zend_clear_exception();
            }
        }
        draining = false;
        const auto after = std::chrono::steady_clock::now();
        next_continuation = after + std::chrono::milliseconds(1);
        if (queue_empty
            && !pending_work
            && (events_since_gc >= 64 || after - last_gc >= std::chrono::seconds(2))) {
            // Destructors run here: they can fail like any handler.
            if (!run_guarded(state, "PHP cycle collection", [&] {
                    gc_collect_cycles();
                    // A destructor may itself schedule work.
                    if (supports_continuation && !EG(exception)) {
                        call_runtime("hasPendingWork", 0, nullptr, &pending_work);
                    }
                })) {
                return RequestOutcome::Failed;
            }
            // A render peak (a feed page of components) leaves free Zend MM
            // chunks cached in the process: give them back once more than
            // 8 MB of the heap is unused, instead of waiting for a memory
            // warning. Only runs between events, with the queue empty.
            const std::size_t heap = zend_memory_usage(true);
            const std::size_t used = zend_memory_usage(false);
            if (heap > used && heap - used > kIdleHeapSlackBytes) {
                zend_mm_gc(zend_mm_get_heap());
                os_log(
                    OS_LOG_DEFAULT,
                    "[PamNativePerf] idle PHP heap %zu KiB -> %zu KiB (used %zu KiB)",
                    heap / 1024,
                    zend_memory_usage(true) / 1024,
                    used / 1024
                );
            }
            events_since_gc = 0;
            last_gc = after;
        }
    }

    // Older SDKs and test entries may lack these methods: calling a missing
    // method from the worker is an uncaught Error, i.e. a bailout.
    if (reload && preserve_state) {
        // Hot reload: let PHP record component state (Fast Refresh style)
        // while the old components are still mounted. Best effort only.
        // App::reload() relaunches fresh, like a cold start: no checkpoint.
        if (!run_guarded(state, "Runtime::checkpointHotReload", [&] {
                if (runtime_has_method("checkpointhotreload")) {
                    call_runtime("checkpointHotReload", 0, nullptr);
                }
                if (EG(exception)) {
                    zend_clear_exception();
                }
            })) {
            return RequestOutcome::Reload;
        }
    }
    // A failing shutdown is reported; the request ends either way.
    run_guarded(state, "Runtime::shutdown", [&] {
        if (runtime_has_method("shutdown")) {
            call_runtime("shutdown", 0, nullptr);
        }
        if (EG(exception)) {
            zend_clear_exception();
        }
    });
    return reload ? RequestOutcome::Reload : RequestOutcome::Stop;
}

void runtime_loop(RuntimeState* state) {
    active_runtime = state;
    state->boot_started = std::chrono::steady_clock::now();
    const bool initialized = initialize_php(state);
    state->embed_ready = std::chrono::steady_clock::now();
    if (initialized) {
        RequestOutcome outcome = run_php_request(state);
        while (
            outcome != RequestOutcome::Stop
            && !state->stopping.load(std::memory_order_acquire)
        ) {
            // A failed request is ended right away so its memory (often the
            // exhausted memory_limit) is not held while the error shows.
            pam_tree_encoder_shutdown();
            php_request_shutdown(nullptr);
            if (outcome == RequestOutcome::Failed) {
                log_debug("PHP request failed; waiting for a reload.");
                if (!await_reload(state)) {
                    // php_embed_shutdown() ends a request itself.
                    if (php_request_startup() == FAILURE) {
                        log_error("PHP request could not restart before shutdown.");
                    }
                    break;
                }
            } else {
                log_debug("Restarting PHP request for hot reload.");
            }
            // The previous request (and its lazy autoloads) is gone: the
            // hot reload client may now swap edited files in place.
            run_reload_prepare(state);
            SG(request_info).argc = 2;
            SG(request_info).argv = state->php_arguments.data();
            if (php_request_startup() == FAILURE) {
                report_error(state, "PHP request failed to restart during hot reload.");
                break;
            }
            if (!register_php_runtime_api(state)) {
                break;
            }
            zend_unset_timeout();
            SG(headers_sent) = 1;
            SG(request_info).no_headers = 1;
            php_register_variable("PHP_SELF", "-", nullptr);
            outcome = run_php_request(state);
        }
        pam_tree_encoder_shutdown();
        php_embed_shutdown();
    }
    // Releases a preparation that never reached a request boundary.
    run_reload_prepare(state);
    active_runtime = nullptr;
}

void enqueue(RuntimeState* state, Event event, bool coalesce) {
    if (state == nullptr || state->stopping.load(std::memory_order_acquire)) {
        return;
    }
    const std::size_t limit = event.type == EventType::ModuleResult
        ? kMaxModuleResultBytes
        : kMaxEventBytes;
    if (event.payload.size() > limit) {
        return;
    }

    {
        std::lock_guard<std::mutex> lock(state->queue_mutex);
        if (coalesce) {
            for (auto iterator = state->events.rbegin(); iterator != state->events.rend(); ++iterator) {
                if (
                    iterator->type == event.type
                    && iterator->first == event.first
                    && iterator->second == event.second
                ) {
                    iterator->payload = std::move(event.payload);
                    state->queue_ready.notify_one();
                    return;
                }
            }
        }

        if (state->events.size() >= kMaxQueuedEvents) {
            if (event.type == EventType::Ui) {
                return;
            }
            // Results and reloads are completion/lifecycle signals, not
            // disposable input. Reclaim an older UI slot under pressure and
            // allow an all-critical queue to drain without losing callbacks.
            auto disposable = state->events.begin();
            while (
                disposable != state->events.end()
                && disposable->type != EventType::Ui
            ) {
                ++disposable;
            }
            if (disposable != state->events.end()) {
                state->events.erase(disposable);
            }
        }

        if (event.type == EventType::Ui) {
            state->events.push_back(std::move(event));
        } else {
            // Retain FIFO order for critical results/reloads, ahead of input
            // that can be safely delayed or coalesced.
            auto insertion = state->events.begin();
            while (
                insertion != state->events.end()
                && insertion->type != EventType::Ui
            ) {
                ++insertion;
            }
            state->events.insert(insertion, std::move(event));
        }
    }

    state->queue_ready.notify_one();
}

RuntimeState* from_handle(uint64_t handle) {
    return reinterpret_cast<RuntimeState*>(static_cast<std::uintptr_t>(handle));
}

}  // namespace

uint64_t pam_native_runtime_start(
    const char* entry,
    const char* state_directory,
    float width_dp,
    float height_dp,
    float text_scale,
    bool dark_appearance,
    PamNativeBatchCallback on_batch,
    PamNativeCallCallback on_call,
    PamNativeTypedCallCallback on_typed_call,
    PamNativeErrorCallback on_error
) {
    if (
        entry == nullptr
        || state_directory == nullptr
        || width_dp <= 0
        || height_dp <= 0
        || text_scale <= 0
    ) {
        return 0;
    }

    if (
        on_batch == nullptr
        || on_call == nullptr
        || on_typed_call == nullptr
        || on_error == nullptr
    ) {
        return 0;
    }

    auto state = std::make_unique<RuntimeState>();
    state->callbacks = PamNativeRuntimeCallbacks{
        on_batch,
        on_call,
        on_typed_call,
        on_error,
    };
    state->entry = entry;
    state->state_dir = state_directory;
    state->dark_appearance = dark_appearance;
    state->width = width_dp;
    state->height = height_dp;
    state->text_scale = text_scale;

#ifdef PAM_BENCH
    const auto pam_bench_init_start = std::chrono::steady_clock::now();
#endif
    state->engine = pam_native_engine_new();
    const auto entry_separator = state->entry.find_last_of("/\\");
    const auto asset_root = entry_separator == std::string::npos
        ? std::string()
        : state->entry.substr(0, entry_separator);
    const auto asset_root_status = asset_root.empty()
        ? PAM_STATUS_SUCCESS
        : pam_native_engine_set_asset_root(
            state->engine,
            reinterpret_cast<const uint8_t*>(asset_root.data()),
            asset_root.size()
        );
    if (
        state->engine == nullptr
        || asset_root_status != PAM_STATUS_SUCCESS
        || pam_native_engine_set_viewport(state->engine, width_dp, height_dp)
            != PAM_STATUS_SUCCESS
        || pam_native_engine_set_text_scale(state->engine, text_scale)
            != PAM_STATUS_SUCCESS
    ) {
        if (state->engine != nullptr) {
            pam_native_engine_free(state->engine);
            state->engine = nullptr;
        }
        return 0;
    }
    if (host_text_measurer.load() != nullptr) {
        pam_native_engine_set_text_measurer(state->engine, measure_text, state.get());
    }
    // Modal/BottomSheet hosts are views inside the PAM window: full-screen
    // modals overlay every safe edge and sheets never reach the top edge.
    pam_native_engine_set_surface_policy(state->engine, 0, nullptr);
    {
        std::lock_guard<std::mutex> lock(boot_safe_area_mutex);
        if (boot_safe_area_set) {
            pam_native_engine_set_safe_area_insets(
                state->engine,
                boot_safe_area[0],
                boot_safe_area[1],
                boot_safe_area[2],
                boot_safe_area[3]
            );
        }
    }

#ifdef PAM_BENCH
    pam_bench::engine_init_ns += std::chrono::duration_cast<std::chrono::nanoseconds>(
        std::chrono::steady_clock::now() - pam_bench_init_start
    ).count();
#endif
    auto handle = reinterpret_cast<uint64_t>(state.get());
    state->worker = std::thread(runtime_loop, state.get());
    state.release();

    return handle;
}

void pam_native_ios_set_text_measurer(PamNativeMeasureTextCallback callback) {
    host_text_measurer.store(callback);
}

void pam_native_ios_set_switch_size(float width, float height) {
    pam_native_engine_set_switch_size(width, height);
}

void pam_native_ios_set_crypto_provider(PamNativeCryptoCallback callback) {
    host_crypto_provider.store(callback);
}

void pam_native_ios_set_boot_safe_area_insets(float left, float top, float right, float bottom) {
    std::lock_guard<std::mutex> lock(boot_safe_area_mutex);
    boot_safe_area = {left, top, right, bottom};
    boot_safe_area_set = true;
}

void pam_native_runtime_set_safe_area_insets(
    uint64_t handle,
    float left,
    float top,
    float right,
    float bottom
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr) {
        return;
    }
    std::lock_guard<std::mutex> lock(state->engine_mutex);
    PAM_BENCH_TIME(engine_commit_ns);
    pam_native_engine_set_safe_area_insets(state->engine, left, top, right, bottom);
}

void pam_native_runtime_relayout(
    uint64_t handle,
    float width_dp,
    float height_dp,
    float text_scale,
    bool dark_appearance
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || width_dp <= 0 || height_dp <= 0 || text_scale <= 0) {
        return;
    }

    state->dark_appearance = dark_appearance;
    setenv("PAM_SYSTEM_DARK", state->dark_appearance ? "1" : "0", 1);

    PamNativeBuffer batch{nullptr, 0, 0};
    PamStatus status;
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        PAM_BENCH_TIME(engine_commit_ns);
        status = pam_native_engine_relayout_with_metrics(
            state->engine,
            width_dp,
            height_dp,
            text_scale,
            &batch
        );
    }

    if (status != PAM_STATUS_SUCCESS) {
        report_error(state, "Pam Native could not update the viewport.");
        return;
    }
    publish_batch(state, batch);
}

void pam_native_runtime_set_keyboard_inset(
    uint64_t handle,
    float bottom,
    float width_dp,
    float height_dp,
    float text_scale
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || width_dp <= 0 || height_dp <= 0 || text_scale <= 0) {
        return;
    }
    PamNativeBuffer batch{nullptr, 0, 0};
    PamStatus status;
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        PAM_BENCH_TIME(engine_commit_ns);
        uint8_t changed = 0;
        status = pam_native_engine_set_keyboard_inset(state->engine, bottom, &changed);
        if (status != PAM_STATUS_SUCCESS || changed == 0) {
            return;
        }
        // Lay the trailing panning KeyboardAvoidingView out above the
        // keyboard in the same runloop turn as the keyboard notification.
        status = pam_native_engine_relayout_with_metrics(
            state->engine,
            width_dp,
            height_dp,
            text_scale,
            &batch
        );
    }
    if (status != PAM_STATUS_SUCCESS) {
        pam_native_buffer_free(batch);
        return;
    }
    publish_batch(state, batch);
}

void pam_native_runtime_set_surface_keyboard_inset(
    uint64_t handle,
    uint64_t surface,
    float bottom,
    float width_dp,
    float height_dp,
    float text_scale
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || surface == 0 || width_dp <= 0 || height_dp <= 0 || text_scale <= 0) {
        return;
    }
    PamNativeBuffer batch{nullptr, 0, 0};
    PamStatus status;
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        PAM_BENCH_TIME(engine_commit_ns);
        uint8_t changed = 0;
        status = pam_native_engine_set_surface_keyboard_inset(state->engine, surface, bottom, &changed);
        if (status != PAM_STATUS_SUCCESS || changed == 0) {
            return;
        }
        // Lay the modal's keyboard avoiding content out in the same runloop
        // turn as the keyboard notification (inside its animation block).
        status = pam_native_engine_relayout_with_metrics(
            state->engine,
            width_dp,
            height_dp,
            text_scale,
            &batch
        );
    }
    if (status != PAM_STATUS_SUCCESS) {
        pam_native_buffer_free(batch);
        return;
    }
    publish_batch(state, batch);
}

void pam_native_runtime_set_child_visibility(uint64_t handle, uint64_t owner, uint64_t child, bool visible) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || owner == 0 || child == 0) {
        return;
    }
    PamNativeBuffer batch{nullptr, 0, 0};
    PamStatus status;
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        PAM_BENCH_TIME(engine_commit_ns);
        status = pam_native_engine_set_native_child_visibility(
            state->engine, owner, child, visible ? 1 : 0, &batch
        );
    }
    if (status == PAM_STATUS_SUCCESS) {
        publish_batch(state, batch);
    } else {
        pam_native_buffer_free(batch);
    }
}

void pam_native_runtime_set_refresh_rate(uint64_t handle, double refresh_rate_hz) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || refresh_rate_hz <= 0) {
        return;
    }
    std::lock_guard<std::mutex> lock(state->engine_mutex);
    PAM_BENCH_TIME(engine_commit_ns);
    pam_native_engine_set_refresh_rate(state->engine, refresh_rate_hz);
}

void pam_native_runtime_dispatch_event(
    uint64_t handle,
    int64_t node_id,
    int event_kind,
    const uint8_t* payload,
    size_t payload_size
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr) {
        return;
    }

    std::string bytes;
    if (payload != nullptr && payload_size > 0) {
        if (payload_size > kMaxEventBytes) {
            return;
        }
        bytes.assign(reinterpret_cast<const char*>(payload), payload_size);
    }

    enqueue(
        state,
        Event{
            EventType::Ui,
            node_id,
            static_cast<std::int32_t>(event_kind),
            std::move(bytes),
        },
        event_kind == 2 || event_kind == 9 || event_kind == 16 ||
            event_kind == 17 || event_kind == 18
    );
}

void pam_native_runtime_dispatch_module_result(
    uint64_t handle,
    int64_t request_id,
    int status,
    const uint8_t* payload,
    size_t payload_size
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr) {
        return;
    }

    if (payload == nullptr && payload_size != 0) {
        return;
    }
    if (payload_size > kMaxModuleResultBytes) {
        enqueue(
            state,
            Event{
                EventType::ModuleResult,
                request_id,
                kModuleResultFailure,
                oversized_module_result_message(payload_size),
            },
            false
        );
        return;
    }

    std::string bytes;
    if (payload_size > 0) {
        bytes.assign(reinterpret_cast<const char*>(payload), payload_size);
    }

    enqueue(
        state,
        Event{
            EventType::ModuleResult,
            request_id,
            status,
            std::move(bytes),
        },
        false
    );
}

void pam_native_runtime_remount(uint64_t handle, PamNativeBatchCallback on_remount) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr) {
        return;
    }
    state->on_remount.store(on_remount);
    enqueue(state, Event{EventType::Remount, 0, 0, std::string()}, false);
}

namespace {
void enqueue_prepared_reload(
    uint64_t handle,
    const char* entry,
    PamNativeReloadPrepareCallback prepare,
    void* context,
    std::int64_t mode
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || entry == nullptr) {
        if (prepare != nullptr) {
            prepare(context);
        }
        return;
    }
    PamNativeReloadPrepareCallback previous = nullptr;
    void* previous_context = nullptr;
    {
        std::lock_guard<std::mutex> lock(state->reload_prepare_mutex);
        previous = state->reload_prepare;
        previous_context = state->reload_prepare_context;
        state->reload_prepare = prepare;
        state->reload_prepare_context = context;
    }
    if (previous != nullptr) {
        // Superseded before a request boundary: release it without waiting.
        previous(previous_context);
    }
    enqueue(state, Event{EventType::Reload, mode, 0, std::string(entry)}, false);
}
}  // namespace

void pam_native_runtime_reload_prepared(
    uint64_t handle,
    const char* entry,
    PamNativeReloadPrepareCallback prepare,
    void* context
) {
    enqueue_prepared_reload(handle, entry, prepare, context, 0);
}

void pam_native_runtime_reload_fresh_prepared(
    uint64_t handle,
    const char* entry,
    PamNativeReloadPrepareCallback prepare,
    void* context
) {
    enqueue_prepared_reload(handle, entry, prepare, context, kReloadFresh);
}

void pam_native_runtime_reload(uint64_t handle, const char* entry) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || entry == nullptr) {
        return;
    }

    enqueue(
        state,
        Event{
            EventType::Reload,
            0,
            0,
            std::string(entry),
        },
        false
    );
}

void pam_native_runtime_reload_fresh(uint64_t handle, const char* entry) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || entry == nullptr) {
        return;
    }
    enqueue(state, Event{EventType::Reload, kReloadFresh, 0, std::string(entry)}, false);
}

void pam_native_runtime_stats(uint64_t handle, uint64_t values[PAM_NATIVE_MAX_STAT_VALUES]) {
    RuntimeState* state = from_handle(handle);
    const uint64_t fallback[PAM_NATIVE_MAX_STAT_VALUES] = {0};

    if (state == nullptr) {
        memcpy(values, fallback, sizeof(fallback));
        return;
    }

    PamNativeStats stats{};
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        if (pam_native_engine_stats(state->engine, &stats) != PAM_STATUS_SUCCESS) {
            memcpy(values, fallback, sizeof(fallback));
            return;
        }
    }

    values[0] = stats.commits;
    values[1] = stats.nodes;
    values[2] = stats.created;
    values[3] = stats.removed;
    values[4] = stats.updated;
    values[5] = stats.retained_bytes;
    values[6] = stats.full_commits;
    values[7] = stats.patch_commits;
    values[8] = stats.input_bytes;
    values[9] = stats.output_bytes;
    values[10] = stats.decode_p95_micros;
    values[11] = stats.reconcile_p95_micros;
    values[12] = stats.layout_p95_micros;
    values[13] = stats.encode_p95_micros;
    values[14] = stats.coalesced_commands;
    values[15] = stats.buffer_reuses;
    values[16] = stats.reused_buffer_bytes;
    values[17] = stats.measured_frames;
    values[18] = stats.deadline_misses;
}

void pam_native_runtime_release_batch(uint64_t batch_handle) {
    std::unique_ptr<PublishedBatch> batch{
        reinterpret_cast<PublishedBatch*>(batch_handle)
    };
}

void pam_native_runtime_stop(uint64_t handle) {
    auto* state = from_handle(handle);
    if (state == nullptr) {
        return;
    }

    state->stopping.store(true, std::memory_order_release);
    {
        std::lock_guard<std::mutex> lock(state->queue_mutex);
        state->queue_ready.notify_one();
    }
    if (state->worker.joinable()) {
        state->worker.join();
    }

    std::lock_guard<std::mutex> lock(state->engine_mutex);
    if (state->engine != nullptr) {
        pam_native_engine_free(state->engine);
        state->engine = nullptr;
    }
    delete state;
}

// Shared with Android: one translation unit keeps the Xcode project unchanged.
#include "pam_tree_encoder.cpp"
