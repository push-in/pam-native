package dev.pam.nativeapp.benchmark

import android.os.ParcelFileDescriptor
import android.os.SystemClock
import android.os.Trace
import android.view.InputDevice
import android.view.MotionEvent
import androidx.benchmark.macro.BaselineProfileMode
import androidx.benchmark.macro.CompilationMode
import androidx.benchmark.macro.ExperimentalMetricApi
import androidx.benchmark.macro.FrameTimingMetric
import androidx.benchmark.macro.MacrobenchmarkScope
import androidx.benchmark.macro.MemoryUsageMetric
import androidx.benchmark.macro.StartupMode
import androidx.benchmark.macro.StartupTimingMetric
import androidx.benchmark.macro.TraceSectionMetric
import androidx.benchmark.macro.junit4.MacrobenchmarkRule
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import androidx.test.uiautomator.By
import androidx.test.uiautomator.Configurator
import androidx.test.uiautomator.UiDevice
import androidx.test.uiautomator.UiObject2
import androidx.test.uiautomator.Until
import java.io.File
import org.junit.Assume.assumeTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/**
 * The scenarios of `benchmarks/mobile/contract.json`. The same class drives
 * the platform-native app in `benchmarks/baseline/android` (`:macrobenchmark`
 * there compiles this file), so every step must use only the contract's
 * accessibility targets.
 */
@OptIn(ExperimentalMetricApi::class)
@RunWith(AndroidJUnit4::class)
class PamNativeBenchmark {
    @get:Rule
    val benchmarkRule = MacrobenchmarkRule()

    @Test
    fun coldStartup() = benchmarkRule.measureRepeated(
        packageName = BuildConfig.TARGET_PACKAGE,
        metrics = listOf(StartupTimingMetric(), PamStartupStagesMetric()),
        compilationMode = CompilationMode.Partial(BaselineProfileMode.UseIfAvailable),
        startupMode = StartupMode.COLD,
        iterations = STARTUP_ITERATIONS,
        setupBlock = {
            pressHome()
            device.executeShellCommand("pm clear ${BuildConfig.TARGET_PACKAGE}")
        },
        measureBlock = { startActivityAndWait() },
    )

    /**
     * A cold start of an app that has run before: the process is new, but
     * its data stays (an extracted bundle, a warm opcache file cache), as on
     * every launch after the first one. One launch after `pm clear` before
     * the first iteration; `coldStartup` measures the first launch.
     */
    @Test
    fun coldStartupInstalled() {
        assumeContractScenarios()
        var launchedOnce = false
        benchmarkRule.measureRepeated(
            packageName = BuildConfig.TARGET_PACKAGE,
            metrics = listOf(StartupTimingMetric(), PamStartupStagesMetric()),
            compilationMode = CompilationMode.Partial(BaselineProfileMode.UseIfAvailable),
            startupMode = StartupMode.COLD,
            iterations = STARTUP_ITERATIONS,
            setupBlock = {
                pressHome()
                if (!launchedOnce) {
                    device.executeShellCommand("pm clear ${BuildConfig.TARGET_PACKAGE}")
                    startActivityAndWait()
                    pressHome()
                    killProcess()
                    launchedOnce = true
                }
            },
            measureBlock = { startActivityAndWait() },
        )
    }

    /**
     * `coldStartupInstalled` with an OTA update active (board #875): the
     * host verifies `files/pam/updates/active.bundle` and runs its extracted
     * release. Only the PAM app has OTA, and the update must be staged from
     * outside the app first, so this runs only when
     * `scripts/ci-native-baseline-benchmark.sh` has staged one and passes
     * `pamOtaActive=true`. Unlike `coldStartupInstalled`, no `pm clear`: it
     * would delete the update. The first launch, not measured, extracts it.
     */
    @Test
    fun coldStartupOtaActive() {
        assumeTrue(
            "pamOtaActive=true: an OTA update was staged before this run",
            InstrumentationRegistry.getArguments().getString("pamOtaActive") == "true",
        )
        var launchedOnce = false
        benchmarkRule.measureRepeated(
            packageName = BuildConfig.TARGET_PACKAGE,
            metrics = listOf(StartupTimingMetric(), PamStartupStagesMetric()),
            compilationMode = CompilationMode.None(),
            startupMode = StartupMode.COLD,
            iterations = STARTUP_ITERATIONS,
            setupBlock = {
                pressHome()
                if (!launchedOnce) {
                    startActivityAndWait()
                    pressHome()
                    killProcess()
                    launchedOnce = true
                }
            },
            measureBlock = { startActivityAndWait() },
        )
    }

