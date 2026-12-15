package dev.pam.nativeapp.benchmark

import android.os.SystemClock
import androidx.benchmark.macro.CompilationMode
import androidx.benchmark.macro.ExperimentalMetricApi
import androidx.benchmark.macro.FrameTimingMetric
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
        compilationMode = CompilationMode.None(),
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
            compilationMode = CompilationMode.None(),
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
        metrics = listOf(FrameTimingMetric()),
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
                device.swipeUp()
            }
            device.waitForIdle()
        },
    )

    /**
     * PHP changes a text and a progress bar every 8 ms for 5 s while the
     * list below keeps scrolling. The state changes produced per iteration
     * (the stream's own tick counter, not what a frame showed) go to
     * `phpStateStream-updates.json` next to the report; `frameCount` and
     * `PamNative.mountCount` say how many of them reached the screen.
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
            metrics = listOf(FrameTimingMetric(), PamUpdateStagesMetric()),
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
            },
            measureBlock = {
                // A screen that changes every 8 ms is never idle, and every
                // UiAutomator query waits for idle first (500 ms without
                // accessibility events, 10 s at most): the status would be
                // looked up only after the 5 s stream had already ended.
                withoutIdleWait {
                    device.requireObject(start).click()
                    // Only shown while a stream runs (or before the first one):
                    // the previous iteration left "benchmark-stream-done".
                    device.requireObject("benchmark-stream-status")
                    val until = SystemClock.uptimeMillis() + STREAM_DURATION_MS
                    var up = true
                    while (SystemClock.uptimeMillis() < until) {
                        if (up) device.swipeUp() else device.swipeDown()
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
            metrics = listOf(FrameTimingMetric()),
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
                    device.swipeUp()
                }
                device.waitForIdle()
            },
        )
    }

    /** Memory of the launch screen 5 s after its first frame, untouched. */
    @Test
    fun idleMemory() {
        assumeContractScenarios()
        benchmarkRule.measureRepeated(
            packageName = BuildConfig.TARGET_PACKAGE,
            metrics = listOf(MemoryUsageMetric(MemoryUsageMetric.Mode.Last)),
            compilationMode = CompilationMode.Full(),
            startupMode = StartupMode.COLD,
            iterations = INTERACTION_ITERATIONS,
            setupBlock = { pressHome() },
            measureBlock = {
                startActivityAndWait()
                Thread.sleep(IDLE_AFTER_FIRST_FRAME_MS)
            },
        )
    }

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

    private fun writeOutput(name: String, json: String) {
        val directory = InstrumentationRegistry.getArguments().getString("additionalTestOutputDir")
            ?: return
        File(directory, name).writeText(json)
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
        const val IDLE_AFTER_FIRST_FRAME_MS = 5_000L
        val DONE = Regex("""Done: (\d+) updates""")
    }
}
