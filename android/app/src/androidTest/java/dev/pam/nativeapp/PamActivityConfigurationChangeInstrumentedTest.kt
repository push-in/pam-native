package dev.pam.nativeapp

import android.accessibilityservice.AccessibilityService
import android.app.Activity
import android.app.Application
import android.app.LocaleManager
import android.app.UiAutomation
import android.content.ComponentName
import android.content.Intent
import android.content.pm.ActivityInfo
import android.content.pm.PackageManager
import android.content.res.Configuration
import android.os.Build
import android.os.Bundle
import android.os.LocaleList
import android.os.SystemClock
import android.view.Surface
import android.view.View
import android.view.ViewGroup
import android.widget.TextView
import androidx.lifecycle.Lifecycle
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith

/**
 * Font scale and locale changes are declared `configChanges`: the same
 * PamActivity (and so the same module registry and plugin state) applies them
 * in place, and a running app rebuilds its views with re-measured text.
 *
 * So are the changes of Google Play's large-screen quality bar (Tier 3 of the
 * adaptive app quality guidelines, required from April 2027): a rotation, and
 * a phone that becomes a tablet-sized display. The Activity stays, and its
 * views cover the whole window, with no letterbox or size compatibility mode.
 */
@RunWith(AndroidJUnit4::class)
class PamActivityConfigurationChangeInstrumentedTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()
    private val context = instrumentation.targetContext
    private val app = context.applicationContext as Application
    private val created = mutableListOf<PamActivity>()
    private var activity: PamActivity? = null
    private var originalFontScale: String? = null
    private var rotated = false
    private var displayChanged = false
    private var deviceStateChanged = false
    private var naturalConfiguration: Configuration? = null
    private var adjacentActivity: Activity? = null
    private var splitScreenEntered = false
    private var originalFoldBehavior: String? = null
    private var originalDeviceState: Int? = null
    private val callbacks = object : Application.ActivityLifecycleCallbacks {
        override fun onActivityCreated(activity: Activity, state: Bundle?) {
            if (activity is PamActivity) synchronized(created) { created += activity }
        }
        override fun onActivityStarted(activity: Activity) = Unit
        override fun onActivityResumed(activity: Activity) = Unit
        override fun onActivityPaused(activity: Activity) = Unit
        override fun onActivityStopped(activity: Activity) = Unit
        override fun onActivitySaveInstanceState(activity: Activity, state: Bundle) = Unit
        override fun onActivityDestroyed(activity: Activity) = Unit
    }

    @Before
    fun launch() {
        // A fold can leave the emulator asleep or locked: start every test on screen.
        DeviceScreen.wakeAndUnlock(instrumentation)
        app.registerActivityLifecycleCallbacks(callbacks)
        activity = instrumentation.startActivitySync(
            Intent(context, PamActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        ) as PamActivity
        // A bundled app draws its first frame; without one only the
        // Activity contract (no recreation) is checked.
        waitFor(10_000) { activity!!.firstFrameUptimeMillis > 0 }
        instrumentation.waitForIdleSync()
        naturalConfiguration = onMain { Configuration(activity!!.resources.configuration) }
    }

    @After
    fun tearDown() {
        if (rotated) {
            instrumentation.uiAutomation.setRotation(UiAutomation.ROTATION_FREEZE_0)
            instrumentation.uiAutomation.setRotation(UiAutomation.ROTATION_UNFREEZE)
        }
        if (displayChanged) {
            shell("wm density reset")
            shell("wm size reset")
        }
        if (deviceStateChanged) {
            shell("cmd device_state state reset")
            // The next test needs the device unfolded again, awake and unlocked.
            originalDeviceState?.let { original -> waitUntil { currentDeviceState() == original } }
            DeviceScreen.wakeAndUnlock(instrumentation)
        }
        originalFoldBehavior?.let { original ->
            shell(
                if (original == "null" || original.isBlank()) {
                    "settings delete system $FOLD_BEHAVIOR_SETTING"
                } else {
                    "settings put system $FOLD_BEHAVIOR_SETTING $original"
                },
            )
        }
        adjacentActivity?.let { adjacent -> instrumentation.runOnMainSync { if (!adjacent.isFinishing) adjacent.finishAndRemoveTask() } }
        activity?.let { launched ->
            // Later classes need a fullscreen task: leave split screen, or at
            // least go home, which ends the split on Android 12 and later.
            if (!waitFor(5_000) { !launched.isInMultiWindowMode }) {
                instrumentation.uiAutomation.performGlobalAction(AccessibilityService.GLOBAL_ACTION_TOGGLE_SPLIT_SCREEN)
                if (!waitFor(5_000) { !launched.isInMultiWindowMode }) {
                    instrumentation.uiAutomation.performGlobalAction(AccessibilityService.GLOBAL_ACTION_HOME)
                }
            }
        }
        if (rotated || displayChanged || deviceStateChanged) {
            // The next test finds the phone it expects.
            val natural = naturalConfiguration!!
            waitFor {
                val now = activity!!.resources.configuration
                now.orientation == natural.orientation &&
                    now.smallestScreenWidthDp == natural.smallestScreenWidthDp &&
                    now.densityDpi == natural.densityDpi
            }
            instrumentation.waitForIdleSync()
        }
        originalFontScale?.let { original ->
            shell(if (original == "null" || original.isBlank()) "settings delete system font_scale" else "settings put system font_scale $original")
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            context.getSystemService(LocaleManager::class.java).applicationLocales = LocaleList.getEmptyLocaleList()
        }
        activity?.let { launched -> instrumentation.runOnMainSync { launched.finish() } }
        app.unregisterActivityLifecycleCallbacks(callbacks)
        if (splitScreenEntered) assertANewTaskTakesTheFocus()
    }

    @Test
    fun fontScaleChangeKeepsTheActivityAndRemeasuresText() {
        val first = activity!!
        val running = first.firstFrameUptimeMillis > 0
        val before = textSizes(first)
        val remountsBefore = onMain { first.configurationRemounts }
        originalFontScale = shell("settings get system font_scale").trim()
        val target = if (first.resources.configuration.fontScale >= 1.3f) 1f else 1.3f
        shell("settings put system font_scale $target")

        val scaled = waitFor { first.resources.configuration.fontScale == target }
        assertTrue(
            if (scaled) "" else "font scale $target never reached the Activity: ${DeviceScreen.describe(instrumentation, first)}",
            scaled,
        )
        instrumentation.waitForIdleSync()
        assertNotRecreated(first)
        if (!running) return
        assertTrue("font scale change must remount the surface", waitFor { first.configurationRemounts > remountsBefore })
        val grew = target > 1f
        assertTrue(
            "text must be laid out again at font scale $target (before $before)",
            waitFor {
                val after = textSizes(first)
                before.any { (text, size) ->
                    after[text]?.let { if (grew) it > size else it < size } == true
                }
            },
        )
        assertEquals(ErrorOverlay.State.HIDDEN, onMain { first.errors.state })
    }

    @Test
    fun localeAndLayoutDirectionChangeKeepTheActivity() {
        assumeTrue("per-app locales need Android 13", Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU)
        val first = activity!!
        val running = first.firstFrameUptimeMillis > 0
        val remountsBefore = onMain { first.configurationRemounts }
        context.getSystemService(LocaleManager::class.java).applicationLocales = LocaleList.forLanguageTags("ar")

        val localized = waitFor { first.resources.configuration.locales[0].language == "ar" }
        assertTrue(
            if (localized) "" else "the ar locale never reached the Activity: ${DeviceScreen.describe(instrumentation, first)}",
            localized,
        )
        assertTrue(
            "the window must resolve RTL in place",
            waitFor { first.window.decorView.layoutDirection == View.LAYOUT_DIRECTION_RTL },
        )
        instrumentation.waitForIdleSync()
        assertNotRecreated(first)
        if (!running) return
        assertTrue("a locale change must remount the surface", waitFor { first.configurationRemounts > remountsBefore })
        assertEquals(ErrorOverlay.State.HIDDEN, onMain { first.errors.state })
    }

    @Test
    fun rotationKeepsTheActivityAndFillsTheWindow() {
        val first = activity!!
        val running = first.firstFrameUptimeMillis > 0
        rotate(first)
        assertNotRecreated(first)
        assertFillsTheWindow(first)
        if (!running) return
        assertEquals(ErrorOverlay.State.HIDDEN, onMain { first.errors.state })
    }

    @Test
    fun aTabletSizedDisplayKeepsTheActivityAndFillsTheWindow() {
        // A 10-inch tablet's display on the phone: screenSize,
        // smallestScreenSize, screenLayout and density change at once, and
        // the density change remounts the surface.
        val first = activity!!
        val running = first.firstFrameUptimeMillis > 0
        val remountsBefore = onMain { first.configurationRemounts }
        becomeATablet(first)
        assertNotRecreated(first)
        assertFillsTheWindow(first)
        if (!running) return
        assertTrue("a density change must remount the surface", waitFor { first.configurationRemounts > remountsBefore })
        assertEquals(ErrorOverlay.State.HIDDEN, onMain { first.errors.state })
    }

    @Test
    fun aRotationThenATabletDisplayKeepTheActivityAndFillTheWindow() {
        // Tier 3 also asks for combinations: one change applied over another.
        val first = activity!!
        val running = first.firstFrameUptimeMillis > 0
        rotate(first)
        assertFillsTheWindow(first)
        becomeATablet(first)
        assertNotRecreated(first)
        assertFillsTheWindow(first)
        if (!running) return
        assertEquals(ErrorOverlay.State.HIDDEN, onMain { first.errors.state })
    }

    @Test
    fun foldingAndUnfoldingKeepTheActivityAndFillTheWindow() {
        // A foldable's states (`cmd device_state`, Android 12+): the folded
        // outer screen and the unfolded inner one differ in size, and may
        // differ in density, which remounts the surface.
        val states = deviceStates()
        val folded = states["CLOSED"] ?: states["FOLDED"]
        val unfolded = states["OPENED"] ?: states["UNFOLDED"]
        assumeTrue("not a foldable: device states $states", folded != null && unfolded != null)
        val first = activity!!
        val running = first.firstFrameUptimeMillis > 0
        // Android 15+ may lock the outer screen or sleep on a fold
        // ("Continue using apps on fold"): the test needs the app on screen.
        originalFoldBehavior = shell("settings get system $FOLD_BEHAVIOR_SETTING").trim()
        shell("settings put system $FOLD_BEHAVIOR_SETTING $STAY_AWAKE_ON_FOLD")
        deviceStateChanged = true
        originalDeviceState = currentDeviceState()
        // Each step must change the screen: start from the state the device is not in.
        val steps = if (originalDeviceState == folded) {
            listOf("unfolded" to unfolded!!, "folded" to folded)
        } else {
            listOf("folded" to folded!!, "unfolded" to unfolded!!)
        }
        for ((name, state) in steps) {
            val before = onMain { Configuration(first.resources.configuration) }
            shell("cmd device_state state $state")
            // "Continue using apps on fold" may still sleep or lock the screen,
            // and the lock screen can show after a first check found none:
            // keep dismissing it while the Activity waits behind it, stopped.
            DeviceScreen.wakeAndUnlock(instrumentation)
            val changed = waitUntil {
                DeviceScreen.unlockIfNeeded(instrumentation)
                onMain {
                    val now = first.resources.configuration
                    now.screenWidthDp != before.screenWidthDp || now.screenHeightDp != before.screenHeightDp
                }
            }
            assertTrue(
                "the $name screen never reached the Activity: ${onMain { describeWindow(first) }}; " +
                    DeviceScreen.describe(instrumentation, first),
                changed,
            )
            instrumentation.waitForIdleSync()
            assertNotRecreated(first)
            assertFillsTheWindow(first)
        }
        if (!running) return
        assertEquals(ErrorOverlay.State.HIDDEN, onMain { first.errors.state })
    }

    @Test
    fun splitScreenKeepsTheActivityResumedAndFillingItsWindow() {
        assumeTrue("split screen needs Android 7", Build.VERSION.SDK_INT >= Build.VERSION_CODES.N)
        val first = activity!!
        val running = first.firstFrameUptimeMillis > 0
        splitScreenEntered = true
        val adjacent = enterSplitScreen(first)
        assumeTrue(
            "this image does not enter split screen without a user: ${onMain { describeWindow(first) }}",
            waitFor(5_000) { first.isInMultiWindowMode },
        )
        // A failure while split must still end the split: a window left split
        // and focused next to the test task fails every later test that needs
        // the window focus (push-in/pam-team#1103).
        var failure: Throwable? = null
        try {
            instrumentation.waitForIdleSync()
            assertNotRecreated(first)
            assertFillsItsWindow(first)
            throw AssertionError("forced failure while split (push-in/pam-team#1103 proof, never merged)")
            @Suppress("UNREACHABLE_CODE")
            if (adjacent != null) {
                // Multi-resume (Android 10+): the other window has the focus and
                // PamActivity stays resumed, so PHP and its media keep running.
                assertTrue("the adjacent window never took the focus", waitFor { adjacent.hasWindowFocus() })
                SystemClock.sleep(500)
                assertEquals(
                    "PamActivity must stay resumed next to the focused window",
                    Lifecycle.State.RESUMED,
                    onMain { first.lifecycle.currentState },
                )
            }
        } catch (thrown: Throwable) {
            failure = thrown
            throw thrown
        } finally {
            val notLeft = runCatching {
                leaveSplitScreen(adjacent)
                assertTrue(
                    "the Activity never left split screen: ${onMain { describeWindow(first) }}",
                    waitFor { !first.isInMultiWindowMode },
                )
            }.exceptionOrNull()
            if (notLeft != null) failure?.addSuppressed(notLeft) ?: throw notLeft
        }
        instrumentation.waitForIdleSync()
        assertNotRecreated(first)
        assertFillsTheWindow(first)
        if (!running) return
        assertEquals(ErrorOverlay.State.HIDDEN, onMain { first.errors.state })
    }

    @Test
    fun theInstalledManifestHandlesEveryLargeScreenAndKeyboardChangeInPlace() {
        // Tier 3 also asks that a switch between a physical and a virtual
        // keyboard does not relaunch the app. No shell command plugs a
        // keyboard into the emulator, so this checks what the platform acts
        // on: the merged manifest of the installed app. A change it declares
        // reaches onConfigurationChanged instead of recreating the Activity.
        val component = ComponentName(context, PamActivity::class.java)
        val declared = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            context.packageManager.getActivityInfo(component, PackageManager.ComponentInfoFlags.of(0)).configChanges
        } else {
            @Suppress("DEPRECATION")
            context.packageManager.getActivityInfo(component, 0).configChanges
        }
        val required = mapOf(
            "orientation" to ActivityInfo.CONFIG_ORIENTATION,
            "screenSize" to ActivityInfo.CONFIG_SCREEN_SIZE,
            "smallestScreenSize" to ActivityInfo.CONFIG_SMALLEST_SCREEN_SIZE,
            "screenLayout" to ActivityInfo.CONFIG_SCREEN_LAYOUT,
            "density" to ActivityInfo.CONFIG_DENSITY,
            "keyboard" to ActivityInfo.CONFIG_KEYBOARD,
            "keyboardHidden" to ActivityInfo.CONFIG_KEYBOARD_HIDDEN,
            "navigation" to ActivityInfo.CONFIG_NAVIGATION,
        )
        val missing = required.filterValues { declared and it == 0 }.keys
        assertTrue("PamActivity must declare $missing in android:configChanges", missing.isEmpty())
    }

    /** Turns the display a quarter turn (portrait to landscape, or back). */
    private fun rotate(activity: PamActivity) {
        val before = onMain { activity.resources.configuration.orientation }
        rotated = true
        instrumentation.uiAutomation.setRotation(quarterTurnFrom(onMain { displayRotation(activity) }))
        val turned = waitFor { activity.resources.configuration.orientation != before }
        assertTrue(
            if (turned) "" else "the rotation never reached the Activity (orientation $before): ${DeviceScreen.describe(instrumentation, activity)}",
            turned,
        )
        instrumentation.waitForIdleSync()
    }

    /**
     * A quarter turn from the display's rotation, not from the orientation:
     * rotation 0 is portrait on a phone but landscape on a tablet.
     */
    private fun quarterTurnFrom(rotation: Int): Int = when (rotation) {
        Surface.ROTATION_0, Surface.ROTATION_180 -> UiAutomation.ROTATION_FREEZE_90
        else -> UiAutomation.ROTATION_FREEZE_0
    }

    @Suppress("DEPRECATION")
    private fun displayRotation(activity: PamActivity): Int = activity.windowManager.defaultDisplay.rotation

    /** Gives the display a 10-inch tablet's size and density. */
    private fun becomeATablet(activity: PamActivity) {
        displayChanged = true
        shell("wm size $TABLET_SIZE")
        shell("wm density $TABLET_DENSITY")
        // Both changes: the size alone can already be sw600dp+ (a 420 dpi
        // Pixel Fold at 1600 px wide is sw609dp) before the density lands.
        val reached = waitFor {
            val configuration = activity.resources.configuration
            configuration.densityDpi == TABLET_DENSITY && configuration.smallestScreenWidthDp >= TABLET_SMALLEST_WIDTH_DP
        }
        assertTrue("the tablet display never reached the Activity: ${onMain { describeWindow(activity) }}", reached)
        instrumentation.waitForIdleSync()
    }

    /**
     * Android 12L and later: a window launched adjacent from a full-screen
     * app splits the screen with it, and that window takes the focus
     * (returned). Before 12L, launch adjacent needs a split screen already,
     * so the accessibility action splits it (null: no adjacent window).
     */
    private fun enterSplitScreen(first: PamActivity): Activity? {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.S_V2) {
            instrumentation.uiAutomation.performGlobalAction(AccessibilityService.GLOBAL_ACTION_TOGGLE_SPLIT_SCREEN)
            return null
        }
        val monitor = instrumentation.addMonitor(CapabilityTestActivity::class.java.name, null, false)
        try {
            instrumentation.runOnMainSync {
                first.startActivity(
                    Intent(first, CapabilityTestActivity::class.java).addFlags(
                        Intent.FLAG_ACTIVITY_LAUNCH_ADJACENT or Intent.FLAG_ACTIVITY_NEW_TASK or
                            Intent.FLAG_ACTIVITY_MULTIPLE_TASK,
                    ),
                )
            }
            return requireNotNull(instrumentation.waitForMonitorWithTimeout(monitor, 10_000)) {
                "the adjacent activity never started"
            }.also { adjacentActivity = it }
        } finally {
            instrumentation.removeMonitor(monitor)
        }
    }

    /**
     * The classes after this one start an Activity in a new task and require
     * its window focus (PamGestureAnimationInstrumentedTest and 20 others). On
     * attempt 3 of run 51381546298, after this test failed in split screen, 57
     * later tests failed with "Test activity never gained window focus" and
     * the job ran out of time (push-in/pam-team#1103). So after split screen
     * a probe Activity in a new task must take the focus. Otherwise system
     * dialogs are closed and the device goes home once; if the probe still
     * gets no focus, this test fails and names the window that holds it.
     */
    private fun assertANewTaskTakesTheFocus() {
        var focusHolder = ""
        for (attempt in 1..2) {
            val probe = instrumentation.startActivitySync(
                Intent(context, CapabilityTestActivity::class.java)
                    .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_MULTIPLE_TASK),
            )
            val focused = try {
                waitFor(10_000) { probe.hasWindowFocus() }.also { focused ->
                    if (!focused) focusHolder = focusedWindows()
                }
            } finally {
                instrumentation.runOnMainSync { probe.finishAndRemoveTask() }
            }
            if (focused) return
            if (attempt == 1) {
                shell("am broadcast -a android.intent.action.CLOSE_SYSTEM_DIALOGS")
                instrumentation.uiAutomation.performGlobalAction(AccessibilityService.GLOBAL_ACTION_HOME)
                DeviceScreen.wakeAndUnlock(instrumentation)
                instrumentation.waitForIdleSync()
            }
        }
        throw AssertionError(
            "after split screen, a new task never took the window focus, even after closing system dialogs " +
                "and going home; later tests need it. Window manager: $focusHolder",
        )
    }

    /** The focused window and app as the window manager reports them, for a failure message. */
    private fun focusedWindows(): String =
        shell("dumpsys window")
            .lineSequence()
            .map(String::trim)
            .filter { it.startsWith("mCurrentFocus=") || it.startsWith("mFocusedApp=") }
            .distinct()
            .joinToString("; ")
            .ifEmpty { "no focus lines in dumpsys window" }

    /** Closing the adjacent window ends the split; without one, the accessibility action does. */
    private fun leaveSplitScreen(adjacent: Activity?) {
        if (adjacent == null) {
            instrumentation.uiAutomation.performGlobalAction(AccessibilityService.GLOBAL_ACTION_TOGGLE_SPLIT_SCREEN)
        } else {
            instrumentation.runOnMainSync { adjacent.finishAndRemoveTask() }
        }
    }

    /** Device state names to identifiers, from `cmd device_state print-states`; empty before Android 12. */
    private fun deviceStates(): Map<String, Int> {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.S) return emptyMap()
        return Regex("""identifier=(\d+), name='([A-Z_]+)'""")
            .findAll(shell("cmd device_state print-states"))
            .associate { match -> match.groupValues[2] to match.groupValues[1].toInt() }
    }

    /** The identifier `cmd device_state print-state` reports, or null. */
    private fun currentDeviceState(): Int? =
        Regex("""identifier=(\d+)""").find(shell("cmd device_state print-state"))?.groupValues?.get(1)?.toInt()

    /** In split screen: the root view covers its window, a part of the display. */
    private fun assertFillsItsWindow(activity: PamActivity) {
        val filled = waitFor {
            val decor = activity.window.decorView
            val root = activity.rootHost
            root.isLaidOut && root.width == decor.width && root.height == decor.height &&
                (
                    Build.VERSION.SDK_INT < Build.VERSION_CODES.R ||
                        activity.windowManager.currentWindowMetrics.bounds.let { it.width() == decor.width && it.height() == decor.height }
                    )
        }
        assertTrue("the Activity must fill its split-screen window: ${onMain { describeWindow(activity) }}", filled)
    }

    /**
     * Tier 3, "full screen": the root view covers the window, and the window
     * is as large as the display allows (Android 11+), so the system neither
     * letterboxed the Activity nor scaled it in a size compatibility mode.
     */
    private fun assertFillsTheWindow(activity: PamActivity) {
        val filled = waitFor { fillsTheWindow(activity) }
        assertTrue("the Activity must fill its window: ${onMain { describeWindow(activity) }}", filled)
    }

    /** Main thread. */
    private fun fillsTheWindow(activity: PamActivity): Boolean {
        val decor = activity.window.decorView
        val root = activity.rootHost
        if (!root.isLaidOut || root.width != decor.width || root.height != decor.height) return false
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.R) return true
        val current = activity.windowManager.currentWindowMetrics.bounds
        val maximum = activity.windowManager.maximumWindowMetrics.bounds
        return !activity.isInMultiWindowMode && current == maximum
    }

    /** Main thread. */
    private fun describeWindow(activity: PamActivity): String {
        val configuration = activity.resources.configuration
        val decor = activity.window.decorView
        val root = activity.rootHost
        val metrics = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            " window ${activity.windowManager.currentWindowMetrics.bounds}" +
                " max ${activity.windowManager.maximumWindowMetrics.bounds}"
        } else {
            ""
        }
        return "${configuration.screenWidthDp}x${configuration.screenHeightDp}dp" +
            " sw${configuration.smallestScreenWidthDp}dp ${configuration.densityDpi}dpi" +
            " orientation ${configuration.orientation} multiWindow ${activity.isInMultiWindowMode}" +
            " decor ${decor.width}x${decor.height} root ${root.width}x${root.height}$metrics"
    }

    private fun assertNotRecreated(first: PamActivity) {
        // Give a (wrong) relaunch time to show up before asserting it did not.
        SystemClock.sleep(500)
        instrumentation.waitForIdleSync()
        assertFalse("the Activity must not be destroyed", first.isDestroyed)
        assertEquals("the Activity must not be recreated", listOf(first), synchronized(created) { created.toList() })
    }

    private fun textSizes(activity: PamActivity): Map<String, Float> = onMain {
        val sizes = LinkedHashMap<String, Float>()
        fun visit(view: View) {
            when (view) {
                is TextView -> if (view.isShown && view.text.isNotBlank()) sizes.putIfAbsent(view.text.toString(), view.textSize)
                is ViewGroup -> for (index in 0 until view.childCount) visit(view.getChildAt(index))
            }
        }
        visit(activity.rootHost)
        sizes
    }

    private fun <T> onMain(block: () -> T): T {
        var result: Result<T>? = null
        instrumentation.runOnMainSync { result = runCatching(block) }
        return result!!.getOrThrow()
    }

    /** Test thread: for conditions that run shell commands. */
    private fun waitUntil(timeoutMs: Long = 15_000, condition: () -> Boolean): Boolean {
        val until = SystemClock.uptimeMillis() + timeoutMs
        while (SystemClock.uptimeMillis() < until) {
            if (condition()) return true
            SystemClock.sleep(100)
        }
        return false
    }

    private fun waitFor(timeoutMs: Long = 15_000, condition: () -> Boolean): Boolean {
        val until = SystemClock.uptimeMillis() + timeoutMs
        while (SystemClock.uptimeMillis() < until) {
            if (onMain(condition)) return true
            SystemClock.sleep(50)
        }
        return false
    }

    private companion object {
        /** A 10-inch tablet: 1600x2560 px at 320 dpi is 800x1280 dp. */
        const val TABLET_SIZE = "1600x2560"
        const val TABLET_DENSITY = 320
        const val TABLET_SMALLEST_WIDTH_DP = 600

        /** Settings.System.FOLD_LOCK_BEHAVIOR and its "always continue" value (Android 15+). */
        const val FOLD_BEHAVIOR_SETTING = "fold_lock_behavior_setting"
        const val STAY_AWAKE_ON_FOLD = "stay_awake_on_fold_key"
    }

    private fun shell(command: String): String =
        android.os.ParcelFileDescriptor.AutoCloseInputStream(instrumentation.uiAutomation.executeShellCommand(command))
            .bufferedReader()
            .use { it.readText() }
}