    @Test
    fun propertyPatches() = benchmarkRule.measureRepeated(
        packageName = BuildConfig.TARGET_PACKAGE,
        metrics = listOf(
            FrameTimingMetric(),
            MemoryUsageMetric(MemoryUsageMetric.Mode.Last),
            TraceSectionMetric("PamNative.decode"),
            TraceSectionMetric("PamNative.mount"),
        ),
        compilationMode = CompilationMode.Full(),
        iterations = INTERACTION_ITERATIONS,
        setupBlock = {
            pressHome()
            startActivityAndWait()
            device.ensureHome()
        },
        measureBlock = {
            repeat(PATCHES_PER_ITERATION) {
                device.requireObject("benchmark-counter").click()
            }
            device.waitForIdle()
        },
    )

    @Test
    fun virtualizedListScroll() = benchmarkRule.measureRepeated(
        packageName = BuildConfig.TARGET_PACKAGE,
        metrics = listOf(FrameTimingMetric(), ScrollFramesMetric("virtualizedListScroll")),
        compilationMode = CompilationMode.Full(),
        iterations = INTERACTION_ITERATIONS,
        setupBlock = {
            pressHome()
            startActivityAndWait()
            if (!device.hasObject(By.desc("benchmark-large-list"))) {
                device.ensureHome()
                device.requireObject("benchmark-list-route").click()
            }
            device.wait(Until.hasObject(By.desc("benchmark-large-list")), UI_TIMEOUT_MS)
        },
        measureBlock = {
            repeat(SCROLLS_PER_ITERATION) {
                flingUp()
            }
            settleAfterFling()
        },
    )

    /**
     * PHP changes a text and a progress bar every 8 ms for 5 s while the
     * list below keeps scrolling. The state changes produced per iteration
     * (the stream's own tick counter, not what a frame showed) go to
     * `phpStateStream-updates.json` next to the report; `streamNewStateFrames`
     * of `streamFrames` (StreamStateFramesMetric, both apps) say how many
     * frames showed a new one.
     */
    @Test
    fun phpStateStream() = stateStream("benchmark-stream-start", "phpStateStream")

    /**
     * The same stream without the 10,000-row list on screen (text and
     * progress bar only, the same swipes): the fixed cost of one update,
     * apart from the cost of a large tree (board #730).
     */
    @Test
    fun phpStateStreamBare() = stateStream("benchmark-stream-start-bare", "phpStateStreamBare")

