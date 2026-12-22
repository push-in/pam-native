#include <jni.h>
#include <dlfcn.h>
#include <malloc.h>
#include <sys/stat.h>
#include <sys/resource.h>
#include <ftw.h>
#include <cstdio>
#include <unistd.h>
#include <android/log.h>
#include <android/trace.h>

#include <sapi/embed/php_embed.h>
#include <Zend/zend_alloc.h>
#include <Zend/zend_execute.h>
#include <Zend/zend_exceptions.h>

#include <algorithm>
#include <array>
#include <atomic>
#include <chrono>
#include <condition_variable>
#include <cstdlib>
#include <cstdint>
#include <cstring>
#include <deque>
#include <memory>
#include <mutex>
#include <string>
#include <thread>
#include <utility>
#include <unordered_map>

#include "pam_native_engine.h"
#include "pam_tree_encoder.h"

// The PHP SDK and the tree encoder use 64-bit integers (node ids, ARGB
// colors). PAM's 32-bit Android runtimes (armeabi-v7a, x86) keep them too;
// a stock 32-bit PHP build does not, and must not link.
static_assert(SIZEOF_ZEND_LONG == 8, "PAM Native needs a PHP runtime with 64-bit integers");

namespace {

constexpr char kLogTag[] = "PamNative";
constexpr std::size_t kMaxEventBytes = 1024 * 1024;
// Module results (file reads, base64 media, large JSON) may legitimately be
// bigger than UI events. Anything above this is never dropped silently: PHP
// receives a failure so its callback always runs.
constexpr std::size_t kMaxModuleResultBytes = 32 * 1024 * 1024;
constexpr std::int32_t kModuleResultFailure = 2;

std::string oversized_module_result_message(std::size_t size) {
    return "Native module result exceeds the bridge limit (" + std::to_string(size)
        + " bytes > " + std::to_string(kMaxModuleResultBytes) + " bytes)";
}
constexpr std::size_t kMaxQueuedEvents = 1024;
// Upper bound for draining the event queue before rendering once.
constexpr auto kFlushBudget = std::chrono::milliseconds(12);
// Cycle collection runs when idle, not after every event.
constexpr int kGcEventInterval = 64;
constexpr auto kGcIdleInterval = std::chrono::seconds(2);
// Free Zend MM chunks kept after a render peak above this are returned to
// the system after an idle cycle collection (iOS bridge parity).
constexpr std::size_t kIdleHeapSlackBytes = 8 * 1024 * 1024;

enum class EventType : std::uint8_t {
    Ui = 1,
    ModuleResult = 2,
    // `first` is kReloadFresh for App::reload() (no hot reload checkpoint).
    Reload = 3,
    // Engine-only work (no PHP): applied on the worker so the UI thread never
    // waits on the engine lock or decodes a batch synchronously.
    ChildVisibility = 4,
    // A new host surface (recreated Activity) attached to the live runtime:
    // publish the retained tree as a full mount, in order with other batches.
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
    // Async trace slice from enqueue() to the worker taking the event (0: none).
    std::int32_t trace_cookie = 0;
};

struct RuntimeState {
    JavaVM* vm = nullptr;
    jobject runtime = nullptr;
    jmethodID on_batch = nullptr;
    jmethodID on_call = nullptr;
    jmethodID on_typed_call = nullptr;
    jmethodID on_error = nullptr;
    jmethodID on_request_released = nullptr;
    jmethodID on_measure_text = nullptr;
    jmethodID on_remount = nullptr;
    jmethodID on_crypto = nullptr;
    std::string entry;
    std::string state_dir;
    std::string php_executable = "pam-native";
    std::string php_entry_argument;
    std::array<char*, 3> php_arguments = {nullptr, nullptr, nullptr};
    bool dark_appearance = false;
    PamNativeEngineHandle* engine = nullptr;
    std::mutex engine_mutex;
    std::mutex queue_mutex;
    std::condition_variable queue_ready;
    std::deque<Event> events;
    // Only the PHP worker accesses this map. Native completions enqueue opaque
    // tokens; a new PHP request invalidates old callbacks before reusing IDs.
    std::int64_t next_module_token = 1;
    std::unordered_map<std::int64_t, std::int64_t> module_requests;
    std::thread worker;
    std::atomic<bool> stopping = false;
    std::mutex stats_mutex;
    std::array<jlong, 19> last_stats{};
};

// Interactive input that must not wait behind module results or scroll/
// progress traffic: press, change, back, long press, submit, toggle, key
// press, modal close requests, menu actions and navigation gesture pops.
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

int event_priority(const Event& event) {
    if (event.type == EventType::Ui) {
        return is_interactive_event(event.second) ? 0 : 2;
    }
    return 1;
}

struct PublishedBatch {
    explicit PublishedBatch(PamNativeBuffer value) : buffer(value) {}

    ~PublishedBatch() {
        pam_native_buffer_free(buffer);
    }

    PamNativeBuffer buffer;
};

thread_local RuntimeState* active_runtime = nullptr;

void log_error(const std::string& message) {
    __android_log_print(ANDROID_LOG_ERROR, kLogTag, "%s", message.c_str());
}

void log_debug(const char* message) {
    __android_log_print(ANDROID_LOG_INFO, kLogTag, "%s", message);
}

// Per-frame tracing: verbose in debug builds, compiled out of release
// (CMake Release/RelWithDebInfo define NDEBUG), so a scroll that commits
// frames never writes one logcat line each.
#ifdef NDEBUG
inline void log_frame_trace(const char*) {}
#else
inline void log_frame_trace(const char* message) {
    __android_log_print(ANDROID_LOG_VERBOSE, kLogTag, "%s", message);
}
#endif

// Trace sections of one PHP state update, from the timer or input that
// starts it to the batch it publishes (board #730; Perfetto/systrace, read
// by the phpStateStream macrobenchmark), and of the PHP boot on a cold start
// (board #731, read by the coldStartup macrobenchmark). ATrace_isEnabled()
// is a single atomic load: outside a trace capture (every normal run) no
// section, slice or counter call is made. A null name traces nothing.
class TraceSection {
public:
    explicit TraceSection(const char* name) : active_(name != nullptr && ATrace_isEnabled()) {
        if (active_) {
            ATrace_beginSection(name);
        }
    }
    ~TraceSection() {
        if (active_) {
            ATrace_endSection();
        }
    }
    TraceSection(const TraceSection&) = delete;
    TraceSection& operator=(const TraceSection&) = delete;

private:
    bool active_;
};

std::atomic<std::int32_t> next_trace_cookie{1};

// Async slices and counters are API 29+ and minSdk is 26: looked up in
// libandroid once instead of linked (null below API 29).
struct AsyncTraceApi {
    void (*begin)(const char*, std::int32_t) = nullptr;
    void (*end)(const char*, std::int32_t) = nullptr;
    void (*counter)(const char*, std::int64_t) = nullptr;
};

const AsyncTraceApi& async_trace_api() {
    static const AsyncTraceApi api = [] {
        AsyncTraceApi found;
        found.begin = reinterpret_cast<void (*)(const char*, std::int32_t)>(
            dlsym(RTLD_DEFAULT, "ATrace_beginAsyncSection"));
        found.end = reinterpret_cast<void (*)(const char*, std::int32_t)>(
            dlsym(RTLD_DEFAULT, "ATrace_endAsyncSection"));
        found.counter = reinterpret_cast<void (*)(const char*, std::int64_t)>(
            dlsym(RTLD_DEFAULT, "ATrace_setCounter"));
        return found;
    }();
    return api;
}

std::int32_t begin_async_trace(const char* name) {
    if (name == nullptr || !ATrace_isEnabled()) {
        return 0;
    }
    const AsyncTraceApi& api = async_trace_api();
    if (api.begin == nullptr || api.end == nullptr) {
        return 0;
    }
    std::int32_t cookie = next_trace_cookie.fetch_add(1, std::memory_order_relaxed);
    if (cookie == 0) {
        cookie = next_trace_cookie.fetch_add(1, std::memory_order_relaxed);
    }
    api.begin(name, cookie);
    return cookie;
}

void end_async_trace(const char* name, std::int32_t cookie) {
    if (cookie == 0 || name == nullptr) {
        return;
    }
    // A non-zero cookie means begin_async_trace() found both functions.
    async_trace_api().end(name, cookie);
}

void trace_counter(const char* name, std::int64_t value) {
    if (!ATrace_isEnabled()) {
        return;
    }
    const AsyncTraceApi& api = async_trace_api();
    if (api.counter != nullptr) {
        api.counter(name, value);
    }
}

// The wait between a native thread queueing an event and the PHP worker
// taking it: a busy worker (a long render) shows up here.
const char* queue_trace_name(EventType type) {
    switch (type) {
        case EventType::Ui:
            return "PamNative.queue.event";
        case EventType::ModuleResult:
            return "PamNative.queue.result";
        default:
            return nullptr;
    }
}

// PHP error_log()/log_errors output. The embed SAPI writes it to stderr,
// which Android discards; route it to logcat for the whole process lifetime
// (the runtime outlives Activities since it is re-attached to new hosts).
void pam_php_log_message(const char* message, int syslog_type) {
    if (message == nullptr) return;
    const int priority = syslog_type <= 3 ? ANDROID_LOG_ERROR
        : syslog_type == 4 ? ANDROID_LOG_WARN
        : ANDROID_LOG_INFO;
    __android_log_print(priority, "PamPHP", "%s", message);
}

class AttachedEnvironment {
public:
    explicit AttachedEnvironment(JavaVM* vm) : vm_(vm) {
        if (vm_->GetEnv(reinterpret_cast<void**>(&env_), JNI_VERSION_1_6) != JNI_OK) {
            if (vm_->AttachCurrentThread(&env_, nullptr) == JNI_OK) {
                attached_ = true;
            } else {
                env_ = nullptr;
            }
        }
    }

