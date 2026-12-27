package dev.pam.nativeapp

import android.content.Context
import android.hardware.display.DisplayManager
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.os.Trace
import android.util.Log
import android.view.Choreographer
import dev.pam.nativeapp.modules.ModuleCompletion
import dev.pam.nativeapp.modules.NativeModuleRegistry
import dev.pam.nativeapp.protocol.BatchDecoder
import dev.pam.nativeapp.protocol.EventKind
import dev.pam.nativeapp.protocol.Mutation
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue
import dev.pam.nativeapp.render.PamRenderer
import java.io.File
import java.lang.ref.WeakReference
import java.nio.ByteBuffer
import java.util.ArrayDeque
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.atomic.AtomicBoolean

class PamRuntime(
    context: Context,
    renderer: PamRenderer,
    reportError: (String) -> Unit,
    onFrameCommitted: (RuntimeFrameMetrics) -> Unit = {},
    onDiagnostic: (RuntimeDiagnostic) -> Unit = {},
    installModules: Boolean = true,
) : AutoCloseable {
    // The PHP runtime is process scoped (embedded PHP cannot be restarted in
    // a live process), while the surface (Activity, renderer, modules bound
    // to that Activity) can be recreated. attach() rebinds every one of these.
    //
    // The runtime outlives its Activity (PamRuntimeHost keeps it for the
    // process), so it holds the process-wide application context strongly and
    // the current surface context only weakly: a destroyed Activity is never
    // retained through the runtime.
    private val applicationContext: Context = context.applicationContext ?: context
    private var surfaceContext = WeakReference(context)
    private val context: Context
        get() = surfaceContext.get() ?: applicationContext
    private var renderer: PamRenderer = renderer
    private var reportError: (String) -> Unit = reportError
    private var onFrameCommitted: (RuntimeFrameMetrics) -> Unit = onFrameCommitted
    private var onDiagnostic: (RuntimeDiagnostic) -> Unit = onDiagnostic
    private val main = Handler(Looper.getMainLooper())
    private val choreographer = Choreographer.getInstance()

    /** Every worker-to-UI delivery, in order (see [RuntimeDeliveries]). */
    private val deliveries = RuntimeDeliveries(main, choreographer).also {
        // A batch drained by the frame callback asked for the next frame
        // (scheduleFrame); this frame's callbacks were already taken, so it
        // commits here and the traversal of this frame draws it.
        it.onDrainedInFrame = { frameTimeNanos ->
            if (frameScheduled) {
                choreographer.removeFrameCallback(frameCallback)
                frameCallback.doFrame(frameTimeNanos)
            }
        }
    }
    @Volatile
    private var installedModules: NativeModuleRegistry? = null
    private val modulesInstalled = java.util.concurrent.CountDownLatch(1)

    /**
     * Native modules of the bound surface. A cold start boots PHP first and
     * builds them on the UI thread meanwhile ([installModules]); a module call
     * from the PHP thread that arrives earlier is queued (calls complete
     * asynchronously), so PHP keeps rendering instead of blocking on them.
     */
    private var modules: NativeModuleRegistry
        get() = installedModules ?: run {
            modulesInstalled.await()
            checkNotNull(installedModules)
        }
        set(value) {
            installedModules = value
        }

    /**
     * True between a surface change (detach/attach) and the arrival of the
     * engine's remount batch: every batch published before it describes the
     * previous surface and is dropped; the remount batch mounts the whole
     * retained tree on the new renderer.
     */
    private var awaitingRemount = false

    /** Written on the UI thread; the runtime worker only reads it as a hint. */
    @Volatile
    private var attachedSurface = true

    /**
     * Where the detached surface's ScrollViews and lists rested (by anchor
     * row), handed to the next [attach]'s renderer so a recreated Activity
     * opens at the reader's place. Main thread.
     */
    private var retainedViewState: dev.pam.nativeapp.render.PamRenderer.RemountViewState? = null

    /**
     * `App::reload()`: set until the old request is released (worker), then
     * [freshRequestStarted] until the new request's first batch, which is
     * replaced by a remount without view state (see [onNativeBatch]).
     */
    private val freshReloadPending = AtomicBoolean()
    private val freshRequestStarted = AtomicBoolean()

    /** The next remount batch mounts like a cold start: no scroll anchor or focus is carried. */
    private var freshRemountPending = false
    private val textTypefaces = dev.pam.nativeapp.render.NativeTypefaceLoader.shared(context)
    private val closed = AtomicBoolean()
    private val handleLock = Any()
    private val ownedBatchHandles = ConcurrentHashMap.newKeySet<Long>()
    private val pendingBatches = ArrayDeque<PendingBatch>()
    private val pendingImmediateEvents = ArrayDeque<PendingEvent>()
    private val pendingEvents = LinkedHashMap<EventIdentity, ByteArray>()
    private val hotReloadLatency = HotReloadLatency()
    private val reloadReleases = mutableMapOf<String, () -> Unit>()
    private val reloadPreparations = java.util.concurrent.ConcurrentHashMap<String, () -> Unit>()
    private var frameScheduled = false
    private var readyForEvents = false

    /**
     * Nothing is on screen for this surface yet (cold start or a re-attached
     * Activity): its first batch mounts as soon as it arrives instead of
     * waiting for the next vsync, so the window's next traversal draws it.
     */
    private var surfaceAwaitingFirstFrame = true

    /** Engine totals at the previous debug frame log (per-frame deltas). */
    private var lastLoggedStats: RuntimeStats? = null
    private val frameCallback = Choreographer.FrameCallback {
        // Already run inline in this frame (RuntimeDeliveries.onDrainedInFrame).
        if (!frameScheduled) return@FrameCallback
        frameScheduled = false
        flushEvents()
        if (deferCommitPastFrame()) return@FrameCallback
        flushBatches()
    }

    /**
     * A batch that builds something (a page of older rows, a reel's chrome:
     * tens of mutations, 5-15 ms), or any batch while a list scrolls, is
     * committed right after this frame instead of inside it. The frame keeps
     * only what was already running (the scroll, a playing video), the commit
     * runs in the idle time before the next vsync while the render thread
     * draws, and dirty lists bind their new rows there too; the next
     * traversal shows the result. Small batches (a keystroke echo, a
     * toggle) still land in the frame that asked for them, and so do the
     * small batches of a state stream that piled up during a long frame
     * ([isHeavyCommit] counts a repeated property once).
     */
    private var commitAfterFrameScheduled = false

    /**
     * Uptime of the last discrete user event (press, text change, submit…)
     * sent to PHP. Its answer is what the user is waiting for: it lands in
     * the first frame after it arrives even when it is heavy (a filter that
     * rebuilds a list), unless a list is scrolling. Deferring it past that
     * frame cost one full frame of touch/key-to-pixel latency.
     */
    @Volatile
    private var lastInteractionUptime = Long.MIN_VALUE / 2
    private val commitAfterFrame = Runnable {
        commitAfterFrameScheduled = false
        flushBatches()
        if (!closed.get()) renderer.layoutDirtyListsNow()
    }

    private fun deferCommitPastFrame(): Boolean {
        if (commitAfterFrameScheduled) return true
        if (pendingBatches.isEmpty() || surfaceAwaitingFirstFrame || closed.get()) return false
        if (pendingBatches.any(PendingBatch::remount)) return false
        val scrolling = renderer.isListScrolling()
        if (!scrolling && SystemClock.uptimeMillis() - lastInteractionUptime <= INTERACTION_COMMIT_WINDOW_MS) {
            return false
        }
        if (!scrolling && !isHeavyCommit(pendingBatches, HEAVY_COMMIT_MUTATIONS, PendingBatch::mutations)) {
            return false
        }
        commitAfterFrameScheduled = true
        val message = android.os.Message.obtain(main, commitAfterFrame)
        message.isAsynchronous = true
        main.sendMessageAtFrontOfQueue(message)
        return true
    }

    @Volatile
    private var handle = 0L

    /**
     * Module calls made before [installModules], replayed in order once it ran.
     * Declared before `init`: property initialisers run in declaration order,
     * and `init` may install the modules (which locks this list).
     */
    private val callsAwaitingModules = ArrayList<() -> Unit>()

    private val keyboardVisibility = KeyboardVisibility { visible, heightDp ->
        dispatchEvent(0, dev.pam.nativeapp.protocol.EventKind.KEYBOARD_VISIBILITY.value,
            KeyboardVisibility.payload(visible, heightDp))
    }

    init {
        bindRenderer(renderer)
        if (installModules) installModules()
    }

    private fun deferUntilModulesInstalled(call: () -> Unit): Boolean {
        if (installedModules != null) return false
        synchronized(callsAwaitingModules) {
            if (installedModules != null) return false
            callsAwaitingModules += call
        }
        return true
    }

    /** Builds the surface's native modules; idempotent, UI thread. */
    fun installModules() {
        if (installedModules != null) return
        val registry = NativeModuleRegistry(context)
        val waiting = synchronized(callsAwaitingModules) {
            installedModules = registry
            callsAwaitingModules.toList().also { callsAwaitingModules.clear() }
        }
        modulesInstalled.countDown()
        waiting.forEach { it() }
    }

    private fun bindRenderer(target: PamRenderer) {
        target.onNativeChildVisibility = { owner, child, visible ->
            synchronized(handleLock) {
                if (!closed.get() && handle != 0L) {
                    nativeSetChildVisibility(handle, owner, child, visible)
                }
            }
        }
        target.setKeyboardVisibilityActive(true)
        target.onSurfaceKeyboardInset = ::updateSurfaceKeyboardInset
        target.onKeyboardVisibility = { surface, visible ->
            keyboardVisibility.update(surface, if (visible) 1f else 0f)
        }
        target.onKeyboardHeight = { surface, heightDp ->
            keyboardVisibility.updateHeight(surface, heightDp)
        }
    }

    val isRunning: Boolean
        get() = !closed.get() && handle != 0L

    /**
     * Rebinds a live runtime to a new host surface (a recreated Activity) and
     * asks the engine to mount the retained tree on [renderer] from scratch.
     * PHP keeps its state; nothing is re-executed.
     */
    fun attach(
        context: Context,
        renderer: PamRenderer,
        reportError: (String) -> Unit,
        onFrameCommitted: (RuntimeFrameMetrics) -> Unit = {},
        onDiagnostic: (RuntimeDiagnostic) -> Unit = {},
    ) {
        check(Looper.myLooper() == Looper.getMainLooper())
        check(!closed.get()) { "Pam Runtime is closed" }
        keyboardVisibility.setActive(true)
        val previousRenderer = this.renderer
        val previousModules = installedModules
        surfaceContext = WeakReference(context)
        this.reportError = reportError
        this.onFrameCommitted = onFrameCommitted
        this.onDiagnostic = onDiagnostic
        if (previousRenderer !== renderer) {
            previousRenderer.onNativeChildVisibility = null
            previousRenderer.onSurfaceKeyboardInset = null
            previousRenderer.onKeyboardVisibility = null
            previousRenderer.onKeyboardHeight = null
            if (attachedSurface) {
                // Attached over a surface that never detached: its rows are still there.
                retainedViewState = runCatching { previousRenderer.captureRetainedViewState() }.getOrNull()
                runCatching { previousRenderer.close() }
            }
            renderer.engineManagedSafeArea = previousRenderer.engineManagedSafeArea
            this.renderer = renderer
            bindRenderer(renderer)
        }
        // The remount below puts the reader back on the rows the previous
        // surface showed (a fresh relaunch since then cleared them).
        renderer.adoptRetainedViewState(if (freshRemountPending) null else retainedViewState)
        retainedViewState = null
        if (previousModules == null) {
            installModules()
        } else if (previousModules.boundContext !== context) {
            modules = NativeModuleRegistry(context, previousModules)
            previousModules.retire()
        }
        attachedSurface = true
        surfaceAwaitingFirstFrame = true
        requestRemount()
        onDiagnostic(RuntimeDiagnostic(RuntimeDiagnosticKind.LIFECYCLE, "surface attached"))
    }

    /**
     * The host surface is going away while the process (and PHP) stays alive.
     * Views are released; PHP keeps running and its later frames are folded
     * into the remount performed by the next [attach]. With [keepViewState]
     * (the Activity is recreated, not finished) the next surface opens with
     * every ScrollView and list on the row the reader saw.
     */
    fun detach(context: Context, keepViewState: Boolean = false) {
        check(Looper.myLooper() == Looper.getMainLooper())
        if (surfaceContext.get() !== context || !attachedSurface) return
        retainedViewState = if (keepViewState && !freshRemountPending) {
            runCatching { renderer.captureRetainedViewState() }.getOrNull()
        } else {
            null
        }
        keyboardVisibility.setActive(false)
        renderer.setKeyboardVisibilityActive(false)
        attachedSurface = false
        surfaceContext.clear()
        awaitingRemount = true
        choreographer.removeFrameCallback(frameCallback)
        main.removeCallbacks(commitAfterFrame)
        commitAfterFrameScheduled = false
        frameScheduled = false
        dropPendingBatches()
        pendingEvents.clear()
        renderer.onNativeChildVisibility = null
        runCatching { renderer.close() }
        reportError = {}
        onFrameCommitted = {}
        onDiagnostic = {}
    }

    /**
     * The mounted tree diverged from the engine's retained tree (a batch was
     * rejected or only partly mounted). Drops queued patches and replays the
     * retained tree onto a cleared renderer. A pending remount already does
     * that; a detached surface remounts on its next [attach].
     */
    private fun resynchronize() {
        if (closed.get() || !attachedSurface || awaitingRemount) return
        requestRemount()
    }

    private fun requestRemount() {
        awaitingRemount = true
        dropPendingBatches()
        synchronized(handleLock) {
            val active = handle
            if (active != 0L) {
                nativeRemount(active)
            } else {
                awaitingRemount = false
            }
        }
    }

    fun start(
        entry: File,
        widthDp: Float,
        heightDp: Float,
        textScale: Float,
        darkAppearance: Boolean,
        safeArea: FloatArray = FloatArray(4),
    ) {
        synchronized(handleLock) {
            check(!closed.get()) { "Pam Runtime is closed" }
            layoutViewport = floatArrayOf(widthDp, heightDp, textScale)
            renderer.engineManagedSafeArea = true
            check(handle == 0L) { "Pam Runtime is already running" }
            PamStartup.loadNativeLibrary()
            // Release bundles live in content-addressed directories: opcache
            // never stats their includes (debug builds hot reload in place).
            runCatching {
                android.system.Os.setenv(
                    "PAM_NATIVE_IMMUTABLE_SOURCES",
                    if (BuildConfig.DEBUG) "0" else "1",
                    true,
                )
            }
            // BuildConfiguration::mode(): debug builds are development, release
            // builds production; without it a store build ran as development.
            runCatching {
                android.system.Os.setenv(
                    "PAM_NATIVE_MODE",
                    when {
                        BuildConfig.DEBUG -> "development"
                        BuildConfig.BUILD_TYPE == "benchmark" -> "benchmark"
                        else -> "production"
                    },
                    true,
                )
            }
            // A deep-linked cold start: PHP routes the launch URL before its
            // first frame (Linking::routeLaunchUrl()).
            runCatching {
                android.system.Os.setenv(
                    "PAM_NATIVE_LAUNCH_URL",
                    dev.pam.nativeapp.modules.PamDeepLinks.launchUrl().orEmpty(),
                    true,
                )
            }
            // Renderer contract handshake: PHP refuses an incompatible
            // renderer at boot and never sends extension IDs it lacks.
            runCatching {
                android.system.Os.setenv(
                    dev.pam.nativeapp.protocol.PAM_RENDERER_CONTRACT_ENV,
                    dev.pam.nativeapp.protocol.rendererContractJson(),
                    true,
                )
            }
            val stateDirectory = OpcacheStamp.stateDirectory(context.filesDir).apply {
                check(mkdirs() || isDirectory) { "Cannot create Pam Native state directory" }
            }
            runCatching { OpcacheStamp.prepare(stateDirectory, OpcacheStamp.stamp(entry)) }
            handle = nativeStart(
                entry.absolutePath,
                stateDirectory.absolutePath,
                widthDp,
                heightDp,
                textScale,
                darkAppearance,
                safeArea.getOrElse(0) { 0f },
                safeArea.getOrElse(1) { 0f },
                safeArea.getOrElse(2) { 0f },
                safeArea.getOrElse(3) { 0f },
                dev.pam.nativeapp.render.modalWindowSurfacePolicy(context),
            )
            check(handle != 0L) { "Pam Runtime failed to start" }
            val display = (context.getSystemService(Context.DISPLAY_SERVICE) as? DisplayManager)
                ?.getDisplay(android.view.Display.DEFAULT_DISPLAY)
            nativeSetRefreshRate(handle, display?.let(::peakRefreshRate)?.toDouble() ?: 60.0)
        }
    }

    /**
     * Window safe-area insets (dp). The engine then lays out every
     * SafeAreaView from the window edges its frame touches, at any nesting.
     */
    fun updateSafeArea(left: Float, top: Float, right: Float, bottom: Float) {
        synchronized(handleLock) {
            val active = handle
            if (active != 0L) {
                renderer.engineManagedSafeArea = true
                nativeSetSafeAreaInsets(active, left, top, right, bottom)
            }
        }
        renderer.onEngineSafeAreaChanged()
    }

    fun updateViewport(
        widthDp: Float,
        heightDp: Float,
        textScale: Float,
        darkAppearance: Boolean,
    ) {
        synchronized(handleLock) {
            layoutViewport = floatArrayOf(widthDp, heightDp, textScale)
            val active = handle
            if (active != 0L) {
                nativeRelayout(active, widthDp, heightDp, textScale, darkAppearance)
            }
        }
    }

    private var layoutViewport = floatArrayOf(0f, 0f, 1f)

    /**
     * The host's font scale, density, locale or layout direction changed
     * while its Activity stayed alive (they are declared in the manifest's
     * `configChanges`). Cached text measurements are dropped so the next
     * [updateViewport] measures every text box again; call it before that.
     */
    fun invalidateTextMeasurements() {
        synchronized(handleLock) {
            val active = handle
            if (active != 0L) nativeInvalidateTextMeasurements(active)
        }
    }

    /**
     * Rebuilds the mounted views from the retained tree on the same renderer:
     * every px value, text size, typeface and RTL-resolved gravity is applied
     * again for the new configuration. Modules and PHP state are untouched
     * (unlike an Activity recreation, nothing is retired).
     */
    /**
     * Called as soon as a configuration change that remounts arrives, before
     * the IME (restarted by the same change) can hide and blur the focused
     * input: its focus, selection and keyboard are captured then.
     */
    fun prepareSurfaceRemount() {
        check(Looper.myLooper() == Looper.getMainLooper())
        if (closed.get() || !attachedSurface) return
        renderer.prepareConfigurationRemount()
    }

    /**
     * Called as soon as a configuration change that keeps the views arrives
     * (rotation, window size): the focused input survives the IME hiding
     * while the window reconfigures (see PamRenderer.holdFocusAcrossConfigurationChange).
     */
    fun holdFocusAcrossConfigurationChange() {
        check(Looper.myLooper() == Looper.getMainLooper())
        if (closed.get() || !attachedSurface) return
        renderer.holdFocusAcrossConfigurationChange()
    }

    fun remountSurface() {
        check(Looper.myLooper() == Looper.getMainLooper())
        if (closed.get() || !attachedSurface) return
        onDiagnostic(RuntimeDiagnostic(RuntimeDiagnosticKind.LIFECYCLE, "surface remounted for configuration"))
        requestRemount()
    }

    /**
     * Visible IME height in dp (0 when hidden). The engine lays out a
     * trailing panning KeyboardAvoidingView directly above the keyboard and
     * shrinks its flexible siblings, then relayouts synchronously so native
     * views and engine frames move together.
     */
    /**
     * [bottomDp] lays the engine out (every IME animation frame);
     * [visibleDp] is the keyboard observers see (hidden from the first frame
     * of a closing keyboard, visible once an opening one is up).
     */
    fun updateKeyboardInset(bottomDp: Float, visibleDp: Float = bottomDp) {
        if (android.os.Build.VERSION.SDK_INT >= android.os.Build.VERSION_CODES.R) {
            keyboardVisibility.updateHeight(0, visibleDp)
            keyboardVisibility.update(0, visibleDp)
        }
        synchronized(handleLock) {
            val active = handle
            val (width, height, textScale) = layoutViewport.let { Triple(it[0], it[1], it[2]) }
            if (active != 0L && width > 0f && height > 0f) {
                nativeSetKeyboardInset(active, bottomDp.coerceAtLeast(0f), width, height, textScale)
            }
        }
    }

    /**
     * Visible IME height in dp over the Modal/BottomSheet window of node
     * [surface] (0 when hidden). The engine lays that modal's resize/padding
     * KeyboardAvoidingViews out above it and relayouts synchronously, so
     * every IME animation frame moves the content with the keyboard.
     */
    fun updateSurfaceKeyboardInset(surface: Long, bottomDp: Float) {
        synchronized(handleLock) {
            val active = handle
            val (width, height, textScale) = layoutViewport.let { Triple(it[0], it[1], it[2]) }
            if (active != 0L && surface > 0L && width > 0f && height > 0f) {
                nativeSetSurfaceKeyboardInset(
                    active,
                    surface,
                    bottomDp.coerceAtLeast(0f),
                    width,
                    height,
                    textScale,
                )
            }
        }
    }

    fun dispatchLifecycle(kind: Int, payload: ByteArray) {
        val appState = kind == dev.pam.nativeapp.protocol.EventKind.APP_STATE.value
        val active = payload.toString(Charsets.UTF_8) == "1"
        if (appState && !active) {
            keyboardVisibility.setActive(false)
            renderer.setKeyboardVisibilityActive(false)
        }
        onDiagnostic(RuntimeDiagnostic(RuntimeDiagnosticKind.LIFECYCLE, "event $kind"))
        dispatchEvent(0, kind, payload)
        if (appState && active) {
            // PHP must become active before accepting the resumed snapshot.
            keyboardVisibility.setActive(true)
            renderer.setKeyboardVisibilityActive(true)
        }
    }

    fun trimMemory(critical: Boolean, hidden: Boolean = false, cached: Boolean = false) {
        renderer.trimMemory(critical, hidden, cached)
        if (hidden || critical) purgeNativeAllocator()
    }

    fun invalidateSystemBars() {
        if (attachedSurface) renderer.invalidateSystemBars()
    }

    fun onHostPause() {
        installedModules?.setImagePrefetchActive(false)
        renderer.onHostPause()
    }

    fun onHostResume() {
        installedModules?.setImagePrefetchActive(true)
        renderer.onHostResume()
    }

    /** Activity stopped (app in background): media players release their decoders. */
    fun onHostBackground() {
        installedModules?.setImagePrefetchActive(false)
        renderer.onHostBackground()
    }

    fun dispatchEvent(nodeId: Long, kind: Int, payload: ByteArray = ByteArray(0)) {
        if (payload.size > MAX_PAYLOAD_BYTES) return
        if (kind >= 42) {
            onDiagnostic(RuntimeDiagnostic(RuntimeDiagnosticKind.EVENT, "node $nodeId · event $kind"))
        }
        if (kind in COALESCED_EVENTS) {
            val enqueue = {
                if (!closed.get()) {
                    pendingEvents[EventIdentity(nodeId, kind)] = payload.copyOf()
                    scheduleFrame()
                }
            }
            if (Looper.myLooper() == Looper.getMainLooper()) enqueue() else main.post(enqueue)
            return
        }
        dispatchEventImmediately(nodeId, kind, payload)
    }

    private fun dispatchEventImmediately(nodeId: Long, kind: Int, payload: ByteArray) {
        if (kind in INTERACTION_EVENTS) lastInteractionUptime = SystemClock.uptimeMillis()
        synchronized(handleLock) {
            val active = handle
            if (active != 0L && readyForEvents) {
                nativeDispatchEvent(active, nodeId, kind, payload)
            } else if (active != 0L) {
                if (pendingImmediateEvents.size >= MAX_PENDING_EVENTS) {
                    pendingImmediateEvents.removeFirst()
                }
                pendingImmediateEvents.addLast(PendingEvent(nodeId, kind, payload.copyOf()))
            }
        }
    }

    fun dispatchBack() {
        dispatchEvent(0, EVENT_BACK)
    }

    fun hasPresentedModal(): Boolean = renderer.hasPresentedModal()

    fun consumePresentedModalBack(): Boolean = renderer.consumePresentedModalBack()

    /**
     * Restarts PHP on [entryPath] in this runtime. By default the old request
     * records hot reload state first (`Runtime::checkpointHotReload`), so the
     * new request restores the `#[State]` of components at the same tree
     * position (development hot reload, the error overlay's Reload). [fresh]
     * (`App::reload()`) relaunches like a cold start: nothing is recorded or
     * restored.
     */
    fun reload(
        entryPath: String,
        confirmedAtNanos: Long? = null,
        transferredBytes: Long = 0,
        previousRequestReleased: (() -> Unit)? = null,
        beforeNextRequest: (() -> Unit)? = null,
        fresh: Boolean = false,
    ) {
        if (fresh) {
            // A cold start keeps nothing of the old surface: not even the
            // views whose node ids the new request happens to reuse.
            retainedViewState = null
            renderer.adoptRetainedViewState(null)
        }
        synchronized(handleLock) {
            val active = handle
            if (active != 0L) {
                freshReloadPending.set(fresh)
                if (confirmedAtNanos != null) {
                    hotReloadLatency.begin(confirmedAtNanos, transferredBytes)
                }
                if (previousRequestReleased != null) reloadReleases[entryPath] = previousRequestReleased
                if (beforeNextRequest != null) reloadPreparations[entryPath] = beforeNextRequest
                readyForEvents = false
                modules.prepareReload()
                nativeReload(active, entryPath, fresh)
            }
        }
    }

    /**
     * JNI, on the PHP worker: the previous request has shut down (including
     * lazy autoloads) and the next one has not started. Hot reload swaps the
     * edited files of the stable development tree here.
     */
    @Suppress("unused")
    private fun onNativeRequestReleased(entryPath: String) {
        // Batches after this point belong to the relaunched request.
        if (freshReloadPending.getAndSet(false)) freshRequestStarted.set(true)
        reloadPreparations.remove(entryPath)?.let { prepare ->
            runCatching(prepare).onFailure { error ->
                onNativeError("Hot reload could not apply the edited files: ${error.message}")
            }
        }
        deliveries.post { reloadReleases.remove(entryPath)?.invoke() }
    }

    fun stats(): RuntimeStats {
        val values = synchronized(handleLock) {
            val active = handle
            if (active == 0L) LongArray(19) else nativeStats(active)
        }
        return RuntimeStats(
            commits = values.getOrElse(0) { 0 },
            nodes = values.getOrElse(1) { 0 },
            created = values.getOrElse(2) { 0 },
            removed = values.getOrElse(3) { 0 },
            updated = values.getOrElse(4) { 0 },
            retainedBytes = values.getOrElse(5) { 0 },
            fullCommits = values.getOrElse(6) { 0 },
            patchCommits = values.getOrElse(7) { 0 },
            inputBytes = values.getOrElse(8) { 0 },
            outputBytes = values.getOrElse(9) { 0 },
            decodeP95Micros = values.getOrElse(10) { 0 },
            reconcileP95Micros = values.getOrElse(11) { 0 },
            layoutP95Micros = values.getOrElse(12) { 0 },
            encodeP95Micros = values.getOrElse(13) { 0 },
            coalescedCommands = values.getOrElse(14) { 0 },
            bufferReuses = values.getOrElse(15) { 0 },
            reusedBufferBytes = values.getOrElse(16) { 0 },
            measuredFrames = values.getOrElse(17) { 0 },
            deadlineMisses = values.getOrElse(18) { 0 },
        )
    }

    override fun close() {
        if (!closed.compareAndSet(false, true)) return
        renderer.onNativeChildVisibility = null
        val active = synchronized(handleLock) {
            handle.also { handle = 0L }
        }
        if (active != 0L) {
            // Stopping joins the PHP worker (and shuts PHP down). Never make
            // the UI thread wait for it: a slow or stuck teardown would keep
            // the next Activity on the splash window.
            Thread({ nativeStop(active) }, "pam-runtime-stop").start()
        }
        main.removeCallbacksAndMessages(null)
        deliveries.clear()
        reloadReleases.clear()
        reloadPreparations.clear()
        choreographer.removeFrameCallback(frameCallback)
        main.removeCallbacks(commitAfterFrame)
        commitAfterFrameScheduled = false
        frameScheduled = false
        dropPendingBatches()
        pendingEvents.clear()
        pendingImmediateEvents.clear()
        ownedBatchHandles.toList().forEach(::releaseBatch)
        installedModules?.close()
        renderer.close()
    }

    @Suppress("unused")
    private fun onNativeBatch(batch: ByteBuffer, batchHandle: Long): Boolean {
        if (batchHandle == 0L || closed.get() || !ownedBatchHandles.add(batchHandle)) return false
        val decodeStarted = System.nanoTime()
        Trace.beginSection("PamNative.decode")
        val mutations = try {
            runCatching {
                BatchDecoder.decode(batch.asReadOnlyBuffer())
            }.getOrElse { error ->
                ownedBatchHandles.remove(batchHandle)
                onNativeError(error.message ?: "Cannot decode native batch")
                // The engine already retained this batch: later patches would
                // target nodes this host never created ("Node N cannot
                // contain children"). Replay the retained tree instead.
                deliveries.post(delivery = ::resynchronize)
                return false
            }
        } finally {
            Trace.endSection()
        }
        val decodeNanos = System.nanoTime() - decodeStarted
        // From here to the commit that mounts it (frame wait included).
        val queueTrace = PamTrace.beginAsync(PamTrace.BATCH_QUEUE)
        // A press/keystroke flushes as soon as its FIFO delivery runs, so the
        // next traversal draws it without waiting for a frame callback.
        // Delivery itself must never overtake an earlier dependent batch.
        val interactive = SystemClock.uptimeMillis() - lastInteractionUptime <= INTERACTION_COMMIT_WINDOW_MS
        val freshMount = freshRequestStarted.getAndSet(false)
        val deliver = Runnable {
            if (freshMount) {
                // App::reload(): the new request's first frame is a diff
                // against the old tree, so views with the same node id (and
                // their scroll offsets) would survive. Mount the new tree from
                // scratch instead, like a cold start; the old screen stays up
                // until the remount replaces it. A detached surface remounts
                // on its next attach and keeps nothing either.
                PamTrace.endAsync(PamTrace.BATCH_QUEUE, queueTrace)
                releaseBatch(batchHandle)
                freshRemountPending = true
                retainedViewState = null
                if (!closed.get() && attachedSurface) requestRemount()
                return@Runnable
            }
            if (closed.get() || awaitingRemount || !attachedSurface) {
                PamTrace.endAsync(PamTrace.BATCH_QUEUE, queueTrace)
                releaseBatch(batchHandle)
                return@Runnable
            }
            pendingBatches.addLast(
                PendingBatch(
                    mutations = mutations,
                    handle = batchHandle,
                    decodeNanos = decodeNanos,
                    queueTrace = queueTrace,
                ),
            )
            markReadyForEvents()
            when {
                surfaceAwaitingFirstFrame -> flushFirstFrame()
                interactive && !commitAfterFrameScheduled && !renderer.isListScrolling() -> flushBatches()
                else -> scheduleFrame()
            }
        }
        // Without a surface, no frame draws it: its message is enough.
        deliveries.post(beforeNextFrame = attachedSurface && !closed.get(), delivery = deliver)
        return true
    }

    /**
     * JNI: the engine's full mount of the retained tree, published in order
     * with regular batches by the runtime worker. An empty buffer (no tree yet)
     * still ends the remount window.
     */
    @Suppress("unused")
    private fun onNativeRemount(batch: ByteBuffer?, batchHandle: Long): Boolean {
        if (closed.get()) return false
        val owned = batch != null && batchHandle != 0L && ownedBatchHandles.add(batchHandle)
        val decodeStarted = System.nanoTime()
        val mutations = if (owned) {
            runCatching { BatchDecoder.decode(batch!!.asReadOnlyBuffer()) }.getOrElse { error ->
                ownedBatchHandles.remove(batchHandle)
                onNativeError(error.message ?: "Cannot decode native remount batch")
                null
            }
        } else {
            null
        }
        val decodeNanos = System.nanoTime() - decodeStarted
        deliveries.post {
            if (closed.get() || !attachedSurface) {
                if (mutations != null) releaseBatch(batchHandle)
                return@post
            }
            awaitingRemount = false
            dropPendingBatches()
            val fresh = freshRemountPending
            freshRemountPending = false
            if (fresh) renderer.adoptRetainedViewState(null)
            if (mutations != null) {
                pendingBatches.addLast(
                    PendingBatch(mutations, batchHandle, decodeNanos, remount = true, keepViewState = !fresh),
                )
            }
            markReadyForEvents()
            if (surfaceAwaitingFirstFrame && mutations != null) flushFirstFrame() else scheduleFrame()
        }
        return mutations != null
    }

    @Suppress("unused")
    private fun onNativeCall(
        requestId: Long,
        module: String,
        method: String,
        payload: ByteArray,
    ) {
        if (deferUntilModulesInstalled { onNativeCall(requestId, module, method, payload) }) return
        val started = System.nanoTime()
        modules.invoke(
            module = module,
            method = method,
            payload = payload,
            completion = ModuleCompletion { status, result ->
                onDiagnostic(
                    moduleDiagnostic(
                        module,
                        method,
                        payload,
                        result,
                        status == dev.pam.nativeapp.modules.ModuleResultStatus.FAILURE,
                        System.nanoTime() - started,
                    ),
                )
                synchronized(handleLock) {
                    val active = handle
                    if (active != 0L) {
                        nativeDispatchModuleResult(active, requestId, status.value, result)
                    }
                }
            },
        )
    }

    private fun moduleDiagnostic(
        module: String,
        method: String,
        requestPayload: ByteArray,
        responsePayload: ByteArray,
        transportFailed: Boolean,
        durationNanos: Long,
    ): RuntimeDiagnostic {
        val fallback = RuntimeDiagnostic(
            RuntimeDiagnosticKind.MODULE_CALL,
            "$module.$method",
            durationNanos,
            transportFailed,
        )
        if (module != "http" || method != "request") return fallback

        return runCatching {
            val request = WireMap.decode(requestPayload)
            val methodName = (request["method"] as? WireValue.Text)?.value ?: return fallback
            val methodCode = RuntimeHttpMethod.valueOf(methodName).value
            val requestBytes = (request["body"] as? WireValue.Text)
                ?.value
                ?.toByteArray(Charsets.UTF_8)
                ?.size
                ?: 0
            val response = if (transportFailed) emptyMap() else WireMap.decode(responsePayload)
            val statusCode = (response["statusCode"] as? WireValue.Integer)?.value?.toInt()
            val responseBytes = (response["body"] as? WireValue.Text)
                ?.value
                ?.toByteArray(Charsets.UTF_8)
                ?.size
                ?: 0
            RuntimeDiagnostic(
                kind = RuntimeDiagnosticKind.NETWORK,
                label = "HTTP $methodName",
                durationNanos = durationNanos,
                failed = transportFailed || (statusCode != null && statusCode >= 400),
                methodCode = methodCode,
                statusCode = statusCode,
                requestBytes = requestBytes,
                responseBytes = responseBytes,
            )
        }.getOrElse { fallback }
    }

    @Suppress("unused")
    private fun onNativeCallTyped(
        requestId: Long,
        operation: Int,
        payload: ByteArray,
    ) {
        if (deferUntilModulesInstalled { onNativeCallTyped(requestId, operation, payload) }) return
        val started = System.nanoTime()
        modules.invoke(
            operationValue = operation,
            payload = payload,
            completion = ModuleCompletion { status, result ->
                onDiagnostic(
                    RuntimeDiagnostic(
                        RuntimeDiagnosticKind.MODULE_CALL,
                        "system.operation.$operation",
                        System.nanoTime() - started,
                        status == dev.pam.nativeapp.modules.ModuleResultStatus.FAILURE,
                    ),
                )
                synchronized(handleLock) {
                    val active = handle
                    if (active != 0L) {
                        nativeDispatchModuleResult(active, requestId, status.value, result)
                    }
                }
            },
        )
    }

    /** JNI: engine text measurement, see text_measure.rs and PamTextLayout. */
    @Suppress("unused", "LongParameterList")
    private fun onMeasureText(
        nodeId: Long,
        text: ByteArray,
        spans: ByteArray,
        family: String,
        features: String,
        fontSize: Float,
        fontScale: Float,
        letterSpacing: Float,
        lineHeight: Float,
        availableWidth: Float,
        fontWeight: Int,
        italic: Boolean,
        includeFontPadding: Boolean,
        textTransform: Int,
        breakStrategy: Int,
        hyphenation: Int,
        maxLines: Int,
        output: FloatArray,
    ): Boolean = try {
        dev.pam.nativeapp.render.PamTextLayout.measure(
            raw = String(text, Charsets.UTF_8),
            spansWire = String(spans, Charsets.UTF_8),
            style = dev.pam.nativeapp.render.PamTextStyle(
                fontFamily = family.ifEmpty { null },
                fontSize = fontSize,
                fontScale = fontScale,
                fontWeight = fontWeight,
                italic = italic,
                letterSpacing = letterSpacing,
                lineHeight = lineHeight,
                includeFontPadding = includeFontPadding,
                textTransform = textTransform,
                breakStrategy = breakStrategy,
                hyphenation = hyphenation,
                maxLines = maxLines,
                fontFeatures = features.ifEmpty { null },
            ),
            availableWidth = availableWidth,
            density = context.resources.displayMetrics.density,
            typefaces = textTypefaces,
            output = output,
        )
        true
    } catch (error: RuntimeException) {
        Log.w("PamNativeText", "Text measurement failed for node $nodeId", error)
        false
    }

    /**
     * JNI: PHP's synchronous `pam_native_crypto()` (Pam\Native\Crypto), on the
     * PHP worker thread. Null rejects (invalid signature, failed
     * authentication, malformed input).
     */
    @Suppress("unused")
    private fun onNativeCrypto(
        operation: Int,
        key: ByteArray,
        nonce: ByteArray,
        aad: ByteArray,
        input: ByteArray,
    ): ByteArray? = try {
        PamCrypto.perform(operation, key, nonce, aad, input)
    } catch (error: RuntimeException) {
        Log.w("PamNativeCrypto", "Crypto operation $operation failed", error)
        null
    }

    @Suppress("unused")
    private fun onNativeError(message: String) {
        completeHotReload(failed = true)
        onDiagnostic(RuntimeDiagnostic(RuntimeDiagnosticKind.ERROR, message.take(120), failed = true))
        deliveries.post {
            if (!closed.get()) {
                reportError(message)
            }
        }
    }

    private external fun nativeStart(
        entry: String,
        stateDirectory: String,
        widthDp: Float,
        heightDp: Float,
        textScale: Float,
        darkAppearance: Boolean,
        safeLeft: Float,
        safeTop: Float,
        safeRight: Float,
        safeBottom: Float,
        surfacePolicy: Int,
    ): Long
    private external fun nativeSetKeyboardInset(
        handle: Long,
        bottom: Float,
        width: Float,
        height: Float,
        textScale: Float,
    )

    private external fun nativeSetSurfaceKeyboardInset(
        handle: Long,
        surface: Long,
        bottom: Float,
        width: Float,
        height: Float,
        textScale: Float,
    )

    private external fun nativeRelayout(
        handle: Long,
        widthDp: Float,
        heightDp: Float,
        textScale: Float,
        darkAppearance: Boolean,
    )
    private external fun nativeSetChildVisibility(handle: Long, owner: Long, child: Long, visible: Boolean)

    private external fun nativeSetRefreshRate(handle: Long, refreshRateHz: Double)

    private external fun nativeSetSafeAreaInsets(handle: Long, left: Float, top: Float, right: Float, bottom: Float)

    private external fun nativeDispatchEvent(
        handle: Long,
        nodeId: Long,
        eventKind: Int,
        payload: ByteArray,
    )

    private external fun nativeDispatchModuleResult(
        handle: Long,
        requestId: Long,
        status: Int,
        payload: ByteArray,
    )

    private external fun nativeReload(handle: Long, entry: String, fresh: Boolean)
    private external fun nativeRemount(handle: Long)
    private external fun nativeInvalidateTextMeasurements(handle: Long)
    private external fun nativeStats(handle: Long): LongArray
    private external fun nativeReleaseBatch(batchHandle: Long)
    private external fun nativeStop(handle: Long)

    private fun scheduleFrame() {
        if (
            frameScheduled ||
            pendingBatches.isEmpty() && (pendingEvents.isEmpty() || !readyForEvents)
        ) return
        frameScheduled = true
        choreographer.postFrameCallback(frameCallback)
    }

    private fun flushFirstFrame() {
        if (frameScheduled) {
            choreographer.removeFrameCallback(frameCallback)
            main.removeCallbacks(commitAfterFrame)
            commitAfterFrameScheduled = false
            frameScheduled = false
        }
        flushEvents()
        flushBatches()
    }

    private fun flushEvents() {
        if (pendingEvents.isEmpty()) return
        if (closed.get()) {
            pendingEvents.clear()
            return
        }
        if (!readyForEvents) return
        val current = pendingEvents.toMap()
        pendingEvents.clear()
        synchronized(handleLock) {
            val active = handle
            if (active == 0L) return
            current.forEach { (identity, payload) ->
                // Coalesced events wait for the next frame; drop those whose
                // node was removed meanwhile instead of waking PHP for them.
                if (identity.nodeId == 0L || renderer.hasNode(identity.nodeId)) {
                    nativeDispatchEvent(active, identity.nodeId, identity.kind, payload)
                }
            }
        }
    }

    private fun markReadyForEvents() {
        synchronized(handleLock) {
            if (readyForEvents) return
            readyForEvents = true
            val active = handle
            if (active == 0L) return
            while (pendingImmediateEvents.isNotEmpty()) {
                val event = pendingImmediateEvents.removeFirst()
                nativeDispatchEvent(active, event.nodeId, event.kind, event.payload)
            }
            keyboardVisibility.publishCurrent()
        }
    }

    /**
     * Debug builds log every commit (`PamNativePerf`: sizes, node counts,
     * engine totals) only with `setprop log.tag.PamNativePerf DEBUG` set
     * before the app starts: the line and the engine statistics behind it
     * ran on the UI thread for each commit and skewed debug frame timings.
     * Benchmark builds log nothing per commit: at 120 commits a second the
     * line woke logd and the logcat reader, which preempted the UI thread
     * inside the frame the macrobenchmark compares with the platform app
     * (the `PamNative.mount` trace section measures the commit instead).
     */
    private val commitLogEnabled =
        BuildConfig.DEBUG && Log.isLoggable(PERFORMANCE_LOG_TAG, Log.DEBUG)

    private fun flushBatches() {
        if (closed.get()) {
            dropPendingBatches()
            return
        }

        if (pendingBatches.isEmpty()) {
            scheduleFrame()
            return
        }
        val current = ArrayList<PendingBatch>(pendingBatches.size)
        while (pendingBatches.isNotEmpty()) {
            current += pendingBatches.removeFirst()
        }
        if (renderer.isLayoutInProgress()) {
            current.asReversed().forEach(pendingBatches::addFirst)
            scheduleFrame()
            return
        }
        val started = System.nanoTime()
        var committed = false
        // A remount replays the whole retained tree: whatever is mounted
        // (nothing on a fresh surface, a diverged tree after a failure) goes.
        val remount = current.any(PendingBatch::remount)
        // Trace.isEnabled() is API 29; on API 26-28 it threw NoSuchMethodError.
        val mutationsLabel = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q && Trace.isEnabled()) {
            "mutations=" + current.sumOf { it.mutations.size }
        } else {
            null
        }
        current.forEach { batch -> PamTrace.endAsync(PamTrace.BATCH_QUEUE, batch.queueTrace) }
        Trace.beginSection("PamNative.mount")
        try {
            if (mutationsLabel != null) {
                Trace.beginSection(mutationsLabel)
                Trace.endSection()
            }
            runCatching {
                // Scroll positions, focus and the keyboard survive the replay
                // (not the one after App::reload(): that is a cold start).
                if (remount) renderer.resetTree(preserveViewState = current.none { it.remount && !it.keepViewState })
                try {
                    renderer.commit(current.map(PendingBatch::mutations))
                } finally {
                    if (remount) renderer.finishRemount()
                }
            }.onSuccess {
                committed = true
            }.onFailure {
                reportError(it.message ?: "Cannot render native batch")
            }
        } finally {
            Trace.endSection()
        }
        current.forEach { batch -> releaseBatch(batch.handle) }
        // A commit that threw part-way left a half-applied tree. Resynchronize
        // once from the retained tree; a failing remount is not retried.
        if (!committed && !remount) resynchronize()
        // Engine statistics cross JNI under the handle lock (milliseconds
        // while PHP renders): read only when the dev tools or the per-commit
        // debug log (`setprop log.tag.PamNativePerf DEBUG`) ask.
        val metrics = RuntimeFrameMetrics(
            batches = current.size,
            decodeNanos = current.sumOf(PendingBatch::decodeNanos),
            mountNanos = System.nanoTime() - started,
            statsProvider = ::stats,
        )
        if (commitLogEnabled) {
            val runtimeStats = metrics.stats
            // full/patch/inBytes/outBytes are totals since the engine started;
            // frame/frameIn/frameOut are this commit's own kind and sizes.
            // A restarted engine resets its totals.
            val previous = lastLoggedStats?.takeIf { it.inputBytes <= runtimeStats.inputBytes }
            lastLoggedStats = runtimeStats
            val frameKind = when {
                previous == null -> "first"
                runtimeStats.fullCommits > previous.fullCommits -> "full"
                else -> "patch"
            }
            Log.d(
                PERFORMANCE_LOG_TAG,
                "batches=${metrics.batches} decodeNs=${metrics.decodeNanos} " +
                    "mountNs=${metrics.mountNanos} frame=$frameKind " +
                    "frameIn=${runtimeStats.inputBytes - (previous?.inputBytes ?: 0)} " +
                    "frameOut=${runtimeStats.outputBytes - (previous?.outputBytes ?: 0)} " +
                    "frameNodes=+${runtimeStats.created - (previous?.created ?: 0)}" +
                    "/-${runtimeStats.removed - (previous?.removed ?: 0)}" +
                    "/~${runtimeStats.updated - (previous?.updated ?: 0)} " +
                    "totalFull=${runtimeStats.fullCommits} totalPatch=${runtimeStats.patchCommits} " +
                    "totalInBytes=${runtimeStats.inputBytes} totalOutBytes=${runtimeStats.outputBytes} " +
                    "buffers=${ownedBatchHandles.size}",
            )
        }
        if (committed) {
            surfaceAwaitingFirstFrame = false
            completeHotReload(failed = false)
            onFrameCommitted(metrics)
        }
        scheduleFrame()
    }

    /** Releases the batches waiting for a frame without mounting them. */
    private fun dropPendingBatches() {
        while (pendingBatches.isNotEmpty()) {
            val batch = pendingBatches.removeFirst()
            PamTrace.endAsync(PamTrace.BATCH_QUEUE, batch.queueTrace)
            releaseBatch(batch.handle)
        }
    }

    private fun releaseBatch(batchHandle: Long) {
        if (ownedBatchHandles.remove(batchHandle)) {
            nativeReleaseBatch(batchHandle)
        }
    }

    private fun completeHotReload(failed: Boolean) {
        val timing = hotReloadLatency.complete(System.nanoTime(), failed) ?: return
        onDiagnostic(
            RuntimeDiagnostic(
                kind = RuntimeDiagnosticKind.HOT_RELOAD,
                label = if (failed) "confirmed version to failure" else "confirmed version to first frame",
                durationNanos = timing.durationNanos,
                failed = timing.failed,
                requestBytes = timing.bundleBytes.coerceAtMost(Int.MAX_VALUE.toLong()).toInt(),
            )
        )
    }

    companion object {
        private const val EVENT_BACK = 3
        private const val MAX_PAYLOAD_BYTES = 1024 * 1024
        private const val MAX_PENDING_EVENTS = 256
        private const val PERFORMANCE_LOG_TAG = "PamNativePerf"
        private const val HEAVY_COMMIT_MUTATIONS = 32
        private const val NATIVE_PURGE_DELAY_MS = 1_500L
        /** A batch answering a user event within this window commits in-frame. */
        private const val INTERACTION_COMMIT_WINDOW_MS = 250L
        private val INTERACTION_EVENTS = setOf(
            EventKind.PRESS.value,
            EventKind.CHANGE.value,
            EventKind.BACK.value,
            EventKind.LONG_PRESS.value,
            EventKind.SUBMIT.value,
            EventKind.REFRESH.value,
            EventKind.TOGGLE.value,
            EventKind.INPUT_KEY_PRESS.value,
            EventKind.MODAL_REQUEST_CLOSE.value,
            EventKind.DROP.value,
            EventKind.MENU_ACTION.value,
            EventKind.NAVIGATION_GESTURE_POP.value,
            EventKind.ACCESSIBILITY_ACTION.value,
            EventKind.SPAN_PRESS.value,
            EventKind.DOUBLE_TAP.value,
            EventKind.GESTURE_SETTLE.value,
        )
        private val COALESCED_EVENTS = setOf(
            9, // scroll
            17, // dimensions
            20, // image progress
            25, // input selection
            26, // input content size
            30, // pointer move
        )

        // The engine library is loaded off the UI thread by PamStartup
        // (start() waits for it); every JNI call below needs a live handle.

        @JvmStatic
        private external fun nativePurgeAllocator()
    }

    private val purgeAllocator = Runnable {
        if (closed.get()) return@Runnable
        // Off the UI thread: walking the allocator's regions takes a few ms.
        Thread({ runCatching { nativePurgeAllocator() } }, "pam-trim").start()
    }

    /** After the trim's own releases (and the PHP collection it triggers) land. */
    private fun purgeNativeAllocator() {
        main.removeCallbacks(purgeAllocator)
        main.postDelayed(purgeAllocator, NATIVE_PURGE_DELAY_MS)
    }
}