    private fun stateStream(start: String, scenario: String) {
        assumeContractScenarios()
        val updates = mutableListOf<Int>()
        benchmarkRule.measureRepeated(
            packageName = BuildConfig.TARGET_PACKAGE,
            metrics = listOf(FrameTimingMetric(), PamUpdateStagesMetric(), StreamStateFramesMetric()),
            compilationMode = CompilationMode.Full(),
            iterations = INTERACTION_ITERATIONS,
            setupBlock = {
                pressHome()
                startActivityAndWait()
                if (!device.hasObject(By.desc("benchmark-stream-list"))) {
                    device.ensureHome()
                    device.requireObject("benchmark-stream-route").click()
                }
                device.requireObject("benchmark-stream-list")
                // The swipes below alternate, so the list wanders around
                // where it starts. From the top, a fling back up hit the edge
                // in 3 of 15 PAM Native iterations and 1 of 15 Compose ones:
                // the overscroll stretch draws the whole list into an
                // offscreen layer, and on the emulator every frame of it
                // waits 100-260 ms on the GL fence. Those frames were the
                // P99 of both apps (board #1307). Start far from the edge.
                repeat(STREAM_LIST_OFFSET_SWIPES) {
                    device.swipeUp()
                }
                // waitForIdle() returns while a Compose fling still runs.
                SystemClock.sleep(STREAM_FLING_SETTLE_MS)
                device.waitForIdle()
            },
            measureBlock = {
                // A screen that changes every 8 ms is never idle, and every
                // UiAutomator query waits for idle first (500 ms without
                // accessibility events, 10 s at most): the status would be
                // looked up only after the 5 s stream had already ended.
                withoutIdleWait {
                    device.requireObject(start).click()
                    // The stream starts with the click; finding the status
                    // took up to a few hundred ms on the emulator, and
                    // counting from there kept the swipes going after the
                    // stream had ended (board #1307).
                    val until = SystemClock.uptimeMillis() + STREAM_DURATION_MS
                    // Only shown while a stream runs (or before the first one):
                    // the previous iteration left "benchmark-stream-done".
                    device.requireObject("benchmark-stream-status")
                    var up = true
                    var swipeMs = 0L
                    // A swipe that would end after the stream is not started:
                    // in phpStateStreamBare the list comes back at its top
                    // when the stream ends, under that swipe.
                    while (SystemClock.uptimeMillis() + swipeMs < until) {
                        val began = SystemClock.uptimeMillis()
                        if (up) device.swipeUp() else device.swipeDown()
                        swipeMs = maxOf(swipeMs, SystemClock.uptimeMillis() - began)
                        up = !up
                    }
                    val done = device.requireObject("benchmark-stream-done", STREAM_DURATION_MS)
                    updates += DONE.find(done.text.orEmpty())?.groupValues?.get(1)?.toInt()
                        ?: error("Unexpected stream status: ${done.text}")
                }
            },
        )
        writeOutput("$scenario-updates.json", updates.joinToString(",", "{\"updates\":[", "]}"))
    }

    @Test
    fun listWithImages() {
        assumeContractScenarios()
        benchmarkRule.measureRepeated(
            packageName = BuildConfig.TARGET_PACKAGE,
            metrics = listOf(FrameTimingMetric(), ScrollFramesMetric("listWithImages")),
            compilationMode = CompilationMode.Full(),
            iterations = INTERACTION_ITERATIONS,
            setupBlock = {
                pressHome()
                startActivityAndWait()
                if (!device.hasObject(By.desc("benchmark-images-list"))) {
                    device.ensureHome()
                    device.requireObject("benchmark-images-route").click()
                }
                device.requireObject("benchmark-images-list")
            },
            measureBlock = {
                repeat(SCROLLS_PER_ITERATION) {
                    flingUp()
                }
                settleAfterFling()
            },
        )
    }

    /**
     * The keyboard opens over a 10,000-row list that resizes with it, 24
     * characters are typed one key event at a time, and the keyboard closes;
     * [KEYBOARD_ROUNDS] times per iteration.
     */
    @Test
    fun keyboardOpen() {
        assumeContractScenarios()
        benchmarkRule.measureRepeated(
            packageName = BuildConfig.TARGET_PACKAGE,
            metrics = listOf(FrameTimingMetric()),
            compilationMode = CompilationMode.Full(),
            iterations = INTERACTION_ITERATIONS,
            setupBlock = {
                pressHome()
                startActivityAndWait()
                if (!device.hasObject(By.desc("benchmark-keyboard-input"))) {
                    device.ensureHome()
                    device.requireObject("benchmark-keyboard-route").click()
                }
                device.requireObject("benchmark-keyboard-list")
            },
            measureBlock = {
                repeat(KEYBOARD_ROUNDS) {
                    device.requireObject("benchmark-keyboard-input").click()
                    device.wait(Until.hasObject(By.pkg(BuildConfig.TARGET_PACKAGE).focused(true)), UI_TIMEOUT_MS)
                    SystemClock.sleep(UI_SETTLE_MS)
                    device.executeShellCommand("input text $TYPED_TEXT")
                    device.pressBack()
                    SystemClock.sleep(UI_SETTLE_MS)
                }
                device.waitForIdle()
            },
        )
    }