    ~AttachedEnvironment() {
        if (attached_) {
            vm_->DetachCurrentThread();
        }
    }

    JNIEnv* get() const { return env_; }

private:
    JavaVM* vm_;
    JNIEnv* env_ = nullptr;
    bool attached_ = false;
};

jstring new_ascii_string(JNIEnv* env, const std::uint8_t* data, std::size_t length) {
    std::string value(reinterpret_cast<const char*>(data == nullptr ? reinterpret_cast<const std::uint8_t*>("") : data), data == nullptr ? 0 : length);
    for (char& character : value) {
        if (static_cast<unsigned char>(character) >= 0x80 || character == '\0') {
            character = '?';
        }
    }
    return env->NewStringUTF(value.c_str());
}

// Text boxes are measured by the same Android text stack that draws them,
// like React Native's Yoga measure functions (see text_measure.rs).
std::int32_t measure_text(
    void* context,
    const PamTextMeasureRequest* request,
    PamTextMeasureResult* result
) {
    auto* state = static_cast<RuntimeState*>(context);
    if (state == nullptr || request == nullptr || result == nullptr
        || state->on_measure_text == nullptr || state->runtime == nullptr) {
        return 0;
    }
    AttachedEnvironment attached(state->vm);
    JNIEnv* env = attached.get();
    if (env == nullptr || env->PushLocalFrame(16) != JNI_OK) {
        if (env != nullptr) {
            env->ExceptionClear();
        }
        return 0;
    }
    const auto text_length = static_cast<jsize>(std::min<std::size_t>(request->text_length, 1U << 30));
    jbyteArray text = env->NewByteArray(text_length);
    jbyteArray spans = env->NewByteArray(static_cast<jsize>(request->spans_length));
    jfloatArray output = env->NewFloatArray(4);
    jstring family = new_ascii_string(env, request->font_family, request->font_family_length);
    jstring features = new_ascii_string(env, request->font_features, request->font_features_length);
    jboolean measured = JNI_FALSE;
    if (text != nullptr && spans != nullptr && output != nullptr && family != nullptr && features != nullptr) {
        if (text_length > 0) {
            env->SetByteArrayRegion(text, 0, text_length, reinterpret_cast<const jbyte*>(request->text));
        }
        if (request->spans_length > 0) {
            env->SetByteArrayRegion(spans, 0, static_cast<jsize>(request->spans_length), reinterpret_cast<const jbyte*>(request->spans));
        }
        measured = env->CallBooleanMethod(
            state->runtime,
            state->on_measure_text,
            static_cast<jlong>(request->node_id),
            text,
            spans,
            family,
            features,
            static_cast<jfloat>(request->font_size),
            static_cast<jfloat>(request->font_scale),
            static_cast<jfloat>(request->letter_spacing),
            static_cast<jfloat>(request->line_height),
            static_cast<jfloat>(request->available_width),
            static_cast<jint>(request->font_weight),
            static_cast<jboolean>(request->italic != 0),
            static_cast<jboolean>(request->include_font_padding != 0),
            static_cast<jint>(request->text_transform),
            static_cast<jint>(request->break_strategy),
            static_cast<jint>(request->hyphenation),
            static_cast<jint>(std::min<std::uint32_t>(request->max_lines, 0x7fffffff)),
            output
        );
    }
    if (env->ExceptionCheck()) {
        env->ExceptionDescribe();
        env->ExceptionClear();
        measured = JNI_FALSE;
    }
    if (measured == JNI_TRUE) {
        std::array<jfloat, 4> values{};
        env->GetFloatArrayRegion(output, 0, 4, values.data());
        result->width = values[0];
        result->height = values[1];
        result->first_baseline = values[2];
        result->line_count = static_cast<std::uint32_t>(std::max(0.0F, values[3]));
    }
    env->PopLocalFrame(nullptr);
    return measured == JNI_TRUE ? 1 : 0;
}

void report_error(RuntimeState* state, const std::string& message) {
    log_error(message);
    AttachedEnvironment attached(state->vm);
    JNIEnv* env = attached.get();
    if (env == nullptr) {
        return;
    }
    jstring java_message = env->NewStringUTF(message.c_str());
    if (java_message != nullptr) {
        env->CallVoidMethod(state->runtime, state->on_error, java_message);
        env->DeleteLocalRef(java_message);
    }
    if (env->ExceptionCheck()) {
        env->ExceptionClear();
    }
}

void publish_batch(RuntimeState* state, PamNativeBuffer buffer) {
    std::unique_ptr<PublishedBatch> published =
        std::make_unique<PublishedBatch>(buffer);
    AttachedEnvironment attached(state->vm);
    JNIEnv* env = attached.get();
    if (env == nullptr
        || buffer.data == nullptr
        || buffer.length == 0
        || buffer.length > static_cast<std::size_t>(INT32_MAX)) {
        return;
    }
    jobject batch = env->NewDirectByteBuffer(
        buffer.data,
        static_cast<jlong>(buffer.length)
    );
    if (batch == nullptr) {
        return;
    }
    const auto handle =
        static_cast<jlong>(reinterpret_cast<std::uintptr_t>(published.get()));
    const jboolean accepted =
        env->CallBooleanMethod(state->runtime, state->on_batch, batch, handle);
    env->DeleteLocalRef(batch);
    if (env->ExceptionCheck()) {
        env->ExceptionDescribe();
        env->ExceptionClear();
        return;
    }
    if (accepted == JNI_TRUE) {
        published.release();
    }
}

// Always calls back (with a null buffer when there is no tree yet) so the
// host can close its remount window.
void publish_remount(RuntimeState* state) {
    PamNativeBuffer buffer{nullptr, 0, 0};
    PamStatus status;
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        status = pam_native_engine_remount(state->engine, &buffer);
    }
    if (status != PAM_STATUS_SUCCESS) {
        pam_native_buffer_free(buffer);
        buffer = PamNativeBuffer{nullptr, 0, 0};
    }
    std::unique_ptr<PublishedBatch> published =
        std::make_unique<PublishedBatch>(buffer);
    AttachedEnvironment attached(state->vm);
    JNIEnv* env = attached.get();
    if (env == nullptr || state->on_remount == nullptr) {
        return;
    }
    jobject batch = nullptr;
    if (buffer.data != nullptr
        && buffer.length > 0
        && buffer.length <= static_cast<std::size_t>(INT32_MAX)) {
        batch = env->NewDirectByteBuffer(buffer.data, static_cast<jlong>(buffer.length));
    }
    const auto handle = batch == nullptr
        ? static_cast<jlong>(0)
        : static_cast<jlong>(reinterpret_cast<std::uintptr_t>(published.get()));
    const jboolean accepted =
        env->CallBooleanMethod(state->runtime, state->on_remount, batch, handle);
    if (batch != nullptr) {
        env->DeleteLocalRef(batch);
    }
    if (env->ExceptionCheck()) {
        env->ExceptionDescribe();
        env->ExceptionClear();
        return;
    }
    if (accepted == JNI_TRUE && batch != nullptr) {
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
    AttachedEnvironment attached(state->vm);
    JNIEnv* env = attached.get();
    if (env == nullptr || payload_length > static_cast<std::size_t>(INT32_MAX)) {
        return;
    }
    jstring java_module = env->NewStringUTF(module);
    jstring java_method = env->NewStringUTF(method);
    jbyteArray java_payload = env->NewByteArray(static_cast<jsize>(payload_length));
    if (java_module == nullptr || java_method == nullptr || java_payload == nullptr) {
        if (java_module != nullptr) env->DeleteLocalRef(java_module);
        if (java_method != nullptr) env->DeleteLocalRef(java_method);
        if (java_payload != nullptr) env->DeleteLocalRef(java_payload);
        return;
    }
    if (payload_length > 0) {
        env->SetByteArrayRegion(
            java_payload,
            0,
            static_cast<jsize>(payload_length),
            reinterpret_cast<const jbyte*>(payload)
        );
    }
    env->CallVoidMethod(
        state->runtime,
        state->on_call,
        static_cast<jlong>(retain_module_request(state, request_id)),
        java_module,
        java_method,
        java_payload
    );
    env->DeleteLocalRef(java_payload);
    env->DeleteLocalRef(java_method);
    env->DeleteLocalRef(java_module);
    if (env->ExceptionCheck()) {
        env->ExceptionDescribe();
        env->ExceptionClear();
    }
}

void publish_typed_call(
    RuntimeState* state,
    std::int64_t request_id,
    std::int32_t operation,
    const char* payload,
    std::size_t payload_length
) {
    AttachedEnvironment attached(state->vm);
    JNIEnv* env = attached.get();
    if (env == nullptr || payload_length > static_cast<std::size_t>(INT32_MAX)) {
        return;
    }
    jbyteArray java_payload = env->NewByteArray(static_cast<jsize>(payload_length));
    if (java_payload == nullptr) {
        return;
    }
    if (payload_length > 0) {
        env->SetByteArrayRegion(
            java_payload,
            0,
            static_cast<jsize>(payload_length),
            reinterpret_cast<const jbyte*>(payload)
        );
    }
    env->CallVoidMethod(
        state->runtime,
        state->on_typed_call,
        static_cast<jlong>(retain_module_request(state, request_id)),
        static_cast<jint>(operation),
        java_payload
    );
    env->DeleteLocalRef(java_payload);
    if (env->ExceptionCheck()) {
        env->ExceptionDescribe();
        env->ExceptionClear();
    }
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
    if (state == nullptr) {
        RETURN_FALSE;
    }
    log_frame_trace("Received a PHP render frame.");

    PamNativeBuffer batch{nullptr, 0, 0};
    PamStatus status;
    std::string detail;
    {
        TraceSection section("PamNative.engine.commit");
        std::lock_guard<std::mutex> lock(state->engine_mutex);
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
                "Pam Native rejected an incremental render frame; "
                "requesting a full-tree recovery. " + detail
            );
        } else {
            report_error(
                state,
                "Pam Native rejected an invalid render frame. " + detail
            );
        }
        RETURN_FALSE;
    }
    // The PHP frame (props/patches) and the engine's batch for the host.
    trace_counter("PamNative.frameBytes", static_cast<std::int64_t>(frame_length));
    trace_counter("PamNative.batchBytes", static_cast<std::int64_t>(batch.length));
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
    publish_call(state, request_id, module, method, payload, payload_length);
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
        request_id,
        static_cast<std::int32_t>(operation),
        payload,
        payload_length
    );
    RETURN_TRUE;
}

