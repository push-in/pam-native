package dev.pam.nativeapp

import android.app.Activity
import android.app.ActivityManager
import android.annotation.SuppressLint
import android.content.pm.ActivityInfo
import android.content.pm.PackageManager
import android.content.BroadcastReceiver
import android.content.ComponentCallbacks2
import android.content.Context
import android.content.Intent
import android.content.IntentSender
import android.content.IntentFilter
import android.content.res.Configuration
import android.graphics.drawable.ColorDrawable
import android.util.DisplayMetrics
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.Process
import android.os.SystemClock
import android.os.Trace
import android.provider.Settings
import android.util.Log
import android.view.KeyEvent
import android.view.View
import android.view.ViewTreeObserver
import android.view.WindowInsetsController
import android.view.WindowManager
import android.window.OnBackInvokedCallback
import android.window.OnBackInvokedDispatcher
import android.window.BackEvent
import android.window.OnBackAnimationCallback
import android.widget.FrameLayout
import java.io.File
import java.util.concurrent.ExecutorService
import java.util.concurrent.Executors
import androidx.core.view.WindowCompat
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.fragment.app.FragmentActivity
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue
import dev.pam.nativeapp.render.PamRenderer
import dev.pam.nativeapp.render.PamRootHost
import dev.pam.nativeapp.render.cutoutMetrics
import dev.pam.nativeapp.render.displayCutoutInsets
import dev.pam.nativeapp.modules.PamDeepLinks

class PamActivity : FragmentActivity(), ActivityResultHost, PermissionHost, NativeRefHost {
    internal lateinit var rootHost: PamRootHost
    /** The renderer of this surface: ViewCapture finds `nativeRef` views through it. */
    private var activeRenderer: PamRenderer? = null
        private set
    private lateinit var runtime: PamRuntime
    private var hotReload: HotReloadClient? = null
    private var backCallback: OnBackInvokedCallback? = null
    private val backDispatchGuard = PamBackDispatchGuard()
    private var dispatchingBackKey: PamBackKey? = null
    private val backDispatchHandler = Handler(Looper.getMainLooper())
    private val releaseBackDispatch = Runnable { backDispatchGuard.endDispatchTurn() }
    /** 32-bit device: this activity only handed off to [PamWebActivity]. */
    private var webFallback = false
    private var errorOverlay: ErrorOverlay? = null
    private var errorOverlayParent: FrameLayout? = null

    /**
     * The LogBox-style overlay (~30 views, ~7 ms of UI-thread work on a
     * Galaxy S10) is built the first time an error needs it; launches that
     * never fail no longer pay for it before their first frame.
     */
    internal val errors: ErrorOverlay
        get() = errorOverlay ?: ErrorOverlay(
            context = this,
            developerMode = ErrorOverlay.developerMode(this, BuildConfig.DEBUG),
            safeArea = ::currentSafeAreaInsets,
            dark = ::isDarkAppearance,
            onReload = ::reloadAfterError,
            onExit = ::finish,
        ).also { overlay ->
            errorOverlay = overlay
            errorOverlayParent?.addView(overlay)
        }
    private val permissionCallbacks = HashMap<Int, (Boolean) -> Unit>()
    private val activityResultCallbacks = HashMap<Int, (Int, Intent?) -> Unit>()
    private var nextPermissionRequest = 40_000
    private var nextActivityRequest = 50_000
    private var runtimeStarted = false
    private var fullyDrawnReported = false

    /** ViewCapture: the mounted view tagged with `nativeRef` [ref], if any. */
    override fun viewForNativeRef(ref: String): View? = activeRenderer?.viewForNativeRef(ref)

    /** ViewRef module: the renderer that owns `nativeRef` views of this surface. */
    internal fun nativeRefRenderer(): dev.pam.nativeapp.render.PamRenderer? = activeRenderer

    /** Uptime of this Activity's first committed native frame (0 = none yet). */
    @Volatile
    internal var firstFrameUptimeMillis = 0L
        private set
    private var runtimeEntryPath: String? = null
    private var recoveryAttempts = 0
    private var recoveryRunnable: Runnable? = null
    private lateinit var devTools: PamDevToolsOverlay
    private var devToolsReceiver: BroadcastReceiver? = null
    private val diagnosticsExecutor: ExecutorService = Executors.newSingleThreadExecutor()
    private var viewportWidth = 0
    private var viewportHeight = 0
    private var viewportUpdateScheduled = false
    private var viewportUpdateReplayRequested = false
    private var forceScheduledViewportUpdate = false

    /** The configuration the mounted views were built for (see onConfigurationChanged). */
    private var appliedConfiguration: Configuration? = null
    private var configurationRemountPending = false

    /**
     * A plugin's text processor changed its results (e.g. the EmojiCompat
     * font loaded): every text is measured again and the views rebuilt once,
     * the same path as a font-scale change.
     */
    private val textProcessorChanged = Runnable {
        if (!runtimeStarted || isDestroyed) return@Runnable
        configurationRemountPending = true
        updateViewportFromWindow(force = true)
    }

    /** Surface remounts caused by a handled font scale, density or locale change. */
    internal var configurationRemounts = 0
        private set

    /** Guards the hand-off between the runtime launch thread and onDestroy. */
    private val launchLock = Any()
    private var launchRequested = false
    private var runtimeLaunched = false
    private var surfaceDestroyed = false
    private var retainedRuntime = false

    /**
     * The window's first draw (and so the dismissal of the system splash or
     * starting window) waits for the first committed PHP frame: the user goes
     * from the splash straight to the app, never through an empty window.
     */
    private var splashHold: ViewTreeObserver.OnPreDrawListener? = null

    /** pam-native.json `appearance.firstFrame` ("php", the default, or "window"). */
    private val firstFrameWaitsForPhp: Boolean by lazy(LazyThreadSafetyMode.NONE) {
        resources.getBoolean(R.bool.pam_first_frame_waits_for_php)
    }
    private var splashHoldRoot: View? = null