    /**
     * 12 cards scale, fade and lift forever on the UI thread; the measure is
     * [ANIMATION_MS] of it, with nothing else on the screen moving.
     */
    @Test
    fun animation() {
        assumeContractScenarios()
        benchmarkRule.measureRepeated(
            packageName = BuildConfig.TARGET_PACKAGE,
            metrics = listOf(FrameTimingMetric()),
            compilationMode = CompilationMode.Full(),
            iterations = INTERACTION_ITERATIONS,
            setupBlock = {
                pressHome()
                startActivityAndWait()
                // The cards never stop moving: a UiAutomator query on that
                // screen would first wait for an idle that never comes.
                withoutIdleWait {
                    if (!device.hasObject(By.desc("benchmark-animation-running"))) {
                        device.ensureHome()
                        device.requireObject("benchmark-animation-route").click()
                    }
                    device.requireObject("benchmark-animation-running")
                }
            },
            measureBlock = {
                SystemClock.sleep(ANIMATION_MS)
            },
        )
    }

    /**
     * A chat receiving messages: PHP adds one message every 8 ms for 5 s
     * to an inverted list of keyed bubbles resting on the newest one, and
     * nothing scrolls by hand. The messages received per iteration go to
     * `chatStream-messages.json`; the newest one has to be on screen when
     * the stream ends (a list that stopped following its end fails here,
     * not only in its frame times).
     */
    @Test
    fun chatStream() {
        assumeContractScenarios()
        val received = mutableListOf<Int>()
        benchmarkRule.measureRepeated(
            packageName = BuildConfig.TARGET_PACKAGE,
            metrics = listOf(FrameTimingMetric(), PamUpdateStagesMetric()),
            compilationMode = CompilationMode.Full(),
            iterations = INTERACTION_ITERATIONS,
            setupBlock = {
                pressHome()
                startActivityAndWait()
                if (!device.hasObject(By.desc("benchmark-chat-list"))) {
                    device.ensureHome()
                    device.requireObject("benchmark-chat-route").click()
                }
                device.requireObject("benchmark-chat-list")
            },
            measureBlock = {
                // Never idle while messages arrive (see stateStream).
                withoutIdleWait {
                    device.requireObject("benchmark-chat-start").click()
                    device.requireObject("benchmark-chat-status")
                    val done = device.requireObject("benchmark-chat-done", STREAM_DURATION_MS + UI_TIMEOUT_MS)
                    val messages = CHAT_DONE.find(done.text.orEmpty())?.groupValues?.get(1)?.toInt()
                        ?: error("Unexpected chat status: ${done.text}")
                    received += messages
                    val newest = "#${CHAT_HISTORY + messages} "
                    requireNewestMessage(newest)
                }
            },
        )
        writeOutput("chatStream-messages.json", received.joinToString(",", "{\"messages\":[", "]}"))
    }

    /**
     * Memory of the launch screen 5 s after its first frame, untouched.
     *
     * With `pamIdleMemoryDetail=true` (and root for smaps: `adb root`, or
     * `su` on a userdebug image) every iteration also saves, at that instant,
     * `/proc/<pid>/status`, `/proc/<pid>/smaps` and `dumpsys meminfo -d` as
     * `idleMemory-<n>-<source>.txt`, and a last, unmeasured launch saves the
     * Java heap as `idleMemory-heap.hprof` (board #732,
     * `benchmarks/mobile/idle_memory.py` reads them).
     */
    @Test
    fun idleMemory() {
        assumeContractScenarios()
        val detail = InstrumentationRegistry.getArguments().getString("pamIdleMemoryDetail") == "true"
        var iteration = 0
        benchmarkRule.measureRepeated(
            packageName = BuildConfig.TARGET_PACKAGE,
            metrics = listOf(MemoryUsageMetric(MemoryUsageMetric.Mode.Last), PhpMemoryMetric()),
            compilationMode = CompilationMode.Full(),
            startupMode = StartupMode.COLD,
            iterations = INTERACTION_ITERATIONS,
            setupBlock = {
                pressHome()
                leaveOnLaunchScreen()
            },
            measureBlock = {
                startActivityAndWait()
                Thread.sleep(IDLE_AFTER_FIRST_FRAME_MS)
                if (detail) snapshotMemory("idleMemory-${iteration++}")
            },
        )
        if (detail) dumpIdleJavaHeap()
    }