// Pam\Native\Crypto on the device (the PHP runtime has no ext-sodium or
// ext-openssl): 1 = Ed25519 verify (key = public key, nonce = signature,
// input = message) -> bool; 2 = AES-256-GCM seal -> ciphertext . tag | false;
// 3 = AES-256-GCM open (input = ciphertext . tag) -> plaintext | false.
// null: this host has no crypto provider. Runs synchronously on the PHP
// worker through PamRuntime.onNativeCrypto (PamCrypto.kt).
constexpr zend_long kCryptoEd25519Verify = 1;
constexpr zend_long kCryptoAes256GcmEncrypt = 2;
constexpr zend_long kCryptoAes256GcmDecrypt = 3;
constexpr std::size_t kMaxCryptoInputBytes = 64 * 1024 * 1024;

jbyteArray new_byte_array(JNIEnv* env, const char* data, std::size_t length) {
    jbyteArray array = env->NewByteArray(static_cast<jsize>(length));
    if (array != nullptr && length > 0) {
        env->SetByteArrayRegion(array, 0, static_cast<jsize>(length), reinterpret_cast<const jbyte*>(data));
    }
    return array;
}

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

    RuntimeState* state = active_runtime;
    if (state == nullptr || state->on_crypto == nullptr) {
        RETURN_NULL();
    }
    if (operation < kCryptoEd25519Verify || operation > kCryptoAes256GcmDecrypt
        || key_length > 64 || nonce_length > 64 || aad_length > kMaxCryptoInputBytes
        || input_length > kMaxCryptoInputBytes) {
        RETURN_FALSE;
    }
    AttachedEnvironment attached(state->vm);
    JNIEnv* env = attached.get();
    if (env == nullptr || env->PushLocalFrame(8) != JNI_OK) {
        if (env != nullptr) {
            env->ExceptionClear();
        }
        RETURN_FALSE;
    }
    jbyteArray java_key = new_byte_array(env, key, key_length);
    jbyteArray java_nonce = new_byte_array(env, nonce, nonce_length);
    jbyteArray java_aad = new_byte_array(env, aad, aad_length);
    jbyteArray java_input = new_byte_array(env, input, input_length);
    jbyteArray output = nullptr;
    if (java_key != nullptr && java_nonce != nullptr && java_aad != nullptr && java_input != nullptr) {
        output = static_cast<jbyteArray>(env->CallObjectMethod(
            state->runtime,
            state->on_crypto,
            static_cast<jint>(operation),
            java_key,
            java_nonce,
            java_aad,
            java_input
        ));
    }
    if (env->ExceptionCheck()) {
        env->ExceptionDescribe();
        env->ExceptionClear();
        output = nullptr;
    }
    std::string result;
    const bool succeeded = output != nullptr;
    if (succeeded) {
        result.resize(static_cast<std::size_t>(env->GetArrayLength(output)));
        if (!result.empty()) {
            env->GetByteArrayRegion(output, 0, static_cast<jsize>(result.size()), reinterpret_cast<jbyte*>(result.data()));
        }
    }
    env->PopLocalFrame(nullptr);
    if (!succeeded) {
        RETURN_FALSE;
    }
    if (operation == kCryptoEd25519Verify) {
        RETURN_BOOL(result.size() == 1 && result[0] == 1);
    }
    RETVAL_STRINGL(result.data(), result.size());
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
    if (active_runtime != nullptr) {
        report_error(active_runtime, std::string(message, message_length));
    }
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_trace_begin, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, section, IS_STRING, 0)
ZEND_END_ARG_INFO()

// Opens a trace section on the PHP worker for the SDK's render phases
// (Runtime::render). False, and nothing opened, outside a trace capture;
// every true must be closed with pam_native_trace_end() on the same turn.
PHP_FUNCTION(pam_native_trace_begin) {
    zend_string* section = nullptr;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(section)
    ZEND_PARSE_PARAMETERS_END();
    if (!ATrace_isEnabled()) {
        RETURN_FALSE;
    }
    ATrace_beginSection(ZSTR_VAL(section));
    RETURN_TRUE;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_trace_end, 0, 0, IS_VOID, 0)
ZEND_END_ARG_INFO()

PHP_FUNCTION(pam_native_trace_end) {
    ZEND_PARSE_PARAMETERS_NONE();
    ATrace_endSection();
}