private data class EventIdentity(
    val nodeId: Long,
    val kind: Int,
)

private data class PendingEvent(
    val nodeId: Long,
    val kind: Int,
    val payload: ByteArray,
)

data class RuntimeStats(
    val commits: Long,
    val nodes: Long,
    val created: Long,
    val removed: Long,
    val updated: Long,
    val retainedBytes: Long,
    val fullCommits: Long,
    val patchCommits: Long,
    val inputBytes: Long,
    val outputBytes: Long,
    val decodeP95Micros: Long = 0,
    val reconcileP95Micros: Long = 0,
    val layoutP95Micros: Long = 0,
    val encodeP95Micros: Long = 0,
    val coalescedCommands: Long = 0,
    val bufferReuses: Long = 0,
    val reusedBufferBytes: Long = 0,
    val measuredFrames: Long = 0,
    val deadlineMisses: Long = 0,
)

class RuntimeFrameMetrics(
    val batches: Int,
    val decodeNanos: Long,
    val mountNanos: Long,
    statsProvider: () -> RuntimeStats,
) {
    constructor(batches: Int, decodeNanos: Long, mountNanos: Long, stats: RuntimeStats) :
        this(batches, decodeNanos, mountNanos, { stats })

    /** Read from the engine on first access (the commit's frame stays free of it). */
    val stats: RuntimeStats by lazy(LazyThreadSafetyMode.NONE, statsProvider)
}

private data class PendingBatch(
    val mutations: List<Mutation>,
    val handle: Long,
    val decodeNanos: Long,
    /** The engine's full mount of its retained tree (see [PamRuntime.onNativeRemount]). */
    val remount: Boolean = false,
    /** A remount that carries scroll anchors and focus (all but the one after `App::reload()`). */
    val keepViewState: Boolean = true,
    /** [PamTrace.BATCH_QUEUE] slice of this batch (0: none). */
    val queueTrace: Int = 0,
)

/** Process-wide owner of the embedded PHP runtime (see [PamRuntime.attach]). */
internal object PamRuntimeHost {
    @Volatile
    var runtime: PamRuntime? = null

    @Volatile
    var entryPath: String? = null
}