    override fun attachBaseContext(newBase: Context) {
        super.attachBaseContext(newBase)
        // Below Android 12 the persisted appearance must reach the activity
        // configuration before resources and the DayNight theme are created.
        PamAppearance.overrideConfiguration(newBase)?.let(::applyOverrideConfiguration)
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        // Not [PamTrace.section]: every super.onCreate call stays in this
        // method (lint MissingSuperCall). Outside a capture it does nothing.
        val steps = PamTrace.steps()
        Trace.beginSection(PamTrace.START_ON_CREATE)
        try {
            if (PamWebActivity.required(this)) {
                webFallback = true
                super.onCreate(savedInstanceState)
                startActivity(Intent(intent).setClass(this, PamWebActivity::class.java))
                finish()
                return
            }
            if (BuildConfig.DEBUG || BuildConfig.BUILD_TYPE == "benchmark") {
                Log.d(
                    PERFORMANCE_TAG,
                    "activityCreateMs=${SystemClock.uptimeMillis() - processStartUptimeMillis()}",
                )
            }
            // Library load and bundle resolution start before anything else so
            // they overlap the native view setup below.
            steps.next(PamTrace.CREATE_PREPARE)
            val retainedAtCreate = PamRuntimeHost.runtime?.takeIf(PamRuntime::isRunning)
            if (retainedAtCreate == null) PamStartup.prepare(applicationContext)
            steps.next(PamTrace.CREATE_THEME)
            // The manifest theme colours the starting window's bars; the running
            // Activity is edge to edge with transparent bars (theme attributes,
            // not the deprecated Window bar-colour setters).
            setTheme(R.style.Theme_PamNative_Content)
            super.onCreate(savedInstanceState)
            steps.next(PamTrace.CREATE_APPEARANCE)
            dev.pam.nativeapp.text.PamTextProcessors.addListener(textProcessorChanged)
            appliedConfiguration = Configuration(resources.configuration)
            PamAppearance.applyPlatformNightMode(this)
            PamAppearance.applyStartingWindowTheme(this)
            // Export the effective scheme to PHP before its first frame.
            PamAppearance.exportEnvironment(this)
            steps.next(PamTrace.CREATE_VIEWS)
            val host = PamRootHost(this).also { rootHost = it }
            devTools = PamDevToolsOverlay(this)
            val renderer = PamRenderer(this, host) { nodeId, kind, payload ->
                runtime.dispatchEvent(nodeId, kind, payload)
            }
            activeRenderer = renderer
            // One bad prop never takes the tree down: it is skipped by the
            // renderer and surfaces here as a non-fatal native error.
            renderer.onPropertyError = { message ->
                handleRuntimeReport(RuntimeErrorReport.native(message, fatal = false, phase = "render"))
            }
            val onFrameCommitted: (RuntimeFrameMetrics) -> Unit = {
                devTools.update(it)
                errorOverlay?.onFrameCommitted()
                if (::rootHost.isInitialized) rootHost.resolvePredictiveBack()
                recoveryAttempts = 0
                recoveryRunnable?.let(window.decorView::removeCallbacks)
                recoveryRunnable = null
                if (firstFrameUptimeMillis == 0L) {
                    firstFrameUptimeMillis = SystemClock.uptimeMillis()
                }
                if (!fullyDrawnReported) {
                    fullyDrawnReported = true
                    if (BuildConfig.DEBUG || BuildConfig.BUILD_TYPE == "benchmark") {
                        Log.d(
                            PERFORMANCE_TAG,
                            "firstFrameMs=${firstFrameUptimeMillis - processStartUptimeMillis()} " +
                                "mountNs=${it.mountNanos}",
                        )
                    }
                    PamTrace.section(PamTrace.START_FULLY_DRAWN) { reportFullyDrawn() }
                    // This frame is drawn by the traversal that follows; two frames
                    // later it is on screen, and the bundle seal may compete for I/O.
                    val choreographer = android.view.Choreographer.getInstance()
                    choreographer.postFrameCallback {
                        choreographer.postFrameCallback { PamBundleBootstrap.onFirstFrameDrawn() }
                    }
                }
                // Same Choreographer frame: the traversal that follows draws it.
                releaseSplash()
                if (lifecycle.currentState.isAtLeast(androidx.lifecycle.Lifecycle.State.RESUMED)) DeferredBundleAssets.resume()
            }
            // Embedded PHP lives as long as the process. When the previous
            // Activity finished (Back at the root, system recreation) while the
            // process survived, re-attach to that runtime and remount its tree
            // instead of booting PHP a second time in the same process.
            steps.next(PamTrace.CREATE_RUNTIME)
            val retained = retainedAtCreate?.takeIf(PamRuntime::isRunning)
            retainedRuntime = retained != null
            if (retained != null) {
                runtime = retained
                retained.attach(
                    context = this,
                    renderer = renderer,
                    reportError = { message -> handleRuntimeError(message) },
                    onFrameCommitted = onFrameCommitted,
                    onDiagnostic = ::recordDiagnostic,
                )
            } else {
                runtime = PamRuntime(
                    context = this,
                    renderer = renderer,
                    reportError = { message -> handleRuntimeError(message) },
                    onFrameCommitted = onFrameCommitted,
                    onDiagnostic = ::recordDiagnostic,
                    installModules = false,
                )
                // PHP reads its launch intent while booting.
                PamDeepLinks.captureInitial(declaredLink(intent))
                HostEvents.initialIntent(this, intent)
                // API 30+ reports the window bounds and system-bar/cutout insets
                // before the first layout: PHP boots now, while the rest of the
                // native surface is built and the window runs its first
                // traversal. Older releases learn insets from that traversal and
                // launch from the held pre-draw (see holdSplash).
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) launchRuntime()
                // Built while PHP boots (~13-19 ms on a Galaxy S10); a module
                // call that arrives first is queued until they exist. With
                // appearance.firstFrame "window" they are built right after the
                // window's first draw instead, off the path to that frame.
                steps.next(PamTrace.CREATE_MODULES)
                if (firstFrameWaitsForPhp) {
                    runtime.installModules()
                } else {
                    window.decorView.post { if (!isDestroyed) runtime.installModules() }
                }
            }
            // Keep one deterministic edge-to-edge contract on every supported
            // Android version. Insets are consumed by PAM views, never implicitly
            // by the decor view or an OEM-specific compatibility path. Neither
            // this nor the bar colours change the metrics PHP booted with.
            // Bars are transparent from Theme.PamNative.Content: this is
            // WindowCompat.enableEdgeToEdge without its deprecated colour setters.
            steps.next(PamTrace.CREATE_WINDOW)
            WindowCompat.setDecorFitsSystemWindows(window, false)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                window.attributes = window.attributes.apply {
                    layoutInDisplayCutoutMode =
                        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                            WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_ALWAYS
                        } else {
                            WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_SHORT_EDGES
                        }
                }
            }
            // Paint the window in the effective scheme before any content exists,
            // even when the system theme and the persisted override disagree.
            applyDefaultSystemBars()
            // While PHP boots (or the retained tree is replayed) the UI thread is
            // idle: build the first frame's views ahead of its batch.
            renderer.prewarmViews()
            steps.next(PamTrace.CREATE_CONTENT)
            val root = FrameLayout(this)
            root.addView(
                host,
                FrameLayout.LayoutParams(
                    FrameLayout.LayoutParams.MATCH_PARENT,
                    FrameLayout.LayoutParams.MATCH_PARENT,
                ),
            )
            root.addView(
                devTools,
                FrameLayout.LayoutParams(
                    FrameLayout.LayoutParams.MATCH_PARENT,
                    FrameLayout.LayoutParams.MATCH_PARENT,
                ),
            )
            errorOverlayParent = root
            errorOverlay?.let(root::addView)
            setContentView(root)
            dev.pam.nativeapp.render.PamSafeAreaInspector.attach(window, "Activity")
            holdSplash(root)
            steps.next(PamTrace.CREATE_CALLBACKS)
            val (windowWidth, windowHeight) = resolvedViewportSize()
            viewportWidth = windowWidth
            viewportHeight = windowHeight
            applyDefaultSystemBars()
            registerBackCallback()
            registerDevTools()
            if (retained != null) {
                // PHP already consumed its launch intent; this one is a new open.
                declaredLink(intent)?.let(PamDeepLinks::reportOpened)
                HostEvents.openedIntent(this, intent)
                runtimeEntryPath = PamRuntimeHost.entryPath
                runtimeStarted = true
                bindRuntimeSurface()
                // Window metrics, insets or font scale may differ from the
                // surface that rendered last; relayout once the window settles.
                scheduleViewportUpdate(force = true)
                return
            }
        } finally {
            // The open step is nested in the onCreate section: end it first,
            // and end onCreate even if that throws (lint UnclosedTrace).
            try {
                steps.end()
            } finally {
                Trace.endSection()
            }
        }
    }

    /**
     * Boots embedded PHP off the UI thread with the window geometry known now
     * (bundle resolution overlapped the native setup, see [PamStartup]). The
     * surface is bound on the UI thread before the first PHP batch arrives.
     */
    private fun launchRuntime() {
        if (launchRequested || retainedRuntime) return
        launchRequested = true
        val (windowWidth, windowHeight) = resolvedViewportSize()
        viewportWidth = windowWidth
        viewportHeight = windowHeight
        val density = resources.displayMetrics.density
        val widthDp = windowWidth / density
        val heightDp = windowHeight / density
        val safeArea = currentSafeAreaInsets()
        dispatchedSafeArea = safeArea
        exportBootMetrics(widthDp, heightDp, safeArea)
        val textScale = PamTextScale.effective(this)
        val dark = isDarkAppearance()
        val safeAreaDp = floatArrayOf(
            safeArea.left / density,
            safeArea.top / density,
            safeArea.right / density,
            safeArea.bottom / density,
        )
        val bundle = PamStartup.prepare(applicationContext)
        val main = Handler(Looper.getMainLooper())
        Thread(
            {
                // The PHP worker inherits this thread's priority.
                runCatching { Process.setThreadPriority(Process.THREAD_PRIORITY_DISPLAY) }
                val launched = runCatching {
                    val entry = PamTrace.section(PamTrace.START_AWAIT_BUNDLE) { PamStartup.awaitEntry(bundle) }
                    synchronized(launchLock) {
                        if (surfaceDestroyed) return@runCatching null
                        PamTrace.section(PamTrace.START_RUNTIME) {
                            runtime.start(entry, widthDp, heightDp, textScale, dark, safeAreaDp)
                        }
                        // From here PHP lives as long as the process: a
                        // destroyed surface detaches instead of closing it.
                        PamRuntimeHost.runtime = runtime
                        PamRuntimeHost.entryPath = entry.absolutePath
                        runtimeLaunched = true
                    }
                    if (BuildConfig.DEBUG || BuildConfig.BUILD_TYPE == "benchmark") {
                        Log.d(
                            PERFORMANCE_TAG,
                            "runtimeStartMs=${SystemClock.uptimeMillis() - processStartUptimeMillis()}",
                        )
                    }
                    entry
                }
                main.postAtFrontOfQueue {
                    if (isDestroyed) return@postAtFrontOfQueue
                    launched
                        .onSuccess { entry -> if (entry != null) onRuntimeLaunched(entry) }
                        .onFailure { handleRuntimeError(it.message ?: "Pam Native failed to start") }
                }
            },
            "pam-runtime-launch",
        ).start()
    }

    private fun onRuntimeLaunched(entry: File) {
        runtimeEntryPath = entry.absolutePath
        runtimeStarted = true
        bindRuntimeSurface()
    }

    private fun holdSplash(root: View) {
        val observer = root.viewTreeObserver
        val hold = ViewTreeObserver.OnPreDrawListener {
            // Below API 30 the insets exist once this first traversal laid
            // the window out; PHP boots before anything is drawn.
            if (!launchRequested && !retainedRuntime) launchRuntime()
            // appearance.firstFrame "window": the themed window draws now and
            // PHP's first frame replaces it (an app whose first PHP frame is
            // its background anyway shows the same pixels sooner).
            splashHold == null || !firstFrameWaitsForPhp
        }
        splashHold = hold
        splashHoldRoot = root
        observer.addOnPreDrawListener(hold)
    }

    /** Lets the window draw: first PHP frame committed or an error. */
    private fun releaseSplash() {
        val hold = splashHold ?: return
        splashHold = null
        val root = splashHoldRoot
        splashHoldRoot = null
        root?.viewTreeObserver?.takeIf { it.isAlive }?.removeOnPreDrawListener(hold)
        root?.invalidate()
    }

    private fun bindRuntimeSurface() {
        run {
            rootHost.onStableInsetsChanged = { scheduleViewportUpdate() }
            rootHost.onImeInsetChanged = { inset ->
                val density = resources.displayMetrics.density
                runtime.updateKeyboardInset(inset / density, rootHost.publishedImeInset / density)
            }
            rootHost.windowFocused = ::hasWindowFocus
            // A re-attached runtime may still carry the previous host's IME.
            runtime.updateKeyboardInset(
                rootHost.imeBottomInset / resources.displayMetrics.density,
                rootHost.publishedImeInset / resources.displayMetrics.density,
            )
            // The runtime may start after the first window layout (assets are
            // installed off the UI thread); reconcile insets and metrics now.
            scheduleViewportUpdate(force = true)
            window.decorView.addOnLayoutChangeListener { _, _, _, _, _, _, _, _, _ ->
                scheduleViewportUpdate()
            }
            if (BuildConfig.DEBUG) {
                hotReload = HotReloadClient(
                    context = this,
                    initialEntryPath = runtimeEntryPath,
                    onReload = { receipt -> runOnUiThread {
                        // A previous syntax error or exception clears here;
                        // the overlay returns only if this version fails too.
                        errorOverlay?.clearError()
                        runtimeEntryPath = receipt.entryPath
                        PamRuntimeHost.entryPath = receipt.entryPath
                        runtime.reload(
                            receipt.entryPath,
                            receipt.confirmedAtNanos,
                            receipt.transferredBytes,
                            receipt.previousRequestReleased,
                            receipt.beforeNextRequest,
                        )
                    } },
                    onError = { message ->
                        runOnUiThread {
                            errors.report(
                                RuntimeErrorReport.native(message, fatal = false, phase = "hot-reload"),
                            )
                        }
                    },
                ).also { it.start() }
            }
        }
        if (lifecycle.currentState.isAtLeast(androidx.lifecycle.Lifecycle.State.RESUMED)) {
            runtime.onHostResume()
        }
    }

    /** onPause happened in Picture-in-Picture: the runtime was not paused. */
    private var pauseSkippedForPictureInPicture = false

    override fun onResume() {
        super.onResume()
        pauseSkippedForPictureInPicture = false
        hiddenTrimHandler.removeCallbacks(hiddenTrim)
        if (firstFrameUptimeMillis > 0L) DeferredBundleAssets.resume()
        HostEvents.foreground(true)
        if (runtimeStarted) {
            runtime.onHostResume()
            runtime.dispatchLifecycle(EVENT_APP_STATE, APP_STATE_ACTIVE.toString().toByteArray())
        }
    }

    /**
     * The intent's URL when one of this activity's VIEW intent filters accepts it. Any app can
     * start the exported activity explicitly with any `data`; PHP only sees the links the app
     * declares (`deepLinks`), as on iOS.
     */
    private fun declaredLink(intent: Intent?): String? =
        PamDeepLinks.declared(intent?.dataString) { url ->
            val view = Intent(Intent.ACTION_VIEW, Uri.parse(url)).setPackage(packageName)
            val matches = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                packageManager.queryIntentActivities(view, PackageManager.ResolveInfoFlags.of(0))
            } else {
                @Suppress("DEPRECATION")
                packageManager.queryIntentActivities(view, 0)
            }
            matches.isNotEmpty()
        }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        PamDeepLinks.reportOpened(declaredLink(intent))
        HostEvents.openedIntent(this, intent)
    }

    override fun onPause() {
        DeferredBundleAssets.pause()
        HostEvents.foreground(false)
        // Picture-in-Picture (android.pictureInPicture): the activity is
        // paused but still on screen, so its video keeps playing and PHP
        // stays active; closing the PiP window stops it (onStop).
        pauseSkippedForPictureInPicture = runtimeStarted && isInPictureInPictureMode
        if (runtimeStarted && !pauseSkippedForPictureInPicture) {
            runtime.onHostPause()
            runtime.dispatchLifecycle(EVENT_APP_STATE, APP_STATE_INACTIVE.toString().toByteArray())
        }
        super.onPause()
    }

    override fun onStop() {
        if (runtimeStarted && pauseSkippedForPictureInPicture) {
            // The PiP window was closed: the pause it skipped comes first.
            runtime.onHostPause()
            runtime.dispatchLifecycle(EVENT_APP_STATE, APP_STATE_INACTIVE.toString().toByteArray())
        }
        pauseSkippedForPictureInPicture = false
        if (runtimeStarted) {
            runtime.onHostBackground()
            runtime.dispatchLifecycle(EVENT_APP_STATE, APP_STATE_BACKGROUND.toString().toByteArray())
            hiddenTrimHandler.removeCallbacks(hiddenTrim)
            hiddenTrimHandler.postDelayed(hiddenTrim, HIDDEN_TRIM_DELAY_MS)
        }
        super.onStop()
    }

    /**
     * Some devices never send TRIM_MEMORY_UI_HIDDEN (the process keeps level
     * 0 in background): a stopped activity releases its offscreen content
     * itself once the app stayed hidden briefly (a quick app switch keeps
     * everything).
     */
    private val hiddenTrimHandler = Handler(Looper.getMainLooper())
    private val hiddenTrim = Runnable {
        if (!runtimeStarted || isChangingConfigurations) return@Runnable
        runtime.trimMemory(critical = false, hidden = true)
        runtime.dispatchLifecycle(EVENT_MEMORY_PRESSURE, MEMORY_PRESSURE_MODERATE.toString().toByteArray())
    }

    /**
     * Every change the manifest's `configChanges` declares arrives here
     * instead of recreating the Activity, so PHP, its module registry and
     * plugin state stay bound to this surface. Size, orientation, keyboard
     * and uiMode changes are a relayout plus a dimensions event; font scale,
     * density, locale and layout direction also rebuild the mounted views
     * (see [SURFACE_REMOUNT_CHANGES] and docs/android-activity-lifecycle.md).
     */
    override fun onConfigurationChanged(newConfig: Configuration) {
        super.onConfigurationChanged(newConfig)
        val current = Configuration(resources.configuration)
        val changes = appliedConfiguration?.diff(current) ?: 0
        appliedConfiguration = current
        if (!runtimeStarted) return
        if (requiresSurfaceRemount(changes)) {
            configurationRemountPending = true
            runtime.prepareSurfaceRemount()
        } else if (changes != 0) {
            // A rotation or a new window size: on Android 11+ the IME hides
            // while the window reconfigures, which must not blur the input.
            runtime.holdFocusAcrossConfigurationChange()
        }
        applyDefaultSystemBars()
        runtime.invalidateSystemBars()
        scheduleViewportUpdate(force = true)
    }

    @Suppress("DEPRECATION", "OVERRIDE_DEPRECATION")
    override fun onTrimMemory(level: Int) {
        super.onTrimMemory(level)
        if (!runtimeStarted) return
        val pressure = memoryPressureForTrimLevel(level)
        runtime.trimMemory(
            pressure == MEMORY_PRESSURE_CRITICAL,
            hidden = trimLevelHidesUi(level),
            cached = trimLevelCachesProcess(level),
        )
        runtime.dispatchLifecycle(EVENT_MEMORY_PRESSURE, pressure.toString().toByteArray())
    }

    @Deprecated("Deprecated in Android")
    override fun onLowMemory() {
        if (runtimeStarted) {
            runtime.trimMemory(critical = true)
            runtime.dispatchLifecycle(
                EVENT_MEMORY_PRESSURE,
                MEMORY_PRESSURE_CRITICAL.toString().toByteArray(),
            )
        }
        super.onLowMemory()
    }

    /**
     * Remote control, game pad and keyboard keys reach PHP first: the
     * nearest `onKeyDown`, then `captureKeys`, `nextFocus*` and focus groups.
     */
    // super is the platform Activity method; lint flags androidx's override.
    // KeyEvent handling covers hardware keys and legacy Android; gesture Back
    // is registered separately through OnBackAnimationCallback below.
    @SuppressLint("RestrictedApi", "GestureBackNavigation")
    override fun dispatchKeyEvent(event: KeyEvent): Boolean {
        if (consumeModalBackKey(event)) return true
        val previousBackKey = dispatchingBackKey
        if (event.keyCode == KeyEvent.KEYCODE_BACK) {
            dispatchingBackKey = PamBackKey(event.deviceId, event.downTime)
        }
        try {
            if (dispatchPamKey(window.decorView, event)) return true
            return super.dispatchKeyEvent(event)
        } finally {
            dispatchingBackKey = previousBackKey
        }
    }

    /** Shared by the activity and its dialog windows before key dispatch. */
    // Deduplicate only delivered key events; predictive callbacks keep their
    // own platform registration and are not synthesized into key presses.
    @SuppressLint("GestureBackNavigation")
    internal fun consumeModalBackKey(event: KeyEvent): Boolean {
        if (event.keyCode != KeyEvent.KEYCODE_BACK) return false
        if (event.action != KeyEvent.ACTION_DOWN && event.action != KeyEvent.ACTION_UP) return false
        return backDispatchGuard.observeKey(
            PamBackKey(event.deviceId, event.downTime),
            canBeginInteraction = !event.isCanceled && event.repeatCount == 0,
        )
    }

    /** Keys of a window this activity owns (itself, a Modal's dialog). */
    internal fun dispatchPamKey(root: View, event: KeyEvent): Boolean =
        runtimeStarted && activeRenderer?.dispatchKey(root, event) == true

    internal fun observePamFocus(root: View) {
        activeRenderer?.observeFocus(root)
    }

    internal fun unobservePamFocus(root: View) {
        activeRenderer?.unobserveFocus(root)
    }

    // API 33+ is handled by registerBackCallback(), including predictive
    // progress on API 34+. These overrides are the legacy keyboard/button
    // path retained exclusively for older supported Android releases.
    @SuppressLint("GestureBackNavigation")
    override fun onKeyUp(keyCode: Int, event: KeyEvent): Boolean {
        if (keyCode == KeyEvent.KEYCODE_BACK) {
            if (event.isCanceled) return true
            if (errorOverlay?.consumeBack() == true) return true
            if (consumeSuppressedBack()) return true
            if (runtime.consumePresentedModalBack()) return true
            if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) {
                runtime.dispatchBack()
                return true
            }
        }
        return super.onKeyUp(keyCode, event)
    }

    @Suppress("DEPRECATION")
    @SuppressLint("GestureBackNavigation")
    override fun onBackPressed() {
        if (errorOverlay?.consumeBack() == true) return
        if (!runtimeStarted) {
            super.onBackPressed()
            return
        }
        if (consumeSuppressedBack()) return
        if (runtime.consumePresentedModalBack()) return
        runtime.dispatchBack()
    }

    override val isActivityResultHostActive: Boolean
        get() = !isFinishing && !isDestroyed

    @Suppress("DEPRECATION")
    override fun launchForResult(intent: Intent, callback: (Int, Intent?) -> Unit) {
        val request = nextActivityRequest++
        activityResultCallbacks[request] = callback
        try {
            startActivityForResult(intent, request)
        } catch (error: RuntimeException) {
            activityResultCallbacks.remove(request)
            throw error
        }
    }

    /** Like launchForResult for a PendingIntent's sender (Play Services resolution dialogs). */
    @Suppress("DEPRECATION")
    override fun launchIntentSenderForResult(sender: IntentSender, callback: (Int, Intent?) -> Unit) {
        val request = nextActivityRequest++
        activityResultCallbacks[request] = callback
        try {
            startIntentSenderForResult(sender, request, null, 0, 0, 0)
        } catch (error: IntentSender.SendIntentException) {
            activityResultCallbacks.remove(request)
            throw error
        }
    }

    @Deprecated("Deprecated in Android")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        val callback = activityResultCallbacks.remove(requestCode)
        if (callback != null) {
            callback(resultCode, data)
            return
        }
        super.onActivityResult(requestCode, resultCode, data)
    }

    override fun onDestroy() {
        backDispatchHandler.removeCallbacks(releaseBackDispatch)
        if (webFallback) {
            super.onDestroy()
            return
        }
        hiddenTrimHandler.removeCallbacks(hiddenTrim)
        dev.pam.nativeapp.text.PamTextProcessors.removeListener(textProcessorChanged)
        dev.pam.nativeapp.render.PamSafeAreaInspector.detach(window)
        releaseSplash()
        recoveryRunnable?.let(window.decorView::removeCallbacks)
        recoveryRunnable = null
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            backCallback?.let { onBackInvokedDispatcher.unregisterOnBackInvokedCallback(it) }
            backCallback = null
        }
        hotReload?.close()
        devToolsReceiver?.let(::unregisterReceiver)
        devToolsReceiver = null
        diagnosticsExecutor.shutdownNow()
        val launched = synchronized(launchLock) {
            surfaceDestroyed = true
            runtimeLaunched
        }
        if ((runtimeStarted || launched) && PamRuntimeHost.runtime === runtime) {
            // Keep PHP (and its state) alive for the next Activity; only this
            // surface goes away. Shutting embedded PHP down in a live process
            // is not restartable and crashed or hung the relaunch. A
            // recreated Activity (not one the user finished) opens with its
            // lists and ScrollViews on the rows this one showed.
            runtime.detach(this, keepViewState = isChangingConfigurations || !isFinishing)
        } else {
            runtime.close()
        }
        runtimeStarted = false
        permissionCallbacks.clear()
        // Results of activities started by this instance cannot reach these
        // callbacks any more; modules fail their own pending requests on close.
        activityResultCallbacks.clear()
        super.onDestroy()
    }

    /**
     * Debug builds (or `devErrorOverlay: "always"`) queue every error in the
     * LogBox-style overlay. Production never shows stacks: non-fatal errors
     * are logged only (PHP App::onError() listeners already received them);
     * fatal ones retry with backoff and then show the friendly fallback.
     */
    private fun handleRuntimeError(message: String) = handleRuntimeReport(RuntimeErrorReport.parse(message))

    private fun handleRuntimeReport(report: RuntimeErrorReport) {
        // Whatever the error UI is (overlay, fallback or a recovery frame),
        // the window must be allowed to draw it.
        releaseSplash()
        devTools.record(RuntimeDiagnostic(RuntimeDiagnosticKind.ERROR, "${report.shortType}: ${report.message}".take(160)))
        Log.e(ERROR_TAG, report.logText(BuildConfig.DEBUG))
        if (errors.developerMode) {
            errors.report(report)
            return
        }
        if (!report.fatal) return
        val entry = runtimeEntryPath
        if (entry == null || recoveryAttempts >= MAX_RUNTIME_RECOVERY_ATTEMPTS) {
            errors.showFallback()
            return
        }
        if (recoveryRunnable != null) return
        recoveryAttempts++
        val delay = (250L shl (recoveryAttempts - 1)).coerceAtMost(2_000L)
        recoveryRunnable = Runnable {
            recoveryRunnable = null
            if (!isFinishing && !isDestroyed && runtimeStarted) {
                runCatching { runtime.reload(entry) }
                    .onFailure {
                        handleRuntimeError(it.message ?: "Pam Native recovery failed")
                    }
            }
        }.also { window.decorView.postDelayed(it, delay) }
    }

    private fun recordDiagnostic(diagnostic: RuntimeDiagnostic) {
        devTools.record(diagnostic)
        if (diagnostic.kind == RuntimeDiagnosticKind.HOT_RELOAD) {
            hotReload?.reportReloaded(diagnostic.durationNanos, diagnostic.failed)
        }
    }

    /**
     * App::reload(): a cold start on the active entry inside this window,
     * posted so the calling PHP request finishes first. Unlike the hot reload,
     * no `#[State]` is recorded or restored.
     */
    internal fun requestRuntimeReload() {
        window.decorView.post { relaunchRuntime(fresh = true) }
    }

    /**
     * Reload / "Try again" from the error overlay: a fresh PHP runtime on the
     * active entry. A live request records hot reload state first.
     */
    private fun reloadAfterError() = relaunchRuntime(fresh = false)

    private fun relaunchRuntime(fresh: Boolean) {
        recoveryRunnable?.let(window.decorView::removeCallbacks)
        recoveryRunnable = null
        recoveryAttempts = 0
        val entry = runtimeEntryPath
        if (!runtimeStarted || entry == null) {
            recreate()
            return
        }
        runCatching { runtime.reload(entry, fresh = fresh) }
            .onFailure { handleRuntimeError(it.message ?: "Pam Native reload failed") }
    }

    @SuppressLint("InlinedApi")
    private fun registerDevTools() {
        if (!BuildConfig.DEBUG) return
        val receiver = object : BroadcastReceiver() {
            override fun onReceive(context: Context?, intent: Intent?) {
                when (intent?.action) {
                    DEVTOOLS_ACTION -> {
                        val shown = devTools.toggle()
                        Log.i("PamNativeDevTools", if (shown) "shown" else "hidden")
                    }
                    DIAGNOSTICS_ACTION -> publishDiagnostics(intent)
                    LAYOUT_ACTION -> publishLayout(intent)
                }
            }
        }
        val filter = IntentFilter().apply {
            addAction(DEVTOOLS_ACTION)
            addAction(DIAGNOSTICS_ACTION)
            addAction(LAYOUT_ACTION)
        }
        // ContextCompat: the flags overload is API 26 (Android 7.x crashed at launch).
        androidx.core.content.ContextCompat.registerReceiver(
            this,
            receiver,
            filter,
            android.Manifest.permission.DUMP,
            null,
            androidx.core.content.ContextCompat.RECEIVER_EXPORTED,
        )
        devToolsReceiver = receiver
    }

    private fun publishDiagnostics(intent: Intent) {
        publishSnapshot(intent, DIAGNOSTICS_FILE_PREFIX) { devTools.snapshotJson() }
    }

    /** Debug only: the layout of every renderer surface, as UI geometry tests read it. */
    private fun publishLayout(intent: Intent) {
        publishSnapshot(intent, LAYOUT_FILE_PREFIX) {
            val decor = window.decorView
            val insets = androidx.core.view.ViewCompat.getRootWindowInsets(decor)
                ?.getInsets(androidx.core.view.WindowInsetsCompat.Type.systemBars() or androidx.core.view.WindowInsetsCompat.Type.displayCutout())
            val root = org.json.JSONObject(activeRenderer?.layoutSnapshotJson() ?: "{}")
            root.put("screen", org.json.JSONArray().put(decor.width).put(decor.height))
            root.put("insets", org.json.JSONArray().put(insets?.left ?: 0).put(insets?.top ?: 0).put(insets?.right ?: 0).put(insets?.bottom ?: 0))
            root.put("fontScale", resources.configuration.fontScale.toDouble())
            root.put("rtl", decor.layoutDirection == View.LAYOUT_DIRECTION_RTL)
            root.toString()
        }
    }

    private fun publishSnapshot(intent: Intent, prefix: String, capture: () -> String) {
        val requestId = intent.getStringExtra(DIAGNOSTICS_REQUEST_EXTRA).orEmpty()
        if (!requestId.matches(DIAGNOSTICS_REQUEST_PATTERN)) return
        val snapshot = capture()
        val directory = cacheDir
        diagnosticsExecutor.execute {
            directory.listFiles { file ->
                file.name.startsWith(prefix)
            }?.forEach(File::delete)
            val temporary = File(directory, "$prefix$requestId.tmp")
            val destination = File(directory, "$prefix$requestId.json")
            runCatching {
                temporary.writeText(snapshot, Charsets.UTF_8)
                check(temporary.renameTo(destination)) { "cannot publish Native diagnostics" }
            }.onFailure {
                temporary.delete()
                Log.w("PamNativeDevTools", "Cannot publish diagnostics", it)
            }
        }
    }

    override fun requestPamPermission(permission: String, callback: (Boolean) -> Unit) {
        if (checkSelfPermission(permission) == PackageManager.PERMISSION_GRANTED) {
            callback(true)
            return
        }
        val request = nextPermissionRequest++
        if (nextPermissionRequest > 60_000) nextPermissionRequest = 40_000
        permissionCallbacks[request] = callback
        requestPermissions(arrayOf(permission), request)
    }

    override fun requestPamPermissions(permissions: Array<String>, callback: (Boolean) -> Unit) {
        if (permissions.any { checkSelfPermission(it) == PackageManager.PERMISSION_GRANTED }) {
            callback(true)
            return
        }
        val request = nextPermissionRequest++
        if (nextPermissionRequest > 60_000) nextPermissionRequest = 40_000
        permissionCallbacks[request] = callback
        requestPermissions(permissions, request)
    }

    /**
     * Requests [permissions] even when one is already granted: on Android 14+
     * with partial media access this shows the photo/video selection again.
     */
    override fun requestPamPermissionsAgain(permissions: Array<String>, callback: (Boolean) -> Unit) {
        val request = nextPermissionRequest++
        if (nextPermissionRequest > 60_000) nextPermissionRequest = 40_000
        permissionCallbacks[request] = callback
        requestPermissions(permissions, request)
    }

    override fun onRequestPermissionsResult(
        requestCode: Int,
        permissions: Array<out String>,
        grantResults: IntArray,
    ) {
        val callback = permissionCallbacks.remove(requestCode)
        if (callback != null) {
            callback(grantResults.any { it == PackageManager.PERMISSION_GRANTED })
            return
        }
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
    }

    private fun registerBackCallback() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) return

        backCallback = if (Build.VERSION.SDK_INT >= 34) {
            object : OnBackAnimationCallback {
                private var interactive = false

                override fun onBackStarted(backEvent: BackEvent) {
                    backDispatchGuard.beginInteraction()
                    interactive = if (
                        errorOverlay?.isBlocking == true
                        || runtime.hasPresentedModal()
                        || !isEdgeSwipe(backEvent)
                    ) {
                        // A Back the user does not drag (the Back key or
                        // button) never moves the route: the runtime either
                        // pops with its own transition or consumes it.
                        false
                    } else {
                        rootHost.startPredictiveBack()
                    }
                }

                override fun onBackProgressed(backEvent: BackEvent) {
                    if (interactive) rootHost.updatePredictiveBack(backEvent.progress)
                }

                override fun onBackCancelled() {
                    if (interactive) rootHost.cancelPredictiveBack()
                    interactive = false
                }

                override fun onBackInvoked() {
                    if (errorOverlay?.consumeBack() == true) {
                        if (interactive) rootHost.cancelPredictiveBack()
                        interactive = false
                        return
                    }
                    if (consumeSuppressedBack()) {
                        if (interactive) rootHost.cancelPredictiveBack()
                        interactive = false
                        return
                    }
                    if (runtime.consumePresentedModalBack()) {
                        if (interactive) rootHost.cancelPredictiveBack()
                        interactive = false
                        return
                    }
                    if (interactive) rootHost.commitPredictiveBack()
                    interactive = false
                    runtime.dispatchBack()
                }
            }
        } else {
            OnBackInvokedCallback {
                if (
                    errorOverlay?.consumeBack() != true
                    && !consumeSuppressedBack()
                    && !runtime.consumePresentedModalBack()
                ) {
                    runtime.dispatchBack()
                }
            }
        }.also { callback ->
            onBackInvokedDispatcher.registerOnBackInvokedCallback(
                OnBackInvokedDispatcher.PRIORITY_DEFAULT,
                callback,
            )
        }
    }

    /** API 36 marks a Back key/button with EDGE_NONE; earlier ones report no drag (progress stays 0). */
    @SuppressLint("NewApi")
    private fun isEdgeSwipe(backEvent: BackEvent): Boolean =
        Build.VERSION.SDK_INT < 36 || backEvent.swipeEdge != BackEvent.EDGE_NONE

    internal fun suppressNextPamBack(event: KeyEvent? = null) {
        val key = event?.let { PamBackKey(it.deviceId, it.downTime) } ?: dispatchingBackKey
        backDispatchGuard.modalConsumed(key)
        // No time window: API 33+ button Back may have neither a KeyEvent
        // nor onBackStarted. Its next callback is a new action once this
        // dispatch finishes. Closing modal windows forward that new action.
        backDispatchHandler.removeCallbacks(releaseBackDispatch)
        backDispatchHandler.post(releaseBackDispatch)
    }

    private fun consumeSuppressedBack(): Boolean =
        backDispatchGuard.suppressesUnidentifiedCallback()

    /** The dialog window can retain focus until its exit animation ends. */
    @Suppress("DEPRECATION")
    internal fun dispatchBackFromClosingModal(event: KeyEvent? = null) {
        if (event != null && consumeModalBackKey(event)) return
        if (consumeSuppressedBack()) return
        onBackPressed()
        // The same key or an OEM activity callback must not navigate twice
        // after this explicit handoff from the closing dialog.
        suppressNextPamBack(event)
    }


    private fun isDarkAppearance(): Boolean = PamAppearance.isDark(this)

    /**
     * Applies a preference chosen at runtime without recreating the activity:
     * the window, system bars and PHP metrics restyle in place, and Android
     * 12+ delivers the per-app night mode as a handled `uiMode` change.
     */
    internal fun setAppearanceMode(mode: Int): Boolean {
        if (!PamAppearance.persist(this, mode)) return false
        PamAppearance.applyPlatformNightMode(this, mode)
        PamAppearance.applyStartingWindowTheme(this, mode)
        applyDefaultSystemBars()
        if (runtimeStarted) {
            runtime.invalidateSystemBars()
            scheduleViewportUpdate(force = true)
        }
        return true
    }

    @Suppress("DEPRECATION")
    private fun fullWindowSize(): Pair<Int, Int> {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            val bounds = window.windowManager.currentWindowMetrics.bounds
            return bounds.width() to bounds.height()
        }
        val metrics = DisplayMetrics()
        windowManager.defaultDisplay.getRealMetrics(metrics)
        return metrics.widthPixels to metrics.heightPixels
    }

    private fun resolvedViewportSize(): Pair<Int, Int> {
        val (windowWidth, windowHeight) = fullWindowSize()
        return resolvedViewportSize(
            laidOutWidth = window.decorView.width,
            laidOutHeight = window.decorView.height,
            windowWidth = windowWidth,
            windowHeight = windowHeight,
        )
    }

    private fun scheduleViewportUpdate(force: Boolean = false) {
        forceScheduledViewportUpdate = forceScheduledViewportUpdate || force
        if (viewportUpdateScheduled) {
            // A configuration callback can enqueue a pre-layout read before
            // decorView receives its new orientation bounds. Do not discard a
            // later onLayout signal just because that stale read is pending.
            viewportUpdateReplayRequested = true
            return
        }
        viewportUpdateScheduled = true
        window.decorView.post {
            viewportUpdateScheduled = false
            val shouldForce = forceScheduledViewportUpdate
            forceScheduledViewportUpdate = false
            updateViewportFromWindow(force = shouldForce)
            if (viewportUpdateReplayRequested) {
                viewportUpdateReplayRequested = false
                scheduleViewportUpdate()
            }
        }
    }

    private fun updateViewportFromWindow(force: Boolean = false) {
        if (!runtimeStarted) return
        val (width, height) = resolvedViewportSize()
        val insets = currentSafeAreaInsets()
        if (!force && width == viewportWidth && height == viewportHeight && insets == dispatchedSafeArea) return
        viewportWidth = width
        viewportHeight = height
        dispatchedSafeArea = insets
        val remount = configurationRemountPending
        configurationRemountPending = false
        // Text boxes are measured again with the new scale, density and
        // locale by the relayout below; the remount after the dimensions
        // event rebuilds the views from the retained tree.
        if (remount) runtime.invalidateTextMeasurements()
        val density = resources.displayMetrics.density
        val widthDp = width / density
        val heightDp = height / density
        runtime.updateSafeArea(
            insets.left / density,
            insets.top / density,
            insets.right / density,
            insets.bottom / density,
        )
        val configuration = resources.configuration
        val environment = styleEnvironment()
        val appearanceMode = PamAppearance.storedMode(this)
        PamAppearance.exportEnvironment(this, appearanceMode)
        runtime.updateViewport(
            widthDp,
            heightDp,
            PamTextScale.effective(this),
            isDarkAppearance(),
        )
        runtime.dispatchLifecycle(
            EVENT_DIMENSIONS,
            WireMap.encode(
                mapOf(
                    "width" to WireValue.Decimal(widthDp.toDouble()),
                    "height" to WireValue.Decimal(heightDp.toDouble()),
                    "density" to WireValue.Decimal(density.toDouble()),
                    "appearance" to WireValue.Integer(appearanceValue()),
                    "appearanceMode" to WireValue.Integer(appearanceMode.toLong()),
                    "systemAppearance" to WireValue.Integer(
                        PamAppearance.systemAppearance(this, appearanceMode).toLong(),
                    ),
                    "fontScale" to WireValue.Decimal(PamTextScale.effective(this, configuration.fontScale).toDouble()),
                    "safeAreaTop" to WireValue.Decimal((insets.top / density).toDouble()),
                    "safeAreaRight" to WireValue.Decimal((insets.right / density).toDouble()),
                    "safeAreaBottom" to WireValue.Decimal((insets.bottom / density).toDouble()),
                    "safeAreaLeft" to WireValue.Decimal((insets.left / density).toDouble()),
                    "refreshRate" to WireValue.Decimal(environment.refreshRate.toDouble()),
                    "reducedMotion" to WireValue.Flag(environment.reducedMotion),
                    "deviceType" to WireValue.Text(environment.deviceType),
                    "pointer" to WireValue.Text(environment.pointer),
                    "inputMode" to WireValue.Text(environment.inputMode),
                    "dynamicRange" to WireValue.Text("standard"),
                    "displayMode" to WireValue.Text("standalone"),
                    "foldPosture" to WireValue.Text("flat"),
                    "memoryClass" to WireValue.Decimal(environment.memoryClass.toDouble()),
                    "performanceTier" to WireValue.Decimal(environment.performanceTier.toDouble()),
                    // Same tag as DeviceInfo: useLocale() asks again when it differs.
                    "locale" to WireValue.Text(java.util.Locale.getDefault().toLanguageTag()),
                ) + cutoutMetrics(displayCutoutInsets(window.decorView), density)
                    .mapValues { WireValue.Decimal(it.value) },
            ),
        )
        if (remount) {
            configurationRemounts++
            runtime.remountSurface()
        }
    }

    private class StyleEnvironment(
        val deviceType: String,
        val inputMode: String,
        val pointer: String,
        val refreshRate: Float,
        val reducedMotion: Boolean,
        val memoryClass: Int,
        val performanceTier: Long,
    )

    private fun styleEnvironment(): StyleEnvironment {
        val configuration = resources.configuration
        val deviceType = when {
            isTelevision() -> "tv"
            configuration.smallestScreenWidthDp >= 600 -> "tablet"
            else -> "phone"
        }
        val inputMode = when {
            deviceType == "tv" -> "remote"
            configuration.keyboard != Configuration.KEYBOARD_NOKEYS -> "keyboard"
            configuration.touchscreen == Configuration.TOUCHSCREEN_NOTOUCH -> "mouse"
            else -> "touch"
        }
        @Suppress("DEPRECATION")
        val refreshRate = peakRefreshRate(windowManager.defaultDisplay)
        val memoryClass = (getSystemService(Context.ACTIVITY_SERVICE) as ActivityManager).memoryClass
        return StyleEnvironment(
            deviceType = deviceType,
            inputMode = inputMode,
            pointer = when (inputMode) {
                "remote" -> "none"
                "touch" -> "coarse"
                else -> "fine"
            },
            refreshRate = refreshRate,
            reducedMotion = Settings.Global.getFloat(
                contentResolver,
                Settings.Global.ANIMATOR_DURATION_SCALE,
                1f,
            ) == 0f,
            memoryClass = memoryClass,
            performanceTier = when {
                memoryClass >= 512 && refreshRate >= 90f -> 3L
                memoryClass >= 256 -> 2L
                else -> 1L
            },
        )
    }

    private var dispatchedSafeArea: androidx.core.graphics.Insets? = null

    /** Window bars/cutout, with a bounded fallback only for an existing bottom button bar. */
    private fun currentSafeAreaInsets(): androidx.core.graphics.Insets {
        val insets = ViewCompat.getRootWindowInsets(window.decorView)
            ?: if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                WindowInsetsCompat.toWindowInsetsCompat(windowManager.currentWindowMetrics.windowInsets)
            } else null
        val reported = insets?.let { windowSafeInsets(this, it) }
            ?: androidx.core.graphics.Insets.NONE
        return retainedWhileUnfocused(withOverscan(reported))
    }

    /**
     * TVs may crop the picture edges (overscan): Android TV keeps text and
     * focusable content inside 5% margins (48 x 27 dp on a 960 x 540 dp
     * screen). The margin joins the safe area, so SafeAreaView and
     * `useSafeAreaInsets()` keep content inside it. An app turns it off with
     * `android.tv.overscan: false` in pam-native.json (R.bool.pam_tv_overscan).
     */
    private fun withOverscan(reported: androidx.core.graphics.Insets): androidx.core.graphics.Insets {
        if (!isTelevision() || !overscanEnabled) return reported
        val width = window.decorView.width.takeIf { it > 0 } ?: resources.displayMetrics.widthPixels
        val height = window.decorView.height.takeIf { it > 0 } ?: resources.displayMetrics.heightPixels
        val horizontal = (width * OVERSCAN_FRACTION).toInt()
        val vertical = (height * OVERSCAN_FRACTION).toInt()
        return androidx.core.graphics.Insets.of(
            maxOf(reported.left, horizontal),
            maxOf(reported.top, vertical),
            maxOf(reported.right, horizontal),
            maxOf(reported.bottom, vertical),
        )
    }

    private val overscanEnabled: Boolean by lazy { resources.getBoolean(R.bool.pam_tv_overscan) }

    private fun isTelevision(): Boolean =
        resources.configuration.uiMode and Configuration.UI_MODE_TYPE_MASK == Configuration.UI_MODE_TYPE_TELEVISION

    override fun onWindowFocusChanged(hasFocus: Boolean) {
        super.onWindowFocusChanged(hasFocus)
        if (hasFocus && runtimeStarted) scheduleViewportUpdate()
    }

    private var safeAreaWindowSize: Pair<Int, Int>? = null
    private var lastFocusedSafeArea: androidx.core.graphics.Insets? = null

    /**
     * A dialog/sheet window (PAM Modal, BottomSheet, permission prompt) that
     * takes focus can make Android report this window's system-bar insets as
     * zero while the bars are still drawn over it. The base window's safe
     * area must not change because another window opened: keep the previous
     * edges for the same window size until focus returns.
     */
    private fun retainedWhileUnfocused(
        reported: androidx.core.graphics.Insets,
    ): androidx.core.graphics.Insets {
        val size = window.decorView.width to window.decorView.height
        val previous = lastFocusedSafeArea
        if (hasWindowFocus() || previous == null || safeAreaWindowSize != size) {
            safeAreaWindowSize = size
            lastFocusedSafeArea = reported
            return reported
        }
        return retainedSafeAreaInsets(previous, reported)
    }

    /** Metrics exported to PHP before its first render (PAM_BOOT_METRICS). */
    private fun exportBootMetrics(
        widthDp: Float,
        heightDp: Float,
        insets: androidx.core.graphics.Insets,
    ) {
        val density = resources.displayMetrics.density
        val json = org.json.JSONObject()
            .put("width", widthDp.toDouble())
            .put("height", heightDp.toDouble())
            .put("density", density.toDouble())
            .put("fontScale", PamTextScale.effective(this).toDouble())
            .put("safeAreaTop", (insets.top / density).toDouble())
            .put("safeAreaRight", (insets.right / density).toDouble())
            .put("safeAreaBottom", (insets.bottom / density).toDouble())
            .put("safeAreaLeft", (insets.left / density).toDouble())
        cutoutMetrics(displayCutoutInsets(window.decorView), density).forEach { (key, value) -> json.put(key, value) }
        // The same style environment the first dimensions event reports, so
        // PHP recognises that event as unchanged and skips a full re-render.
        val environment = styleEnvironment()
        json.put("refreshRate", environment.refreshRate.toDouble())
            .put("reducedMotion", environment.reducedMotion)
            .put("deviceType", environment.deviceType)
            .put("pointer", environment.pointer)
            .put("inputMode", environment.inputMode)
            .put("memoryClass", environment.memoryClass.toDouble())
            .put("performanceTier", environment.performanceTier.toDouble())
            // The first frame's I18n locale; the same tag as the dimensions event.
            .put("locale", java.util.Locale.getDefault().toLanguageTag())
        runCatching { android.system.Os.setenv("PAM_BOOT_METRICS", json.toString(), true) }
    }

    private fun appearanceValue(): Long =
        if (isDarkAppearance()) APPEARANCE_DARK else APPEARANCE_LIGHT

    @Suppress("DEPRECATION")
    internal fun applyDefaultSystemBars() {
        val dark = isDarkAppearance()
        window.setBackgroundDrawable(
            ColorDrawable(PamAppearance.color(this, R.color.pam_window_background, dark)),
        )
        // Bars stay transparent (Theme.PamNative.Content); PAM views paint them.
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            window.isStatusBarContrastEnforced = false
            window.isNavigationBarContrastEnforced = false
        }

        val lightStatus = PamAppearance.bool(this, R.bool.pam_light_status_bar, dark)
        val lightNavigation = PamAppearance.bool(this, R.bool.pam_light_navigation_bar, dark)
        // This also runs before setContentView during startup/recreation.
        // PhoneWindow.getInsetsController() dereferences its DecorView, which
        // edge-to-edge setup alone does not create on newer Android versions.
        val decor = window.decorView
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            val lightStatusMask = WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS
            val lightNavigationMask = WindowInsetsController.APPEARANCE_LIGHT_NAVIGATION_BARS
            window.insetsController?.setSystemBarsAppearance(
                (if (lightStatus) lightStatusMask else 0) or
                    (if (lightNavigation) lightNavigationMask else 0),
                lightStatusMask or lightNavigationMask,
            )
        } else {
            var flags = decor.systemUiVisibility
            flags = if (lightStatus) {
                flags or View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR
            } else {
                flags and View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR.inv()
            }
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                flags = if (lightNavigation) {
                    flags or View.SYSTEM_UI_FLAG_LIGHT_NAVIGATION_BAR
                } else {
                    flags and View.SYSTEM_UI_FLAG_LIGHT_NAVIGATION_BAR.inv()
                }
            }
            decor.systemUiVisibility = flags
        }
    }

    internal companion object {
        private const val OVERSCAN_FRACTION = 0.05f
        const val EVENT_APP_STATE = 16
        const val EVENT_DIMENSIONS = 17
        const val EVENT_MEMORY_PRESSURE = 18
        const val APP_STATE_ACTIVE = 1
        const val APP_STATE_INACTIVE = 2
        const val APP_STATE_BACKGROUND = 3
        const val MEMORY_PRESSURE_MODERATE = 1
        const val HIDDEN_TRIM_DELAY_MS = 5_000L
        const val DEVTOOLS_ACTION = "dev.pam.nativeapp.action.TOGGLE_DEVTOOLS"
        const val DIAGNOSTICS_ACTION = "dev.pam.nativeapp.action.CAPTURE_DIAGNOSTICS"
        const val LAYOUT_ACTION = "dev.pam.nativeapp.action.CAPTURE_LAYOUT"
        const val DIAGNOSTICS_REQUEST_EXTRA = "requestId"
        const val DIAGNOSTICS_FILE_PREFIX = "pam-diagnostics-"
        const val LAYOUT_FILE_PREFIX = "pam-layout-"
        val DIAGNOSTICS_REQUEST_PATTERN = Regex("[a-f0-9]{32}")
        const val MEMORY_PRESSURE_CRITICAL = 2

        /**
         * RN parity: only RUNNING_CRITICAL and COMPLETE empty the caches.
         * UI_HIDDEN/BACKGROUND/MODERATE (going to background) and the lower
         * running levels only halve them, so returning to the app does not
         * re-decode every visible image.
         */
        @Suppress("DEPRECATION")
        fun memoryPressureForTrimLevel(level: Int): Int =
            if (level == ComponentCallbacks2.TRIM_MEMORY_RUNNING_CRITICAL ||
                level >= ComponentCallbacks2.TRIM_MEMORY_COMPLETE
            ) {
                MEMORY_PRESSURE_CRITICAL
            } else {
                MEMORY_PRESSURE_MODERATE
            }

        /**
         * Declared `configChanges` whose values were baked into the mounted
         * views (px sizes from density, text sizes from fontScale, locale
         * dependent text transforms and number formats, RTL-resolved
         * gravities): the views are rebuilt from the retained tree in place.
         */
        const val SURFACE_REMOUNT_CHANGES = ActivityInfo.CONFIG_FONT_SCALE or
            ActivityInfo.CONFIG_DENSITY or
            ActivityInfo.CONFIG_LOCALE or
            ActivityInfo.CONFIG_LAYOUT_DIRECTION

        /** [changes] is a `Configuration.diff()` mask. */
        fun requiresSurfaceRemount(changes: Int): Boolean = changes and SURFACE_REMOUNT_CHANGES != 0

        /** UI_HIDDEN and the background levels: no window of the app is visible. */
        @Suppress("DEPRECATION")
        fun trimLevelHidesUi(level: Int): Boolean =
            level >= ComponentCallbacks2.TRIM_MEMORY_UI_HIDDEN

        /** The process went to the cached list: only now do decoded photos go. */
        fun trimLevelCachesProcess(level: Int): Boolean =
            level >= ComponentCallbacks2.TRIM_MEMORY_BACKGROUND

        const val APPEARANCE_LIGHT = 1L
        const val APPEARANCE_DARK = 2L
        const val MAX_RUNTIME_RECOVERY_ATTEMPTS = 3
        const val ERROR_TAG = "PamNativeErrors"
        const val PERFORMANCE_TAG = "PamNativePerf"

        fun processStartUptimeMillis(): Long = Process.getStartUptimeMillis()
    }
}