const zend_function_entry pam_native_functions[] = {
    PHP_FE(pam_native_commit, arginfo_pam_native_commit)
    PHP_FE(pam_native_call, arginfo_pam_native_call)
    PHP_FE(pam_native_call_typed, arginfo_pam_native_call_typed)
    PHP_FE(pam_native_error, arginfo_pam_native_error)
    PHP_FE(pam_native_crypto, arginfo_pam_native_crypto)
    PHP_FE(pam_native_trace_begin, arginfo_pam_native_trace_begin)
    PHP_FE(pam_native_trace_end, arginfo_pam_native_trace_end)
    PHP_FE_END
};

bool register_php_runtime_api(RuntimeState* state) {
    if (zend_register_functions(
            nullptr,
            pam_native_functions,
            nullptr,
            MODULE_TEMPORARY
        ) == FAILURE) {
        report_error(state, "Pam Native failed to register its PHP runtime API.");
        return false;
    }
    // The native tree encoder (same frames as Pam\\Native\\Internal\\TreeEncoder).
    if (zend_register_functions(
            nullptr,
            pam_tree_encoder_functions,
            nullptr,
            MODULE_TEMPORARY
        ) == FAILURE) {
        report_error(state, "Pam Native failed to register its native tree encoder.");
        return false;
    }
    return true;
}

// Perfetto counters of the PHP heap and the OPcache shared memory, for the
// idle-memory breakdown of benchmarks/mobile (board #732). They cost one
// ATrace_isEnabled() check per drain unless a trace records this app.
// ATrace_setCounter is API 29+ (minSdk is 26): resolved once at run time.
using TraceCounterFn = void (*)(const char*, std::int64_t);

TraceCounterFn trace_counter_function() {
    static const auto function = reinterpret_cast<TraceCounterFn>(
        dlsym(RTLD_DEFAULT, "ATrace_setCounter")
    );
    return function;
}

std::int64_t array_long(HashTable* table, const char* key) {
    if (table == nullptr) return -1;
    zval* value = zend_hash_str_find(table, key, std::strlen(key));
    if (value == nullptr) return -1;
    if (Z_TYPE_P(value) == IS_LONG) return Z_LVAL_P(value);
    if (Z_TYPE_P(value) == IS_DOUBLE) return static_cast<std::int64_t>(Z_DVAL_P(value));
    return -1;
}

HashTable* array_table(HashTable* table, const char* key) {
    if (table == nullptr) return nullptr;
    zval* value = zend_hash_str_find(table, key, std::strlen(key));
    return value != nullptr && Z_TYPE_P(value) == IS_ARRAY ? Z_ARRVAL_P(value) : nullptr;
}

void trace_opcache_memory(TraceCounterFn counter) {
    zval function;
    zval argument;
    zval result;
    ZVAL_STRING(&function, "opcache_get_status");
    ZVAL_FALSE(&argument);
    ZVAL_UNDEF(&result);
    if (zend_is_callable(&function, 0, nullptr)
        && call_user_function(EG(function_table), nullptr, &function, &result, 1, &argument) == SUCCESS
        && !EG(exception)
        && Z_TYPE(result) == IS_ARRAY) {
        HashTable* status = Z_ARRVAL(result);
        HashTable* memory = array_table(status, "memory_usage");
        HashTable* interned = array_table(status, "interned_strings_usage");
        HashTable* statistics = array_table(status, "opcache_statistics");
        const std::pair<const char*, std::int64_t> values[] = {
            {"PamNative.php.opcacheUsedBytes", array_long(memory, "used_memory")},
            {"PamNative.php.opcacheFreeBytes", array_long(memory, "free_memory")},
            {"PamNative.php.opcacheWastedBytes", array_long(memory, "wasted_memory")},
            {"PamNative.php.internedUsedBytes", array_long(interned, "used_memory")},
            {"PamNative.php.internedBufferBytes", array_long(interned, "buffer_size")},
            {"PamNative.php.opcacheScripts", array_long(statistics, "num_cached_scripts")},
        };
        for (const auto& [name, value] : values) {
            if (value >= 0) counter(name, value);
        }
    }
    zend_clear_exception();
    zval_ptr_dtor(&function);
    if (!Z_ISUNDEF(result)) zval_ptr_dtor(&result);
}