    /**
     * CPU of the launch screen while it sits untouched (board #1076): a cold
     * start, [IDLE_CPU_SETTLE_MS] to settle, then [IDLE_CPU_WINDOW_MS] inside
     * the [IdleCpuMetric.WINDOW_SECTION] section, which [IdleCpuMetric] reads
     * the scheduler slices of the app's threads in. The settle time is longer
     * than `idleMemory`'s: AndroidX ProfileInstaller, in both apps, writes the
     * baseline profile once, 5 to 6 s after the first frame (4.7 and 5.5 s in
     * the CI traces of run 49673881173), which is start-up work, not idling.
     */
    @Test
    fun idleCpu() {
        assumeContractScenarios()
        benchmarkRule.measureRepeated(
            packageName = BuildConfig.TARGET_PACKAGE,
            metrics = listOf(IdleCpuMetric()),
            compilationMode = CompilationMode.Full(),
            startupMode = StartupMode.COLD,
            iterations = INTERACTION_ITERATIONS,
            setupBlock = {
                pressHome()
                leaveOnLaunchScreen()
            },
            measureBlock = {
                startActivityAndWait()
                Thread.sleep(IDLE_CPU_SETTLE_MS)
                Trace.beginSection(IdleCpuMetric.WINDOW_SECTION)
                try {
                    Thread.sleep(IDLE_CPU_WINDOW_MS)
                } finally {
                    Trace.endSection()
                }
            },
        )
    }

    /**
     * A cold start of the PAM app reopens the stack its Router persisted
     * (`Router::restoreState()`, on by default). After `listWithImages` that
     * was the image list: every idle launch of the full contract decoded its
     * 48 bitmaps, about 22.5 MiB of the 28.2 MiB "idle" gap, while the native app
     * always opens on its launch screen (board #732). Pop back to the launch
     * screen, leave it in the background and stop the process, so the
     * measured launch is cold and shows the screen it shows untouched.
     */
    private fun MacrobenchmarkScope.leaveOnLaunchScreen() {
        startActivityAndWait()
        var presses = 0
        while (!device.wait(Until.hasObject(By.desc(LAUNCH_SCREEN)), UI_SETTLE_MS)) {
            check(presses++ < MAX_BACK_PRESSES) { "The launch screen did not come back after $MAX_BACK_PRESSES back presses" }
            device.pressBack()
        }
        pressHome()
        device.waitForIdle()
        killProcess()
    }

    private fun snapshotMemory(prefix: String) {
        val device = UiDevice.getInstance(InstrumentationRegistry.getInstrumentation())
        val pid = device.executeShellCommand("pidof ${BuildConfig.TARGET_PACKAGE}").trim()
        require(pid.matches(Regex("""\d+"""))) { "${BuildConfig.TARGET_PACKAGE} is not running ($pid)" }
        // The kernel views first: dumpsys meminfo runs code in the app.
        writeOutput("$prefix-status.txt", device.executeShellCommand("cat /proc/$pid/status"))
        // Another app's smaps needs root: adb root, or su on a userdebug image.
        val smaps = shellBytes("cat /proc/$pid/smaps").takeIf { it.isNotEmpty() }
            ?: shellBytes("su 0 cat /proc/$pid/smaps")
        writeOutput("$prefix-smaps.txt", smaps)
        writeOutput("$prefix-meminfo.txt", device.executeShellCommand("dumpsys meminfo -d $pid"))
    }

    /**
     * A heap dump allocates and collects in the app: take it from a separate
     * cold launch, 5 s idle, after the measured iterations.
     */
    private fun dumpIdleJavaHeap() {
        val device = UiDevice.getInstance(InstrumentationRegistry.getInstrumentation())
        val target = BuildConfig.TARGET_PACKAGE
        val activity = device.executeShellCommand(
            "cmd package resolve-activity --brief -c android.intent.category.LAUNCHER $target",
        ).trim().lines().last()
        device.executeShellCommand("am force-stop $target")
        device.executeShellCommand("am start -W -n $activity")
        Thread.sleep(IDLE_AFTER_FIRST_FRAME_MS)
        val file = "/data/local/tmp/pam-idle-memory.hprof"
        // -g: collect first, so the dump holds what the idle screen keeps alive.
        device.executeShellCommand("am dumpheap -g $target $file")
        writeOutput("idleMemory-heap.hprof", shellBytes("cat $file"))
        device.executeShellCommand("rm $file")
    }