// Call only while ATrace_isEnabled(), inside run_guarded (it calls PHP).
void trace_php_memory(std::uint32_t& traced_included_files) {
    const TraceCounterFn counter = trace_counter_function();
    if (counter == nullptr) return;
    counter("PamNative.php.heapBytes", static_cast<std::int64_t>(zend_memory_usage(true)));
    counter("PamNative.php.heapUsedBytes", static_cast<std::int64_t>(zend_memory_usage(false)));
    counter("PamNative.php.heapPeakBytes", static_cast<std::int64_t>(zend_memory_peak_usage(true)));
    // OPcache memory only grows when PHP includes another file: query it
    // then, not on every drain of a state stream.
    const std::uint32_t included = zend_hash_num_elements(&EG(included_files));
    if (included != traced_included_files) {
        traced_included_files = included;
        trace_opcache_memory(counter);
    }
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
    int status = call_user_function(
        EG(function_table),
        nullptr,
        &callable,
        &result,
        argument_count,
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

void dispatch_event(RuntimeState* state, const Event& event) {
    if (event.type == EventType::Ui) {
        TraceSection section("PamNative.php.event");
        zval arguments[3];
        ZVAL_LONG(&arguments[0], event.first);
        ZVAL_LONG(&arguments[1], event.second);
        ZVAL_STRINGL(&arguments[2], event.payload.data(), event.payload.size());
        call_runtime("dispatchEvent", 3, arguments);
        zval_ptr_dtor(&arguments[2]);
    } else if (event.type == EventType::ModuleResult) {
        const auto pending = state->module_requests.find(event.first);
        if (pending == state->module_requests.end()) return;
        const auto request_id = pending->second;
        state->module_requests.erase(pending);
        TraceSection section("PamNative.php.result");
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
    // with free(); a request-allocator (emalloc) string here corrupted the
    // heap at shutdown (Scudo "corrupted chunk header" in zend_hash_destroy).
    zval entry;
    ZVAL_NEW_STR(&entry, zend_string_init(value.data(), value.size(), 1));
    zend_hash_str_update(configuration, name, std::strlen(name), &entry);
}

// Safety net only: the PHP heap of a long session must stay flat (leak
// validators gate that). Devices with more RAM get more headroom so a burst
// (a huge first frame, an image-heavy screen) does not kill the runtime;
// PAM_NATIVE_MEMORY_LIMIT overrides it.
std::string php_memory_limit() {
    if (const char* forced = std::getenv("PAM_NATIVE_MEMORY_LIMIT"); forced != nullptr && *forced != '\0') {
        return forced;
    }
    const long pages = sysconf(_SC_PHYS_PAGES);
    const long page_size = sysconf(_SC_PAGESIZE);
    const uint64_t ram_mb = pages > 0 && page_size > 0
        ? static_cast<uint64_t>(pages) * static_cast<uint64_t>(page_size) / (1024u * 1024u)
        : 0;
    if (ram_mb >= 6u * 1024u) return "256M";
    // "3 GB" phones report ~2.7-2.9 GB of usable RAM.
    if (ram_mb >= 2u * 1024u + 512u) return "192M";
    return "128M";
}

void apply_php_ini_defaults(HashTable* configuration) {
    set_ini(configuration, "memory_limit", php_memory_limit());
    // OPcache keeps compiled scripts in shared memory for the life of the
    // process and in a file cache under the app state directory, so a cold
    // start reuses the opcodes compiled by the previous launch instead of
    // recompiling the framework and app sources. JIT stays off (W^X).
    const bool has_state_dir = active_runtime != nullptr && !active_runtime->state_dir.empty();
    set_ini(configuration, "opcache.enable", has_state_dir ? "1" : "0");
    set_ini(configuration, "opcache.enable_cli", has_state_dir ? "1" : "0");
    set_ini(configuration, "opcache.jit", "disable");
    set_ini(configuration, "opcache.jit_buffer_size", "0");
    set_ini(configuration, "opcache.memory_consumption", "128");
    set_ini(configuration, "opcache.interned_strings_buffer", "16");
    set_ini(configuration, "opcache.max_accelerated_files", "16000");
    // Bundles are extracted to a staging directory and activated by rename,
    // so fresh mtimes never mean a half-written file: cache on first launch.
    set_ini(configuration, "opcache.file_update_protection", "0");
    // Release bundles are content-addressed (releases/<digest>,
    // ota-releases/<digest>): a path never changes contents, so the host
    // marks them immutable and no include stats its source. Debug builds hot
    // reload into the same paths and revalidate on every include instead of
    // serving stale code.
    const char* immutable_sources = std::getenv("PAM_NATIVE_IMMUTABLE_SOURCES");
    const bool revalidate = immutable_sources == nullptr || std::strcmp(immutable_sources, "1") != 0;
    set_ini(configuration, "opcache.validate_timestamps", revalidate ? "1" : "0");
    set_ini(configuration, "opcache.revalidate_freq", "0");
    set_ini(configuration, "opcache.enable_file_override", "1");
    if (has_state_dir) {
        set_ini(configuration, "opcache.lockfile_path", active_runtime->state_dir);
        set_ini(configuration, "opcache.file_cache", active_runtime->state_dir + "/opcache");
        set_ini(configuration, "opcache.file_cache_consistency_checks", "1");
    }
}

bool initialize_php(RuntimeState* state) {
    log_debug("Initializing embedded PHP.");
    setenv("PAM_NATIVE_STATE_DIR", state->state_dir.c_str(), 1);
    if (!state->state_dir.empty()) {
        const std::string cache = state->state_dir + "/opcache";
        mkdir(cache.c_str(), 0700);
    }
    setenv("PAM_SYSTEM_DARK", state->dark_appearance ? "1" : "0", 1);
    php_embed_module.ini_defaults = apply_php_ini_defaults;
    php_embed_module.log_message = pam_php_log_message;
    state->php_entry_argument = state->entry;
    state->php_arguments = {
        state->php_executable.data(),
        state->php_entry_argument.data(),
        nullptr,
    };

    if (php_embed_init(2, state->php_arguments.data()) == FAILURE) {
        report_error(state, "PHP Embed failed to initialize on Android.");
        return false;
    }
    if (!register_php_runtime_api(state)) {
        pam_tree_encoder_shutdown();
        php_embed_shutdown();
        return false;
    }
    zend_unset_timeout();
    log_debug("Embedded PHP initialized.");
    return true;
}

void apply_child_visibility(RuntimeState* state, const Event& event) {
    if (event.payload.size() != sizeof(jlong)) {
        return;
    }
    jlong child = 0;
    std::memcpy(&child, event.payload.data(), sizeof(jlong));
    PamNativeBuffer batch{nullptr, 0, 0};
    PamStatus status;
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        status = pam_native_engine_set_native_child_visibility(
            state->engine, static_cast<uint64_t>(event.first), static_cast<uint64_t>(child),
            event.second != 0 ? 1 : 0, &batch
        );
    }
    if (status == PAM_STATUS_SUCCESS) {
        publish_batch(state, batch);
    } else {
        pam_native_buffer_free(batch);
    }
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

// Older PHP SDKs render synchronously per event; newer ones coalesce
// rendering until the bridge flushes after draining its queue.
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

// --- PHP bailout guard ------------------------------------------------------
// A PHP fatal error (memory limit, uncaught exception reaching the worker,
// E_USER_ERROR, compile errors) and exit()/die() end the request with
// zend_bailout(). Outside php_execute_script() nothing installed a bailout
// address, so PHP called exit(-1): the whole app died with code 255 and the
// C++ static destructors ran on the PHP thread while the RenderThread still
// drew ("~EglManager() leaked an EGL context", then FORTIFY
// "pthread_mutex_lock called on a destroyed mutex"). Every PHP entry point of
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

// Probe (#702, not for main): what the first entry reads from storage.
struct EntryIo {
    std::int64_t rchar = 0;
    std::int64_t read_bytes = 0;
    std::int64_t major_faults = 0;
    std::int64_t minor_faults = 0;
};

EntryIo entry_io_now() {
    EntryIo io;
    if (FILE* file = std::fopen("/proc/thread-self/io", "r")) {
        char key[32];
        long long value = 0;
        while (std::fscanf(file, "%31[^:]: %lld\n", key, &value) == 2) {
            if (std::strcmp(key, "rchar") == 0) io.rchar = value;
            if (std::strcmp(key, "read_bytes") == 0) io.read_bytes = value;
        }
        std::fclose(file);
    }
    rusage usage{};
    if (getrusage(RUSAGE_THREAD, &usage) == 0) {
        io.major_faults = usage.ru_majflt;
        io.minor_faults = usage.ru_minflt;
    }
    return io;
}

std::int64_t opcache_bin_bytes = 0;
std::int64_t opcache_bin_files = 0;

int count_opcache_bin(const char* path, const struct stat* info, int type, FTW*) {
    const std::size_t length = std::strlen(path);
    if (type == FTW_F && length > 4 && std::strcmp(path + length - 4, ".bin") == 0) {
        opcache_bin_bytes += info->st_size;
        opcache_bin_files += 1;
    }
    return 0;
}

void trace_entry_io(RuntimeState* state, const EntryIo& before) {
    const EntryIo after = entry_io_now();
    trace_counter("PamNative.probe.entryRchar", after.rchar - before.rchar);
    trace_counter("PamNative.probe.entryReadBytes", after.read_bytes - before.read_bytes);
    trace_counter("PamNative.probe.entryMajorFaults", after.major_faults - before.major_faults);
    trace_counter("PamNative.probe.entryMinorFaults", after.minor_faults - before.minor_faults);
    opcache_bin_bytes = 0;
    opcache_bin_files = 0;
    if (!state->state_dir.empty()) {
        nftw((state->state_dir + "/opcache").c_str(), count_opcache_bin, 16, FTW_PHYS);
    }
    trace_counter("PamNative.probe.opcacheBinBytes", opcache_bin_bytes);
    trace_counter("PamNative.probe.opcacheBinFiles", opcache_bin_files);
    __android_log_print(ANDROID_LOG_INFO, "PamNativeProbe",
        "entry rchar=%lld read_bytes=%lld majflt=%lld minflt=%lld opcache_bin=%lld files=%lld",
        static_cast<long long>(after.rchar - before.rchar),
        static_cast<long long>(after.read_bytes - before.read_bytes),
        static_cast<long long>(after.major_faults - before.major_faults),
        static_cast<long long>(after.minor_faults - before.minor_faults),
        static_cast<long long>(opcache_bin_bytes), static_cast<long long>(opcache_bin_files));
}

// `first`: the request the runtime starts with (a cold start), not one a
// hot reload restarts; only that one is traced as a start stage.
RequestOutcome run_php_request(RuntimeState* state, bool first) {
    // Shutdown can still invoke native cleanup. Its queued or delayed results
    // belong to the old PHP request, even when the new SDK starts IDs at one.
    state->module_requests.clear();
    zend_file_handle file_handle;
    zend_stream_init_filename(&file_handle, state->entry.c_str());
    // php_execute_script() installs its own bailout address: a fatal error
    // or exit() in the entry returns here with the request already over.
    LastErrorMark entry_mark = mark_last_error();
    CG(unclean_shutdown) = 0;
    bool executed = false;
    {
        const EntryIo before = entry_io_now();
        {
            TraceSection trace(first ? "PamNative.start.entry" : nullptr);
            executed = php_execute_script(&file_handle);
        }
        if (first) {
            trace_entry_io(state, before);
        }
    }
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
    std::uint32_t traced_included_files = 0;
    auto drain_started = std::chrono::steady_clock::now();
    auto last_gc = drain_started;
    auto next_continuation = drain_started;
    // The first values after the bootstrap: an app may go idle without
    // another event.
    if (ATrace_isEnabled()
        && !run_guarded(state, "PHP memory counters", [&] {
            trace_php_memory(traced_included_files);
        })) {
        return RequestOutcome::Failed;
    }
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
                end_async_trace(queue_trace_name(event.type), event.trace_cookie);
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
            if (event.type == EventType::ChildVisibility) {
                apply_child_visibility(state, event);
            } else if (event.type == EventType::Remount) {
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
            && std::chrono::steady_clock::now() - drain_started < kFlushBudget) {
            continue;
        }
        if (deferred) {
            // Preserve queue order, but do not make the response to a
            // discrete input wait for the remaining progress/result traffic.
            if (!run_guarded(state, "Runtime::flush", [&] {
                    {
                        TraceSection section("PamNative.php.flush");
                        call_runtime("flush", 0, nullptr);
                    }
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
            && (events_since_gc >= kGcEventInterval || after - last_gc >= kGcIdleInterval)) {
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
            // chunks cached in the process (PSS that never came back): give
            // them back once more than 8 MB of the heap is unused. Only runs
            // between events, with the queue empty.
            const std::size_t heap = zend_memory_usage(true);
            const std::size_t used = zend_memory_usage(false);
            if (heap > used && heap - used > kIdleHeapSlackBytes) {
                zend_mm_gc(zend_mm_get_heap());
                __android_log_print(
                    ANDROID_LOG_INFO,
                    kLogTag,
                    "[PamNativePerf] idle PHP heap %zu KiB -> %zu KiB (used %zu KiB)",
                    heap / 1024,
                    zend_memory_usage(true) / 1024,
                    used / 1024
                );
            }
            events_since_gc = 0;
            last_gc = after;
        }
        if (ATrace_isEnabled()
            && !run_guarded(state, "PHP memory counters", [&] {
                trace_php_memory(traced_included_files);
            })) {
            return RequestOutcome::Failed;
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

// Embedded PHP (NTS) has process-wide state: only one PHP lifetime
// (php_embed_init .. php_embed_shutdown) may run at a time. close() stops a
// runtime on a background thread, so a runtime started right after it would
// initialize PHP while the previous one still shuts down (SIGSEGV). Each
// worker holds this lock for its whole PHP lifetime; the next one waits on
// its own worker thread, never on the UI thread.
std::mutex& php_lifetime_mutex() {
    static std::mutex mutex;
    return mutex;
}

void runtime_loop(RuntimeState* state) {
    std::unique_lock<std::mutex> php_lifetime(php_lifetime_mutex());
    active_runtime = state;
    // Attach the worker once so every batch/call/error callback reuses the
    // JNIEnv instead of attaching and detaching per call.
    JNIEnv* worker_env = nullptr;
    const bool worker_attached =
        state->vm->GetEnv(reinterpret_cast<void**>(&worker_env), JNI_VERSION_1_6) != JNI_OK
        && state->vm->AttachCurrentThread(&worker_env, nullptr) == JNI_OK;
    bool initialized = false;
    {
        // php_embed_init: SAPI and module startup (extensions, opcache) and
        // the first request startup.
        TraceSection trace("PamNative.start.php");
        initialized = initialize_php(state);
    }
    if (initialized) {
        RequestOutcome outcome = run_php_request(state, true);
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
            // Runtime::shutdown may autoload classes from the old bundle.
            // Only now may the reload client remove that request's files.
            if (worker_env != nullptr && state->on_request_released != nullptr) {
                jstring entry = worker_env->NewStringUTF(state->entry.c_str());
                if (entry != nullptr) {
                    worker_env->CallVoidMethod(state->runtime, state->on_request_released, entry);
                    worker_env->DeleteLocalRef(entry);
                }
                if (worker_env->ExceptionCheck()) worker_env->ExceptionClear();
            }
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
            outcome = run_php_request(state, false);
        }
        pam_tree_encoder_shutdown();
        php_embed_shutdown();
    }
    active_runtime = nullptr;
    php_lifetime.unlock();

    {
        AttachedEnvironment attached(state->vm);
        if (attached.get() != nullptr) {
            attached.get()->DeleteGlobalRef(state->runtime);
            state->runtime = nullptr;
        }
    }
    if (worker_attached) {
        state->vm->DetachCurrentThread();
    }
}

void enqueue(RuntimeState* state, Event event, bool coalesce) {
    const std::size_t limit = event.type == EventType::ModuleResult
        ? kMaxModuleResultBytes
        : kMaxEventBytes;
    if (event.payload.size() > limit || state->stopping.load(std::memory_order_acquire)) {
        return;
    }
    {
        std::lock_guard<std::mutex> lock(state->queue_mutex);
        if (coalesce) {
            for (auto iterator = state->events.rbegin(); iterator != state->events.rend(); ++iterator) {
                if (iterator->type == event.type
                    && iterator->first == event.first
                    && iterator->second == event.second) {
                    iterator->payload = std::move(event.payload);
                    state->queue_ready.notify_one();
                    return;
                }
            }
        }
        const int priority = event_priority(event);
        if (state->events.size() >= kMaxQueuedEvents) {
            // Module results complete PHP promises/callbacks exactly once and
            // reload controls the runtime lifecycle; never discard either.
            // Transient UI input is dropped, or evicts the oldest
            // non-interactive UI event when it is interactive itself.
            if (priority == 2) {
                return;
            }
            auto disposable = state->events.begin();
            while (
                disposable != state->events.end()
                && event_priority(*disposable) != 2
            ) {
                ++disposable;
            }
            if (disposable != state->events.end()) {
                end_async_trace(queue_trace_name(disposable->type), disposable->trace_cookie);
                state->events.erase(disposable);
            } else if (priority == 0) {
                return;
            }
        }
        // Priority lanes, FIFO within each lane: interactive input, then
        // module results/reload, then other UI traffic (scroll, progress...).
        auto insertion = state->events.begin();
        while (
            insertion != state->events.end()
            && event_priority(*insertion) <= priority
        ) {
            ++insertion;
        }
        event.trace_cookie = begin_async_trace(queue_trace_name(event.type));
        state->events.insert(insertion, std::move(event));
    }
    state->queue_ready.notify_one();
}

RuntimeState* from_handle(jlong handle) {
    return reinterpret_cast<RuntimeState*>(static_cast<std::uintptr_t>(handle));
}

}  // namespace

extern "C" JNIEXPORT jlong JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeStart(
    JNIEnv* env,
    jobject runtime,
    jstring entry,
    jstring state_dir,
    jfloat width,
    jfloat height,
    jfloat text_scale,
    jboolean dark_appearance,
    jfloat safe_left,
    jfloat safe_top,
    jfloat safe_right,
    jfloat safe_bottom,
    jint surface_policy
) {
    log_debug("Starting the Pam Native worker.");
    if (
        entry == nullptr
        || state_dir == nullptr
        || width <= 0
        || height <= 0
        || text_scale <= 0
    ) {
        return 0;
    }
    const char* entry_chars = env->GetStringUTFChars(entry, nullptr);
    if (entry_chars == nullptr) {
        return 0;
    }
    auto state = std::make_unique<RuntimeState>();
    env->GetJavaVM(&state->vm);
    state->runtime = env->NewGlobalRef(runtime);
    state->entry = entry_chars;
    env->ReleaseStringUTFChars(entry, entry_chars);
    const char* state_dir_chars = env->GetStringUTFChars(state_dir, nullptr);
    if (state_dir_chars == nullptr) {
        if (state->runtime != nullptr) {
            env->DeleteGlobalRef(state->runtime);
        }
        return 0;
    }
    state->state_dir = state_dir_chars;
    state->dark_appearance = dark_appearance == JNI_TRUE;
    env->ReleaseStringUTFChars(state_dir, state_dir_chars);
    jclass runtime_class = env->GetObjectClass(runtime);
    if (runtime_class != nullptr) {
        state->on_batch = env->GetMethodID(
            runtime_class,
            "onNativeBatch",
            "(Ljava/nio/ByteBuffer;J)Z"
        );
    }
    if (state->on_batch != nullptr && !env->ExceptionCheck()) {
        state->on_call = env->GetMethodID(
            runtime_class,
            "onNativeCall",
            "(JLjava/lang/String;Ljava/lang/String;[B)V"
        );
    }
    if (state->on_call != nullptr && !env->ExceptionCheck()) {
        state->on_typed_call = env->GetMethodID(
            runtime_class,
            "onNativeCallTyped",
            "(JI[B)V"
        );
    }
    if (state->on_typed_call != nullptr && !env->ExceptionCheck()) {
        state->on_error = env->GetMethodID(
            runtime_class,
            "onNativeError",
            "(Ljava/lang/String;)V"
        );
    }
    if (state->on_error != nullptr && !env->ExceptionCheck()) {
        state->on_request_released = env->GetMethodID(
            runtime_class,
            "onNativeRequestReleased",
            "(Ljava/lang/String;)V"
        );
        if (env->ExceptionCheck()) {
            env->ExceptionClear();
            state->on_request_released = nullptr;
        }
        state->on_measure_text = env->GetMethodID(
            runtime_class,
            "onMeasureText",
            "(J[B[BLjava/lang/String;Ljava/lang/String;FFFFFIZZIIII[F)Z"
        );
        if (env->ExceptionCheck()) {
            // Older hosts without a measurer keep the portable estimator.
            env->ExceptionClear();
            state->on_measure_text = nullptr;
        }
        state->on_remount = env->GetMethodID(
            runtime_class,
            "onNativeRemount",
            "(Ljava/nio/ByteBuffer;J)Z"
        );
        if (env->ExceptionCheck()) {
            env->ExceptionClear();
            state->on_remount = nullptr;
        }
        state->on_crypto = env->GetMethodID(
            runtime_class,
            "onNativeCrypto",
            "(I[B[B[B[B)[B"
        );
        if (env->ExceptionCheck()) {
            // Hosts without it: Pam\Native\Crypto raises CryptoUnavailableException.
            env->ExceptionClear();
            state->on_crypto = nullptr;
        }
    }
    if (runtime_class != nullptr) {
        env->DeleteLocalRef(runtime_class);
    }
    if (state->runtime == nullptr
        || state->on_batch == nullptr
        || state->on_call == nullptr
        || state->on_typed_call == nullptr
        || state->on_error == nullptr) {
        if (state->runtime != nullptr) {
            env->DeleteGlobalRef(state->runtime);
        }
        return 0;
    }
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
    if (state->engine == nullptr
        || asset_root_status != PAM_STATUS_SUCCESS
        || pam_native_engine_set_viewport(state->engine, width, height) != PAM_STATUS_SUCCESS
        || pam_native_engine_set_text_scale(state->engine, text_scale)
            != PAM_STATUS_SUCCESS) {
        if (state->engine != nullptr) {
            pam_native_engine_free(state->engine);
        }
        env->DeleteGlobalRef(state->runtime);
        return 0;
    }
    if (state->on_measure_text != nullptr) {
        pam_native_engine_set_text_measurer(state->engine, measure_text, state.get());
    }
    // The first PHP frame is laid out with the real window safe area, so
    // SafeAreaView never starts in a different inset mode than later frames.
    pam_native_engine_set_safe_area_insets(state->engine, safe_left, safe_top, safe_right, safe_bottom);
    // Every Modal/BottomSheet is its own Dialog window (fitted to the system
    // bars unless translucent, or edge-to-edge on Android 15+), so a
    // SafeAreaView inside it uses that window's insets, never the activity's.
    pam_native_engine_set_surface_policy(
        state->engine,
        static_cast<std::uint32_t>(surface_policy),
        nullptr
    );
    RuntimeState* handle = state.release();
    handle->worker = std::thread(runtime_loop, handle);
    return static_cast<jlong>(reinterpret_cast<std::uintptr_t>(handle));
}

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeRelayout(
    JNIEnv*,
    jobject,
    jlong handle,
    jfloat width,
    jfloat height,
    jfloat text_scale,
    jboolean dark_appearance
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || width <= 0 || height <= 0 || text_scale <= 0) {
        return;
    }
    state->dark_appearance = dark_appearance == JNI_TRUE;
    setenv("PAM_SYSTEM_DARK", state->dark_appearance ? "1" : "0", 1);
    PamNativeBuffer batch{nullptr, 0, 0};
    PamStatus status;
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        status = pam_native_engine_relayout_with_metrics(
            state->engine,
            width,
            height,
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

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeInvalidateTextMeasurements(JNIEnv*, jobject, jlong handle) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr) {
        return;
    }
    std::lock_guard<std::mutex> lock(state->engine_mutex);
    pam_native_engine_invalidate_text_measurements(state->engine);
}

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeSetKeyboardInset(
    JNIEnv*,
    jobject,
    jlong handle,
    jfloat bottom,
    jfloat width,
    jfloat height,
    jfloat text_scale
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || width <= 0 || height <= 0 || text_scale <= 0) {
        return;
    }
    PamNativeBuffer batch{nullptr, 0, 0};
    PamStatus status;
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        std::uint8_t changed = 0;
        status = pam_native_engine_set_keyboard_inset(state->engine, bottom, &changed);
        if (status != PAM_STATUS_SUCCESS || changed == 0) {
            return;
        }
        // The keyboard-avoiding layout must land in the same UI frame as the
        // IME insets, so relayout synchronously instead of waiting for PHP.
        status = pam_native_engine_relayout_with_metrics(
            state->engine,
            width,
            height,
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

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeSetSurfaceKeyboardInset(
    JNIEnv*,
    jobject,
    jlong handle,
    jlong surface,
    jfloat bottom,
    jfloat width,
    jfloat height,
    jfloat text_scale
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || surface <= 0 || width <= 0 || height <= 0 || text_scale <= 0) {
        return;
    }
    PamNativeBuffer batch{nullptr, 0, 0};
    PamStatus status;
    {
        std::lock_guard<std::mutex> lock(state->engine_mutex);
        std::uint8_t changed = 0;
        status = pam_native_engine_set_surface_keyboard_inset(
            state->engine,
            static_cast<std::uint64_t>(surface),
            bottom,
            &changed
        );
        if (status != PAM_STATUS_SUCCESS || changed == 0) {
            return;
        }
        // Each IME animation frame of a modal window lays its keyboard
        // avoiding content out again, in the same UI frame as the inset.
        status = pam_native_engine_relayout_with_metrics(
            state->engine,
            width,
            height,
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

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeSetChildVisibility(
    JNIEnv*, jobject, jlong handle, jlong owner, jlong child, jboolean visible
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || owner <= 0 || child <= 0) return;
    std::string payload(sizeof(jlong), '\0');
    std::memcpy(payload.data(), &child, sizeof(jlong));
    enqueue(
        state,
        Event{EventType::ChildVisibility, owner, visible == JNI_TRUE ? 1 : 0, std::move(payload)},
        false
    );
}

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeSetSafeAreaInsets(
    JNIEnv*,
    jobject,
    jlong handle,
    jfloat left,
    jfloat top,
    jfloat right,
    jfloat bottom
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr) {
        return;
    }
    std::lock_guard<std::mutex> lock(state->engine_mutex);
    pam_native_engine_set_safe_area_insets(state->engine, left, top, right, bottom);
}

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeSetRefreshRate(
    JNIEnv*,
    jobject,
    jlong handle,
    jdouble refresh_rate_hz
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || refresh_rate_hz <= 0) {
        return;
    }
    std::lock_guard<std::mutex> lock(state->engine_mutex);
    pam_native_engine_set_refresh_rate(state->engine, refresh_rate_hz);
}

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeDispatchEvent(
    JNIEnv* env,
    jobject,
    jlong handle,
    jlong node_id,
    jint event_kind,
    jbyteArray payload
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr) {
        return;
    }
    std::string bytes;
    if (payload != nullptr) {
        const jsize length = env->GetArrayLength(payload);
        if (length < 0 || static_cast<std::size_t>(length) > kMaxEventBytes) {
            return;
        }
        bytes.resize(static_cast<std::size_t>(length));
        if (length > 0) {
            env->GetByteArrayRegion(
                payload,
                0,
                length,
                reinterpret_cast<jbyte*>(bytes.data())
            );
        }
    }
    enqueue(
        state,
        Event{EventType::Ui, node_id, event_kind, std::move(bytes)},
        event_kind == 2
            || event_kind == 9
            || event_kind == 16
            || event_kind == 17
            || event_kind == 18
    );
}

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeDispatchModuleResult(
    JNIEnv* env,
    jobject,
    jlong handle,
    jlong request_id,
    jint status,
    jbyteArray payload
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || payload == nullptr) {
        return;
    }
    const jsize length = env->GetArrayLength(payload);
    if (length < 0) {
        return;
    }
    if (static_cast<std::size_t>(length) > kMaxModuleResultBytes) {
        enqueue(
            state,
            Event{
                EventType::ModuleResult,
                request_id,
                kModuleResultFailure,
                oversized_module_result_message(static_cast<std::size_t>(length)),
            },
            false
        );
        return;
    }
    std::string bytes(static_cast<std::size_t>(length), '\0');
    if (length > 0) {
        env->GetByteArrayRegion(
            payload,
            0,
            length,
            reinterpret_cast<jbyte*>(bytes.data())
        );
    }
    enqueue(
        state,
        Event{EventType::ModuleResult, request_id, status, std::move(bytes)},
        false
    );
}

// The app is hidden or short of memory: the native allocator hands the pages
// of freed blocks back to the system (scudo otherwise keeps them for reuse).
extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativePurgeAllocator(JNIEnv*, jclass) {
#ifdef M_PURGE
#if __ANDROID_API__ >= 26
    mallopt(M_PURGE, 0);
#else
    // mallopt() is API 26: Android 7.x builds look it up at run time.
    using Mallopt = int (*)(int, int);
    static const auto purge = reinterpret_cast<Mallopt>(dlsym(RTLD_DEFAULT, "mallopt"));
    if (purge != nullptr) {
        purge(M_PURGE, 0);
    }
#endif
#endif
}

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeRemount(JNIEnv*, jobject, jlong handle) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr) {
        return;
    }
    enqueue(state, Event{EventType::Remount, 0, 0, std::string()}, false);
}

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeReload(
    JNIEnv* env,
    jobject,
    jlong handle,
    jstring entry,
    jboolean fresh
) {
    RuntimeState* state = from_handle(handle);
    if (state == nullptr || entry == nullptr) {
        return;
    }
    const char* entry_chars = env->GetStringUTFChars(entry, nullptr);
    if (entry_chars != nullptr) {
        std::string next_entry(entry_chars);
        env->ReleaseStringUTFChars(entry, entry_chars);
        const std::int64_t mode = fresh == JNI_TRUE ? kReloadFresh : 0;
        enqueue(state, Event{EventType::Reload, mode, 0, std::move(next_entry)}, false);
    }
}

extern "C" JNIEXPORT jlongArray JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeStats(JNIEnv* env, jobject, jlong handle) {
    RuntimeState* state = from_handle(handle);
    jlong values[19] = {};
    if (state != nullptr) {
        PamNativeStats stats{};
        // Never block the UI thread behind a PHP commit: reuse the last
        // snapshot when the engine is busy.
        std::unique_lock<std::mutex> lock(state->engine_mutex, std::try_to_lock);
        if (!lock.owns_lock()) {
            std::lock_guard<std::mutex> cached(state->stats_mutex);
            std::copy(state->last_stats.begin(), state->last_stats.end(), values);
        } else if (pam_native_engine_stats(state->engine, &stats) == PAM_STATUS_SUCCESS) {
            values[0] = static_cast<jlong>(stats.commits);
            values[1] = static_cast<jlong>(stats.nodes);
            values[2] = static_cast<jlong>(stats.created);
            values[3] = static_cast<jlong>(stats.removed);
            values[4] = static_cast<jlong>(stats.updated);
            values[5] = static_cast<jlong>(stats.retained_bytes);
            values[6] = static_cast<jlong>(stats.full_commits);
            values[7] = static_cast<jlong>(stats.patch_commits);
            values[8] = static_cast<jlong>(stats.input_bytes);
            values[9] = static_cast<jlong>(stats.output_bytes);
            values[10] = static_cast<jlong>(stats.decode_p95_micros);
            values[11] = static_cast<jlong>(stats.reconcile_p95_micros);
            values[12] = static_cast<jlong>(stats.layout_p95_micros);
            values[13] = static_cast<jlong>(stats.encode_p95_micros);
            values[14] = static_cast<jlong>(stats.coalesced_commands);
            values[15] = static_cast<jlong>(stats.buffer_reuses);
            values[16] = static_cast<jlong>(stats.reused_buffer_bytes);
            values[17] = static_cast<jlong>(stats.measured_frames);
            values[18] = static_cast<jlong>(stats.deadline_misses);
            std::lock_guard<std::mutex> cached(state->stats_mutex);
            std::copy(values, values + 19, state->last_stats.begin());
        }
    }
    jlongArray result = env->NewLongArray(19);
    if (result != nullptr) {
        env->SetLongArrayRegion(result, 0, 19, values);
    }
    return result;
}

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeReleaseBatch(
    JNIEnv*,
    jobject,
    jlong batch_handle
) {
    std::unique_ptr<PublishedBatch> batch(
        reinterpret_cast<PublishedBatch*>(
            static_cast<std::uintptr_t>(batch_handle)
        )
    );
}

extern "C" JNIEXPORT void JNICALL
Java_dev_pam_nativeapp_PamRuntime_nativeStop(JNIEnv*, jobject, jlong handle) {
    std::unique_ptr<RuntimeState> state(from_handle(handle));
    if (state == nullptr) {
        return;
    }
    state->stopping.store(true, std::memory_order_release);
    state->queue_ready.notify_one();
    if (state->worker.joinable()) {
        state->worker.join();
    }
    pam_native_engine_free(state->engine);
}

#ifdef PAM_ENGINE_LAYOUT_PROBE
static jbyteArray probe_layout(
    JNIEnv* env,
    jbyteArray tree,
    jfloat width,
    jfloat height,
    jfloatArray insets,
    jint surface_policy,
    jlong surface,
    jfloat keyboard
);

// Debug builds only: lays out an encoded tree with the Android surface
// policy and returns the engine batch, so instrumented tests drive the real
// renderer and Dialog windows with real engine frames (no PHP involved).
extern "C" JNIEXPORT jbyteArray JNICALL
Java_dev_pam_nativeapp_render_PamEngineLayoutProbe_nativeLayout(
    JNIEnv* env,
    jclass,
    jbyteArray tree,
    jfloat width,
    jfloat height,
    jfloatArray insets,
    jint surface_policy
) {
    return probe_layout(env, tree, width, height, insets, surface_policy, 0, 0);
}

// Same, with the IME inset (dp from the window bottom) of one modal surface.
extern "C" JNIEXPORT jbyteArray JNICALL
Java_dev_pam_nativeapp_render_PamEngineLayoutProbe_nativeLayoutWithSurfaceKeyboard(
    JNIEnv* env,
    jclass,
    jbyteArray tree,
    jfloat width,
    jfloat height,
    jfloatArray insets,
    jint surface_policy,
    jlong surface,
    jfloat keyboard
) {
    return probe_layout(env, tree, width, height, insets, surface_policy, surface, keyboard);
}

static jbyteArray probe_layout(
    JNIEnv* env,
    jbyteArray tree,
    jfloat width,
    jfloat height,
    jfloatArray insets,
    jint surface_policy,
    jlong surface,
    jfloat keyboard
) {
    if (tree == nullptr || insets == nullptr || env->GetArrayLength(insets) != 4) {
        return nullptr;
    }
    std::array<jfloat, 4> safe{};
    env->GetFloatArrayRegion(insets, 0, 4, safe.data());
    const jsize length = env->GetArrayLength(tree);
    std::string frame(static_cast<std::size_t>(length), '\0');
    env->GetByteArrayRegion(tree, 0, length, reinterpret_cast<jbyte*>(frame.data()));
    PamNativeEngineHandle* engine = pam_native_engine_new();
    if (engine == nullptr) {
        return nullptr;
    }
    PamNativeBuffer batch{nullptr, 0, 0};
    const bool laid_out =
        pam_native_engine_set_viewport(engine, width, height) == PAM_STATUS_SUCCESS
        && pam_native_engine_set_safe_area_insets(engine, safe[0], safe[1], safe[2], safe[3])
            == PAM_STATUS_SUCCESS
        && pam_native_engine_set_surface_policy(
            engine,
            static_cast<std::uint32_t>(surface_policy),
            nullptr
        ) == PAM_STATUS_SUCCESS
        && (surface <= 0 || pam_native_engine_set_surface_keyboard_inset(
            engine,
            static_cast<std::uint64_t>(surface),
            keyboard,
            nullptr
        ) == PAM_STATUS_SUCCESS)
        && pam_native_engine_commit(
            engine,
            reinterpret_cast<const std::uint8_t*>(frame.data()),
            frame.size(),
            &batch
        ) == PAM_STATUS_SUCCESS;
    jbyteArray result = nullptr;
    if (laid_out && batch.data != nullptr) {
        result = env->NewByteArray(static_cast<jsize>(batch.length));
        if (result != nullptr) {
            env->SetByteArrayRegion(
                result,
                0,
                static_cast<jsize>(batch.length),
                reinterpret_cast<const jbyte*>(batch.data)
            );
        }
    }
    pam_native_buffer_free(batch);
    pam_native_engine_free(engine);
    return result;
}
#endif

JNIEXPORT jint JNI_OnLoad(JavaVM*, void*) {
    return JNI_VERSION_1_6;
}