    private fun shellBytes(command: String): ByteArray =
        InstrumentationRegistry.getInstrumentation().uiAutomation.executeShellCommand(command)
            .let { ParcelFileDescriptor.AutoCloseInputStream(it) }
            .use { it.readBytes() }

    /**
     * The phase 0 scenarios of #702 run only when the instrumentation gets
     * `pamContractScenarios=all` (`scripts/ci-native-baseline-benchmark.sh`).
     * `pam mobile benchmark` and the renderer job of ci.yml keep the three
     * original scenarios and their run time.
     */
    private fun assumeContractScenarios() {
        assumeTrue(
            "pamContractScenarios=all runs the full contract",
            InstrumentationRegistry.getArguments().getString("pamContractScenarios") == "all",
        )
    }

    /**
     * The newest bubble on screen, by its text or (when the renderer exposes
     * the row's text as its description) by its description. When it is
     * missing, the failure names what the chat list does expose and the
     * window hierarchy goes to `chatStream-hierarchy.xml`.
     */
    private fun MacrobenchmarkScope.requireNewestMessage(newest: String) {
        val found = device.wait(Until.findObject(By.textStartsWith(newest)), UI_TIMEOUT_MS)
            ?: device.findObject(By.descStartsWith(newest))
        if (found != null) return
        val list = device.findObject(By.desc("benchmark-chat-list"))
        val nodes = mutableListOf<UiObject2>()
        fun collect(node: UiObject2) {
            nodes += node
            node.children.forEach(::collect)
        }
        list?.children?.forEach(::collect)
        val shown = nodes
            .mapNotNull { node ->
                val text = node.text?.take(24)
                val desc = node.contentDescription?.take(24)
                if (text == null && desc == null) null else "${node.className?.substringAfterLast('.')}(text=$text, desc=$desc)"
            }
            .take(12)
        java.io.ByteArrayOutputStream().use { dump ->
            device.dumpWindowHierarchy(dump)
            writeOutput("chatStream-hierarchy.xml", dump.toByteArray())
        }
        error(
            "The newest message ($newest…) is not on screen after the stream; " +
                "list ${if (list == null) "missing" else "scrollable=${list.isScrollable}"}, shown: $shown",
        )
    }

    private fun writeOutput(name: String, json: String) = writeOutput(name, json.toByteArray())

    private fun writeOutput(name: String, bytes: ByteArray) {
        val directory = InstrumentationRegistry.getArguments().getString("additionalTestOutputDir")
            ?: return
        File(directory, name).writeBytes(bytes)
    }

    private fun UiDevice.requireObject(description: String, timeout: Long = UI_TIMEOUT_MS) =
        wait(Until.findObject(By.desc(description)), timeout)
            ?: error("Benchmark target $description was not found")

    private fun UiDevice.ensureHome() {
        if (hasObject(By.desc("benchmark-counter"))) return

        wait(Until.findObject(By.desc("Open the technical lab")), UI_TIMEOUT_MS)?.let {
            it.click()
            requireObject("benchmark-counter")
            return
        }

        pressBack()
        requireObject("benchmark-counter")
    }

    /**
     * A swipe up the middle of the screen whose events carry times on a
     * fixed grid ([FLING_STEPS] moves, [FLING_STEP_MS] apart) and are
     * injected without waiting for the app. `UiDevice.swipe()` injects each
     * event synchronously and stamps it when it goes out, so its spacing
     * followed the app under test: 26-79 ms on the emulator instead of 5 ms.
     * Both VelocityTrackers drop samples more than 40 ms apart, so whether
     * the last swipe flung depended on how slow the app's frames were (the
     * Compose app flung in 3 of 10 iterations, PAM Native in 9 of 10). With
     * the same times, both apps compute the same velocity (board #1304).
     */
    private fun MacrobenchmarkScope.flingUp() {
        val automation = InstrumentationRegistry.getInstrumentation()
            .getUiAutomation(Configurator.getInstance().uiAutomationFlags)
        val x = device.displayWidth / 2f
        val fromY = device.displayHeight * 3 / 4f
        val toY = device.displayHeight / 4f
        val downAt = SystemClock.uptimeMillis()
        fun inject(action: Int, step: Int) {
            val at = downAt + step * FLING_STEP_MS
            val wait = at - SystemClock.uptimeMillis()
            if (wait > 0) SystemClock.sleep(wait)
            val y = fromY + (toY - fromY) * step / FLING_STEPS
            val event = MotionEvent.obtain(downAt, at, action, x, y, 0)
            event.source = InputDevice.SOURCE_TOUCHSCREEN
            try {
                check(automation.injectInputEvent(event, false)) {
                    "Injecting ${MotionEvent.actionToString(action)} failed"
                }
            } finally {
                event.recycle()
            }
        }
        inject(MotionEvent.ACTION_DOWN, 0)
        for (step in 1..FLING_STEPS) inject(MotionEvent.ACTION_MOVE, step)
        // Same time and place as the last move: no gap for a tracker to read
        // as the finger stopping.
        inject(MotionEvent.ACTION_UP, FLING_STEPS)
    }

    /**
     * Keeps the fling after the last swipe inside the trace on both apps.
     * `waitForIdle()` alone returns once accessibility events stop: a
     * RecyclerView keeps sending TYPE_VIEW_SCROLLED until its fling ends and
     * Compose does not, so the trace held PAM's whole fling (~30-45 frames)
     * and 1-7 frames of the Compose one (board #1304).
     */
    private fun MacrobenchmarkScope.settleAfterFling() {
        SystemClock.sleep(FLING_SETTLE_MS)
        device.waitForIdle()
    }

    private inline fun <T> withoutIdleWait(block: () -> T): T {
        val configurator = Configurator.getInstance()
        val previous = configurator.getWaitForIdleTimeout()
        configurator.setWaitForIdleTimeout(0)
        try {
            return block()
        } finally {
            configurator.setWaitForIdleTimeout(previous)
        }
    }

    private fun UiDevice.swipeUp() {
        swipe(
            displayWidth / 2,
            displayHeight * 3 / 4,
            displayWidth / 2,
            displayHeight / 4,
            SWIPE_STEPS,
        )
    }

    private fun UiDevice.swipeDown() {
        swipe(
            displayWidth / 2,
            displayHeight / 4,
            displayWidth / 2,
            displayHeight * 3 / 4,
            SWIPE_STEPS,
        )
    }

    private companion object {
        const val STARTUP_ITERATIONS = 10
        const val INTERACTION_ITERATIONS = 5
        const val PATCHES_PER_ITERATION = 30
        const val SCROLLS_PER_ITERATION = 6
        const val SWIPE_STEPS = 12
        const val UI_TIMEOUT_MS = 5_000L
        const val STREAM_DURATION_MS = 5_000L

        /** Swipes that take the stream's list away from its top (board #1307). */
        const val STREAM_LIST_OFFSET_SWIPES = 6

        /** Longer than the fling after a [SWIPE_STEPS] swipe on either app. */
        const val STREAM_FLING_SETTLE_MS = 3_000L
        const val IDLE_AFTER_FIRST_FRAME_MS = 5_000L
        const val IDLE_CPU_SETTLE_MS = 8_000L
        const val IDLE_CPU_WINDOW_MS = 10_000L
        const val UI_SETTLE_MS = 1_000L
        /** Longer than the fling after a [flingUp] on either app. */
        const val FLING_SETTLE_MS = 3_000L

        /**
         * The pace a 12-step `UiDevice.swipe()` had on the emulator when the
         * app kept up (33-34 ms per event), below the trackers' 40 ms cut.
         * At 16 ms both apps ran every drag frame at the emulator's GL limit
         * and the scenario no longer told them apart (board #1304).
         */
        const val FLING_STEPS = SWIPE_STEPS
        const val FLING_STEP_MS = 33L
        const val MAX_BACK_PRESSES = 4
        const val KEYBOARD_ROUNDS = 3
        const val TYPED_TEXT = "pamnativekeyboardbench24"
        const val ANIMATION_MS = 5_000L
        const val LAUNCH_SCREEN = "Open the technical lab"
        val DONE = Regex("""Done: (\d+) updates""")
        val CHAT_DONE = Regex("""Done: (\d+) messages""")

        /** contract.json chatStream.items: messages the chat opens with. */
        const val CHAT_HISTORY = 40
    }
}
