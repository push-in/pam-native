package dev.pam.nativeapp.render

import android.app.LocaleManager
import android.app.UiAutomation
import android.content.Intent
import android.content.res.Configuration
import android.os.Build
import android.os.LocaleList
import android.os.SystemClock
import android.view.Choreographer
import android.view.View
import android.view.WindowInsets
import android.view.inputmethod.InputMethodManager
import android.widget.EditText
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.DeviceScreen
import dev.pam.nativeapp.PamActivity
import dev.pam.nativeapp.PamTestActivity
import dev.pam.nativeapp.protocol.EventKind
import dev.pam.nativeapp.protocol.Frame
import dev.pam.nativeapp.protocol.Mutation
import dev.pam.nativeapp.protocol.NodeKind
import dev.pam.nativeapp.protocol.NodeSpec
import dev.pam.nativeapp.protocol.PropKey
import dev.pam.nativeapp.protocol.PropValue
import org.junit.After
import org.junit.AfterClass
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotSame
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import java.io.File
import java.util.Collections
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import kotlin.math.abs

/**
 * A font scale, density or locale change rebuilds the mounted views from the
 * retained tree (same node ids, re-measured frames). What PHP does not own
 * must survive it: the row the reader was looking at stays under the
 * viewport's top edge (ScrollView, VirtualizedList, inverted list), a list
 * resting at its newest row stays there, and a focused input keeps its focus
 * and selection without reporting blur/focus to PHP.
 *
 * The configuration really changes (system font scale; per-app locale on
 * Android 13+); the replayed tree is what the engine emits for it: every row
 * re-measured taller (font) or with new text lengths (locale).
 *
 * Google Play's large-screen bar (Tier 3, from April 2027) adds a rotation,
 * which only lays the views out again, and a display that becomes a tablet's
 * (`wm size` and `wm density`), whose density change rebuilds them. Media
 * keeps its place across all of them, paused or playing.
 */
@RunWith(AndroidJUnit4::class)
class PamConfigurationRemountStateInstrumentedTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()
    private val context = instrumentation.targetContext
    private var localeChanged = false
    private var rotated = false
    private var displayChanged = false
    /** Uptime of each configuration change the test surface applied (main thread). */
    private val configurationChanges = Collections.synchronizedList(ArrayList<Long>())

    @After
    fun restoreDisplay() {
        if (rotated) {
            instrumentation.uiAutomation.setRotation(UiAutomation.ROTATION_FREEZE_0)
            instrumentation.uiAutomation.setRotation(UiAutomation.ROTATION_UNFREEZE)
        }
        if (displayChanged) {
            shell("wm density reset")
            shell("wm size reset")
        }
        if (rotated || displayChanged) {
            val natural = naturalConfiguration
            val until = SystemClock.uptimeMillis() + 10_000
            while (SystemClock.uptimeMillis() < until) {
                val now = context.resources.configuration
                if (natural == null ||
                    now.orientation == natural.orientation &&
                    now.smallestScreenWidthDp == natural.smallestScreenWidthDp &&
                    now.densityDpi == natural.densityDpi
                ) {
                    break
                }
                SystemClock.sleep(50)
            }
            instrumentation.waitForIdleSync()
        }
    }

    @After
    fun restoreLocaleAndKeyboard() {
        if (localeChanged && Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            context.getSystemService(LocaleManager::class.java).applicationLocales = LocaleList.getEmptyLocaleList()
        }
        instrumentation.waitForIdleSync()
        awaitKeyboardDown()
    }

    @Test
    fun aScrollViewKeepsItsTopRowWhenTheFontScaleGrows() = withSurface(::scrollTree) { surface ->
        surface.scrollBy(rowsTop(40, 1f) + rowHeight(40, 1f) * 0.3f)
        val before = surface.topRow()
        assertTrue("scrolled to the middle ($before)", before.id >= ROW_BASE + 30)
        surface.remount(fontScale = 1.3f)
        surface.assertTopRow(before)
    }

    @Test
    fun aScrollViewKeepsItsTopRowWhenTheLocaleChanges() = withSurface(::scrollTree) { surface ->
        surface.scrollBy(rowsTop(33, 1f) + rowHeight(33, 1f) * 0.6f)
        val before = surface.topRow()
        surface.remount(locale = true)
        surface.assertTopRow(before)
    }

    @Test
    fun aScrollViewAtItsEndStaysThere() = withSurface(::scrollTree) { surface ->
        surface.scrollBy(1_000_000f)
        main { assertFalse(surface.scroller().canScrollVertically(1)) }
        surface.remount(fontScale = 1.3f)
        awaitTrue("still at the end") { !surface.scroller().canScrollVertically(1) }
    }

    @Test
    fun aVirtualizedListKeepsItsTopRowWhenTheFontScaleGrows() = withSurface(::listTree) { surface ->
        surface.scrollBy(rowsTop(40, 1f) + rowHeight(40, 1f) * 0.3f)
        val before = surface.topRow()
        assertTrue("scrolled to the middle ($before)", before.id >= ROW_BASE + 30)
        surface.remount(fontScale = 1.3f)
        surface.assertTopRow(before)
    }

    @Test
    fun aVirtualizedListKeepsItsTopRowWhenTheLocaleChanges() = withSurface(::listTree) { surface ->
        surface.scrollBy(rowsTop(25, 1f) + rowHeight(25, 1f) * 0.5f)
        val before = surface.topRow()
        surface.remount(locale = true)
        surface.assertTopRow(before)
    }

    @Test
    fun anInvertedListScrolledUpKeepsItsTopRowWhenTheFontScaleGrows() =
        withSurface({ scale, locale -> anyListTree(scale, locale, inverted = true) }) { surface ->
            main { assertFalse("an inverted list opens at its newest row", surface.scroller().canScrollVertically(1)) }
            // The reader scrolls up into the history.
            surface.scrollBy(-(rowsTop(30, 1f) + rowHeight(30, 1f) * 0.4f))
            val before = surface.topRow()
            assertTrue("scrolled into the history ($before)", before.id >= ROW_BASE + 20)
            surface.remount(fontScale = 1.3f)
            surface.assertTopRow(before)
            main { assertTrue("not pulled back to the newest row", surface.scroller().canScrollVertically(1)) }
        }

    @Test
    fun anInvertedListScrolledUpKeepsItsTopRowWhenTheLocaleChanges() =
        withSurface({ scale, locale -> anyListTree(scale, locale, inverted = true) }) { surface ->
            surface.scrollBy(-(rowsTop(30, 1f) + rowHeight(30, 1f) * 0.4f))
            val before = surface.topRow()
            surface.remount(locale = true)
            surface.assertTopRow(before)
        }

    @Test
    fun anInvertedListAtItsNewestRowStaysThere() =
        withSurface({ scale, locale -> anyListTree(scale, locale, inverted = true) }) { surface ->
            surface.remount(fontScale = 1.3f)
            awaitTrue("still at the newest row") { !surface.scroller().canScrollVertically(1) }
            main {
                val newest = surface.rowView(ROW_BASE)
                assertTrue("the newest row is on screen", newest != null && newest.isShown)
            }
        }

    @Test
    fun aPagingScrollViewKeepsItsPageWhenTheFontScaleGrows() = withSurface(::pagerTree) { surface ->
        val pager = { surface.renderer.viewForNode(SCROLLER_ID) as PamScrollContainer }
        val pageWidth = main { pager().primaryViewportPixels() }
        main { pager().getChildAt(0).scrollBy(pageWidth * 3, 0) }
        waitFrames(6)
        assertEquals("on page 3", pageWidth * 3, main { pager().snapshotOffsetPixels().first })
        surface.remount(fontScale = 1.3f)
        waitFrames(8)
        assertEquals("still on page 3", pageWidth * 3, main { pager().snapshotOffsetPixels().first })
    }

    /*
     * An Activity that is still recreated (an undeclared configuration
     * change, the system reclaiming it) builds a new renderer: PamRuntime
     * hands it the old surface's anchors (detach -> attach), and its first
     * remount puts the reader back on the same row, re-measured.
     */

    @Test
    fun aVirtualizedListKeepsItsTopRowAcrossAnActivityRecreation() = withSurface(::listTree) { surface ->
        surface.scrollBy(rowsTop(40, 1f) + rowHeight(40, 1f) * 0.3f)
        val before = surface.topRow()
        surface.recreate(fontScale = 1.3f)
        surface.assertTopRow(before)
    }

    @Test
    fun anInvertedListScrolledUpKeepsItsTopRowAcrossAnActivityRecreation() =
        withSurface({ scale, locale -> anyListTree(scale, locale, inverted = true) }) { surface ->
            surface.scrollBy(-(rowsTop(30, 1f) + rowHeight(30, 1f) * 0.4f))
            val before = surface.topRow()
            assertTrue("scrolled into the history ($before)", before.id >= ROW_BASE + 20)
            surface.recreate(fontScale = 1.3f)
            surface.assertTopRow(before)
            main { assertTrue("not pulled back to the newest row", surface.scroller().canScrollVertically(1)) }
        }

    @Test
    fun aScrollViewKeepsItsTopRowAcrossAnActivityRecreation() = withSurface(::scrollTree) { surface ->
        surface.scrollBy(rowsTop(33, 1f) + rowHeight(33, 1f) * 0.6f)
        val before = surface.topRow()
        surface.recreate(fontScale = 1.3f)
        surface.assertTopRow(before)
    }

    @Test
    fun aVirtualizedListKeepsItsTopRowWhenTheDeviceRotates() = withSurface(::listTree) { surface ->
        surface.scrollBy(rowsTop(40, 1f) + rowHeight(40, 1f) * 0.3f)
        val before = surface.topRow()
        surface.rotate()
        surface.assertTopRow(before)
    }

    @Test
    fun aVirtualizedListKeepsItsTopRowWhenTheDisplayBecomesATablet() = withSurface(::listTree) { surface ->
        surface.scrollBy(rowsTop(40, 1f) + rowHeight(40, 1f) * 0.3f)
        val before = surface.topRow()
        surface.remount(tablet = true)
        surface.assertTopRow(before)
    }

    @Test
    fun aVirtualizedListKeepsItsTopRowWhenARotationIsFollowedByATabletDisplay() = withSurface(::listTree) { surface ->
        // Tier 3 also asks for combinations: one change applied over another.
        surface.scrollBy(rowsTop(40, 1f) + rowHeight(40, 1f) * 0.3f)
        val before = surface.topRow()
        surface.rotate()
        surface.assertTopRow(before)
        surface.remount(tablet = true)
        surface.assertTopRow(before)
    }

    @Test
    fun pausedMediaKeepsItsPositionWhenTheDeviceRotates() = withSurface(::mediaTree) { surface ->
        val before = surface.playThenPause()
        val view = main { surface.media() }
        surface.rotate()
        main { assertSame("a rotation lays the media out again, it does not rebuild it", view, surface.media()) }
        surface.assertPausedAt(before)
    }

    @Test
    fun playingMediaPlaysOnWhenTheDeviceRotates() = withSurface(::slowMediaTree) { surface ->
        // T-Config_State: playback resumes where it left off.
        val before = surface.playPast(SLOW_MEDIA_START_MS)
        val view = main { surface.media() }
        surface.rotate()
        main { assertSame("a rotation lays the media out again, it does not rebuild it", view, surface.media()) }
        surface.assertPlaysOnFrom(before)
    }

    // A density, font scale or locale change remounts the surface and so
    // rebuilds the media view: it must come back where it was, paused or
    // playing. (Before Android 13 the locale cases remount without the
    // locale change, which exercises the same rebuild.)

    @Test
    fun pausedMediaKeepsItsPositionWhenTheDisplayBecomesATablet() = withSurface(::mediaTree) { surface ->
        val before = surface.playThenPause()
        surface.remount(tablet = true)
        surface.assertPausedAt(before)
    }

    @Test
    fun playingMediaPlaysOnWhenTheDisplayBecomesATablet() = withSurface(::slowMediaTree) { surface ->
        val before = surface.playPast(SLOW_MEDIA_START_MS)
        surface.remount(tablet = true)
        surface.assertPlaysOnFrom(before)
    }

    @Test
    fun pausedMediaKeepsItsPositionWhenTheFontScaleGrows() = withSurface(::mediaTree) { surface ->
        val before = surface.playThenPause()
        surface.remount(fontScale = 1.3f)
        surface.assertPausedAt(before)
    }

    @Test
    fun playingMediaPlaysOnWhenTheFontScaleGrows() = withSurface(::slowMediaTree) { surface ->
        val before = surface.playPast(SLOW_MEDIA_START_MS)
        surface.remount(fontScale = 1.3f)
        surface.assertPlaysOnFrom(before)
    }

    @Test
    fun pausedMediaKeepsItsPositionWhenTheLocaleChanges() = withSurface(::mediaTree) { surface ->
        val before = surface.playThenPause()
        surface.remount(locale = true)
        surface.assertPausedAt(before)
    }

    @Test
    fun playingMediaPlaysOnWhenTheLocaleChanges() = withSurface(::slowMediaTree) { surface ->
        val before = surface.playPast(SLOW_MEDIA_START_MS)
        surface.remount(locale = true)
        surface.assertPlaysOnFrom(before)
    }

    @Test
    fun playingMediaPlaysOnWhenTheFontScaleChangesWhileTheAppIsAway() = withSurface(::slowMediaTree) { surface ->
        // The usual way to a new font scale: the user leaves for the system
        // settings, the stopped app frees the clip's decoder, and the remount
        // finds the player released. Back in the app, the clip plays on.
        val before = surface.playPast(SLOW_MEDIA_START_MS)
        surface.awayWhile { surface.remount(fontScale = 1.3f) }
        surface.assertPlaysOnFrom(before)
    }

    @Test
    fun aCurrentTimeSentWithTheRemountWinsOverTheSavedPosition() = withSurface(::seekingMediaTree) { surface ->
        // PHP owns currentTime: a new value in the replayed tree is where the
        // clip goes, not the position the old view had.
        surface.playThenPause()
        surface.remount(fontScale = 1.3f)
        surface.assertPausedAt(PHP_CURRENT_TIME_MS)
    }

    @Test
    fun aRemountWithoutViewStateStartsAtTheTop() = withSurface(::listTree) { surface ->
        // What PamRuntime does after App::reload(): a cold start's mount.
        surface.scrollBy(rowsTop(40, 1f))
        main {
            surface.renderer.resetTree(preserveViewState = false)
            try {
                surface.renderer.commit(listOf(listTree(1f, false)))
            } finally {
                surface.renderer.finishRemount()
            }
        }
        waitFrames(6)
        main { assertFalse("back at the top", surface.scroller().canScrollVertically(-1)) }
    }

    @Test
    fun aFocusedInputKeepsFocusSelectionAndKeyboardWithoutBlurEvents() =
        focusedInputSurvives(rebuilt = true, timings = "font-scale") { it.remount(fontScale = 1.3f) }

    @Test
    fun aFocusedInputKeepsFocusSelectionAndKeyboardWhenTheDeviceRotates() =
        focusedInputSurvives(rebuilt = false, timings = "rotation") { it.rotate() }

    @Test
    fun aFocusedInputKeepsFocusSelectionAndKeyboardWhenTheDisplayBecomesATablet() =
        focusedInputSurvives(rebuilt = true, timings = "tablet") { it.remount(tablet = true) }

    /** What a split screen does to the window: a new size at the same density, with no remount. */
    @Test
    fun aFocusedInputKeepsFocusSelectionAndKeyboardWhenTheWindowIsResized() =
        focusedInputSurvives(rebuilt = false, timings = "resize") { it.resize() }

    /**
     * A display change that arrives as two (a size, then a density) remounts
     * twice in a row: the first remount's focus restore runs after the second
     * one started and must leave it the handoff, so the editor rebuilt last
     * gets the focus, selection and keyboard back without blur or focus
     * events (push-in/pam-team#921).
     */
    @Test
    fun aFocusedInputKeepsFocusSelectionAndKeyboardAcrossTwoRemountsInARow() {
        val events = Collections.synchronizedList(ArrayList<Pair<Long, Int>>())
        withSurface(::inputTree, events) { surface ->
            val current = { surface.renderer.viewForNode(INPUT_ID) as EditText }
            lateinit var before: EditText
            main {
                before = current()
                assertTrue(before.requestFocus())
                before.setSelection(2, 7)
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                    (context.getSystemService(InputMethodManager::class.java))
                        .showSoftInput(before, InputMethodManager.SHOW_IMPLICIT)
                }
            }
            awaitTrue("input focused") { before.isFocused }
            val imeShown = Build.VERSION.SDK_INT >= Build.VERSION_CODES.R &&
                waitFor(3_000) { imeVisible(before) }
            events.clear()
            // One main-thread slice: the first restore is still posted when
            // the second remount starts.
            main {
                repeat(2) {
                    surface.renderer.prepareConfigurationRemount()
                    surface.renderer.resetTree(preserveViewState = true)
                    try {
                        surface.renderer.commit(listOf(inputTree(1f, false)))
                    } finally {
                        surface.renderer.finishRemount()
                    }
                }
            }
            awaitTrue("the input rebuilt last has the focus") { current().isFocused }
            main {
                assertNotSame("the input was rebuilt", before, current())
                assertEquals("selection start", 2, current().selectionStart)
                assertEquals("selection end", 7, current().selectionEnd)
            }
            if (imeShown) awaitTrue("the keyboard is open again") { imeVisible(current()) }
            val kinds = synchronized(events) {
                events.filter { it.first == INPUT_ID && (it.second == EventKind.BLUR.value || it.second == EventKind.FOCUS.value) }
                    .map { it.second }
            }
            assertTrue("no blur or focus reaches PHP across the remounts: $kinds", kinds.isEmpty())
        }
    }

    /**
     * [rebuilt]: the change remounts the surface, so the input is a new view.
     * [timings]: name of the file (in the test's additional output) where
     * the IME's hide and return are written, in ms after the configuration
     * change: what PamRenderer.CONFIGURATION_FOCUS_HOLD_MS must cover.
     */
    private fun focusedInputSurvives(rebuilt: Boolean, timings: String? = null, change: (Surface) -> Unit) {
        val events = Collections.synchronizedList(ArrayList<Pair<Long, Int>>())
        val imeInsets = Collections.synchronizedList(ArrayList<Pair<Long, Int>>())
        withSurface(::inputTree, events) { surface ->
            main { surface.activity.host.onImeInsetChanged = { inset -> imeInsets.add(SystemClock.uptimeMillis() to inset) } }
            lateinit var before: EditText
            main {
                before = surface.renderer.viewForNode(INPUT_ID) as EditText
                assertTrue(before.requestFocus())
                before.setSelection(2, 7)
                // Keyboard visibility is only observable (and asserted) on
                // Android 11+; older releases check focus and selection only.
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                    (context.getSystemService(InputMethodManager::class.java))
                        .showSoftInput(before, InputMethodManager.SHOW_IMPLICIT)
                }
            }
            awaitTrue("input focused") { before.isFocused }
            val imeShown = Build.VERSION.SDK_INT >= Build.VERSION_CODES.R &&
                waitFor(3_000) { imeVisible(before) }
            events.clear()
            imeInsets.clear()
            configurationChanges.clear()
            shell("logcat -c")
            val changeStartedAt = SystemClock.uptimeMillis()
            val closeTimeline = Collections.synchronizedList(ArrayList<String>())
            val trace = { imeTrace(surface, changeStartedAt, imeInsets, events, closeTimeline) }
            change(surface)
            lateinit var after: EditText
            awaitTrue("the input has the focus after the change", trace) {
                after = surface.renderer.viewForNode(INPUT_ID) as EditText
                after.isFocused
            }
            main {
                if (rebuilt) {
                    assertNotSame("the input was rebuilt", before, after)
                } else {
                    assertSame("the change lays the input out again, it does not rebuild it", before, after)
                }
                assertEquals("selection start", 2, after.selectionStart)
                assertEquals("selection end", 7, after.selectionEnd)
            }
            // A tablet display arrives as two changes (size, then density),
            // and each may remount: the input is read again at every check.
            val current = { surface.renderer.viewForNode(INPUT_ID) as EditText }
            // The user closes the keyboard once it is back for good, still
            // within the configuration hold (it lasts 2 s, and longer while
            // the held keyboard has not settled): that is a close, and the
            // keyboard stays down (push-in/pam-team#909). Before it settles,
            // a hide is the restarting IME's own: after a font scale remount
            // on Android 11 the IME shows and hides twice first, and after a
            // tablet remount on a slow one it settled 2.4 s after the change.
            // When the keyboard settles only after the hold's 2 s, the hold
            // ends the moment it does (a window shorter than one poll), so a
            // keyboard still up once the hold ended is as good: the close
            // that follows is then an ordinary one.
            if (imeShown) {
                awaitTrue("the keyboard is open again", trace) { imeVisible(current()) }
                awaitTrue("the keyboard settles, within the configuration hold or as it ends", trace) {
                    val host = surface.activity.host
                    host.imeSettledUnderHold || (!host.holdInputFocus && imeVisible(current()))
                }
            } else {
                SystemClock.sleep(IME_SETTLED_UNDER_HOLD_MS)
            }
            val restartInsets = synchronized(imeInsets) { imeInsets.toList() }
            val focusEvents = synchronized(events) {
                events.filter { it.first == INPUT_ID && (it.second == EventKind.BLUR.value || it.second == EventKind.FOCUS.value) }
            }
            val closedWithinHold = main {
                val hidden = (context.getSystemService(InputMethodManager::class.java))
                    .hideSoftInputFromWindow(current().windowToken, 0)
                closeTimeline.add("+${SystemClock.uptimeMillis() - changeStartedAt} hideSoftInputFromWindow=$hidden")
                sampleAfterClose(surface, changeStartedAt, closeTimeline)
                surface.activity.host.holdInputFocus
            }
            if (timings != null) writeImeTimings(timings, restartInsets, closedWithinHold, changeStartedAt)
            // The remount itself is invisible to PHP. Only when the IME,
            // restarted by the same change, hid (and blurred the input) before
            // the change reached the activity does PHP see that blur, and
            // then the refocus: it always ends knowing the input is focused.
            val kinds = focusEvents.map { it.second }
            if (!(kinds.isEmpty() || kinds == listOf(EventKind.BLUR.value, EventKind.FOCUS.value))) {
                throw AssertionError("no blur/focus across the remount, or a blur answered by a focus: $kinds\n${trace()}")
            }
            if (imeShown) {
                awaitTrue("the keyboard is down again", trace) { !imeVisible(current()) }
                // A close blurs the input, as it does without a hold.
                awaitTrue("the closed keyboard blurs the input", trace) { !current().isFocused }
                // The hold used to take that close for the restart's hide and
                // ask the keyboard back (within 3 s): it must stay down past
                // the hold and the renderer's last request.
                awaitTrue("the configuration focus hold ended", trace) { !surface.activity.host.holdInputFocus }
                SystemClock.sleep(500)
                if (main { imeVisible(current()) }) {
                    throw AssertionError(
                        "the keyboard closed by the user stays down (closed within the hold: $closedWithinHold)\n${trace()}",
                    )
                }
            }
        }
    }

    /**
     * What a failed focus test saw after the change started at
     * [changeStartedAt] (uptime ms): the host's keyboard and hold state now,
     * each IME inset and configuration change, the input's blur and focus
     * events, and the renderer's PamAutoFocus log (logcat was cleared right
     * before the change). CI keeps no logcat, so this goes in the failure
     * message (push-in/pam-team#1016).
     */
    private fun imeTrace(
        surface: Surface,
        changeStartedAt: Long,
        insets: List<Pair<Long, Int>>,
        events: List<Pair<Long, Int>>,
        closeTimeline: List<String>,
    ): String {
        val now = main {
            val host = surface.activity.host
            val input = surface.renderer.viewForNode(INPUT_ID)
            "at +${SystemClock.uptimeMillis() - changeStartedAt} ms: holdInputFocus=${host.holdInputFocus} " +
                "imeSettledUnderHold=${host.imeSettledUnderHold} host.imeVisible=${host.imeVisible} " +
                "imeBottomInset=${host.imeBottomInset} bars=${host.stableSafeAreaInsets.bottom} windowFocus=${host.hasWindowFocus()} " +
                "input=${input?.javaClass?.simpleName} focused=${input?.isFocused} " +
                "imeVisible(input)=${input?.let(::imeVisible)}"
        }
        val relative = { at: Long -> "+${at - changeStartedAt}" }
        val insetLines = synchronized(insets) { insets.joinToString(" ") { (at, inset) -> "${relative(at)}:$inset" } }
        val changes = synchronized(configurationChanges) { configurationChanges.joinToString(" ") { relative(it) } }
        val kinds = synchronized(events) {
            events.filter { it.first == INPUT_ID && (it.second == EventKind.BLUR.value || it.second == EventKind.FOCUS.value) }
                .joinToString(" ") { if (it.second == EventKind.BLUR.value) "blur" else "focus" }
        }
        val log = shell("logcat -d -v uptime -s PamAutoFocus:I").lineSequence()
            .filter { "PamAutoFocus" in it }.toList().takeLast(200)
        return "IME trace (change started at uptime ${changeStartedAt / 1000.0} s) $now\n" +
            "configuration changes: $changes\nIME insets (ms:px): $insetLines\nPHP events: $kinds\n" +
            "after the close: ${synchronized(closeTimeline) { closeTimeline.joinToString(" ") }}\n" +
            "PamAutoFocus:\n" + log.joinToString("\n")
    }

    /**
     * Writes into [timeline], once per frame for 4 s from the test's close,
     * each change of the keyboard as the input's window sees it, as the root
     * host took it, and of the input's focus (main thread).
     */
    private fun sampleAfterClose(surface: Surface, changeStartedAt: Long, timeline: MutableList<String>) {
        val until = SystemClock.uptimeMillis() + 4_000
        var last = ""
        val sample = object : Choreographer.FrameCallback {
            override fun doFrame(frameTimeNanos: Long) {
                // Ends with the test's activity.
                if (surface.activity.isFinishing || surface.activity.isDestroyed) return
                val host = surface.activity.host
                val input = surface.renderer.viewForNode(INPUT_ID)
                val now = "ime=${input?.let(::imeVisible)} host=${host.imeVisible}/${host.imeBottomInset} " +
                    "focused=${input?.isFocused}"
                if (now != last) {
                    timeline.add("+${SystemClock.uptimeMillis() - changeStartedAt} $now")
                    last = now
                }
                if (SystemClock.uptimeMillis() < until) Choreographer.getInstance().postFrameCallback(this)
            }
        }
        Choreographer.getInstance().postFrameCallback(sample)
    }

    /**
     * One line per IME inset change after the first configuration change, up
     * to the user's close: `+<ms> <inset px>` (0 is hidden), into the
     * additional test output CI keeps (connected_android_test_additional_output).
     * A hide after the IME stayed up for IME_SETTLED_UNDER_HOLD_MS would be
     * a restart the hold takes for a close (#909).
     */
    private fun writeImeTimings(name: String, insets: List<Pair<Long, Int>>, closedWithinHold: Boolean, changeStartedAt: Long) {
        // Without a configuration change reaching the Activity, from when the test started the change.
        val changedAt = synchronized(configurationChanges) { configurationChanges.firstOrNull() } ?: changeStartedAt
        val lines = synchronized(insets) { insets.map { (at, inset) -> "+${at - changedAt} $inset" } }
        val directory = listOfNotNull(
            InstrumentationRegistry.getArguments().getString("additionalTestOutputDir")?.takeIf { it.isNotBlank() }?.let(::File),
            File(context.cacheDir, "renderer-evidence"),
        ).first { it.isDirectory || it.mkdirs() }
        File(directory, "ime-timings-$name-api${Build.VERSION.SDK_INT}.txt").writeText(
            "configuration changes at +0" +
                synchronized(configurationChanges) { configurationChanges.drop(1).joinToString("") { ", +${it - changedAt}" } } +
                "\n" + lines.joinToString("\n") + "\n" +
                "closed by the user ${if (closedWithinHold) "within" else "after"} the hold\n",
        )
    }

    private class TopRow(val id: Long, val fraction: Float) {
        override fun toString(): String = "row ${id - ROW_BASE} at ${"%.2f".format(fraction)}"
    }

    private inner class Surface(
        var activity: PamTestActivity,
        var renderer: PamRenderer,
        val tree: (Float, Boolean) -> List<Mutation>,
    ) {
        /** The view that scrolls (main thread). */
        fun scroller(): View =
            when (val view = renderer.viewForNode(SCROLLER_ID)) {
                is PamScrollContainer -> view.getChildAt(0)
                else -> view!!
            }

        fun rowView(id: Long): View? = renderer.viewForNode(id)?.takeIf { it.isAttachedToWindow }

        fun scrollBy(dp: Float) {
            main {
                val px = (dp * activity.resources.displayMetrics.density).toInt()
                scroller().scrollBy(0, px)
            }
            waitFrames(6)
        }

        /** The row under the scroller's top edge and how far into it the edge is. */
        fun topRow(): TopRow = main { topRowNow() }

        private fun topRowNow(): TopRow {
            val scroller = scroller()
            val origin = IntArray(2).also(scroller::getLocationInWindow)[1] + scroller.paddingTop
            return (ROW_BASE until ROW_BASE + ROWS).firstNotNullOfOrNull { id ->
                val view = rowView(id) ?: return@firstNotNullOfOrNull null
                if (!view.isShown || view.height == 0) return@firstNotNullOfOrNull null
                val top = IntArray(2).also(view::getLocationInWindow)[1] - origin
                if (top <= 0 && top + view.height > 0) TopRow(id, -top.toFloat() / view.height) else null
            } ?: throw AssertionError(
                "no row of the list is at its top edge: scroller ${scroller.width}x${scroller.height} " +
                    "shown ${scroller.isShown} attached ${scroller.isAttachedToWindow}, " +
                    "window focus ${activity.hasWindowFocus()}",
            )
        }

        fun assertTopRow(expected: TopRow) {
            waitFrames(8)
            main {
                val view = rowView(expected.id)
                assertTrue("$expected is mounted after the remount", view != null && view.isShown)
                val scroller = scroller()
                val origin = IntArray(2).also(scroller::getLocationInWindow)[1] + scroller.paddingTop
                val top = IntArray(2).also(view!!::getLocationInWindow)[1] - origin
                val wanted = -(expected.fraction * view.height)
                assertTrue(
                    "$expected must stay under the top edge: top $top px, wanted ${wanted.toInt()} px (now ${runCatching { topRowNow() }.getOrNull()})",
                    abs(top - wanted) <= TOLERANCE_PX,
                )
            }
        }

        /**
         * As PamRuntime.detach/attach around a recreated Activity: the old
         * renderer's anchors go to a new renderer in a new Activity, built
         * for [fontScale], whose first remount replays the re-measured tree.
         */
        fun recreate(fontScale: Float) {
            val state = main { renderer.captureRetainedViewState() }
            assertTrue("the old surface had a place to keep", state != null)
            applyFontScale(fontScale)
            main {
                renderer.close()
                activity.finish()
            }
            DeviceScreen.wakeAndUnlock(instrumentation)
            activity = instrumentation.startActivitySync(
                Intent(context, PamTestActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
            ) as PamTestActivity
            assertEquals(fontScale, activity.resources.configuration.fontScale)
            main {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.adoptRetainedViewState(state)
                renderer.resetTree(preserveViewState = true)
                try {
                    renderer.commit(listOf(tree(fontScale, false)))
                } finally {
                    renderer.finishRemount()
                }
            }
            instrumentation.waitForIdleSync()
            waitFrames(4)
        }

        private fun applyFontScale(fontScale: Float) {
            // Raised once for the whole class (each change restarts the
            // IME); a later test finds it applied and remounts by hand.
            if (originalFontScale == null) originalFontScale = shell("settings get system font_scale").trim()
            if (activity.resources.configuration.fontScale != fontScale) {
                shell("settings put system font_scale $fontScale")
            }
            val scaled = waitFor { activity.resources.configuration.fontScale == fontScale }
            assertTrue(
                if (scaled) "" else "font scale $fontScale never reached the activity: ${DeviceScreen.describe(instrumentation, activity)}",
                scaled,
            )
        }

        /** A real rotation: PamActivity lays its views out again, with no remount. */
        fun rotate() {
            val before = activity.resources.configuration.orientation
            rotated = true
            // A quarter turn from the display's rotation, not from the
            // orientation: rotation 0 is portrait on a phone but landscape on
            // a tablet.
            @Suppress("DEPRECATION")
            val rotation = main { activity.windowManager.defaultDisplay.rotation }
            instrumentation.uiAutomation.setRotation(
                if (rotation == android.view.Surface.ROTATION_0 || rotation == android.view.Surface.ROTATION_180) {
                    UiAutomation.ROTATION_FREEZE_90
                } else {
                    UiAutomation.ROTATION_FREEZE_0
                },
            )
            val turned = waitFor { activity.resources.configuration.orientation != before }
            assertTrue(
                if (turned) "" else "the rotation never reached the activity (orientation $before): ${DeviceScreen.describe(instrumentation, activity)}",
                turned,
            )
            assertFalse("the activity is updated in place", activity.isDestroyed)
            instrumentation.waitForIdleSync()
            waitFrames(4)
        }

        /**
         * The window shrinks to the upper half of the display at the same
         * density, as a split screen does: a new size and screen layout,
         * PamActivity lays its views out again, with no remount.
         */
        fun resize() {
            val before = activity.resources.configuration.screenHeightDp
            val physical = requireNotNull(Regex("Physical size: (\\d+)x(\\d+)").find(shell("wm size"))) {
                "the display reports no physical size"
            }
            val (width, height) = physical.destructured
            displayChanged = true
            shell("wm size ${width}x${height.toInt() / 2}")
            val resized = waitFor { activity.resources.configuration.screenHeightDp != before }
            assertTrue(
                if (resized) {
                    ""
                } else {
                    "the new window size never reached the activity (${before}dp high): " +
                        DeviceScreen.describe(instrumentation, activity)
                },
                resized,
            )
            assertFalse("the activity is updated in place", activity.isDestroyed)
            instrumentation.waitForIdleSync()
            waitFrames(4)
        }

        /** Main thread. */
        fun media(): PamMediaView = renderer.viewForNode(MEDIA_ID) as PamMediaView

        /** As a user would: play from the native controls, then pause past 1 s. */
        fun playThenPause(): Int {
            awaitTrue("the clip is prepared") { media().duration > 0 }
            main { media().start() }
            awaitTrue("the clip plays past 1 s") { media().currentPosition >= 1_000 }
            main { media().pause() }
            awaitTrue("the clip is paused") { !media().isPlaying }
            waitFrames(2)
            return main { media().currentPosition }
        }

        fun assertPausedAt(position: Int) {
            awaitTrue("the clip is prepared again") { media().duration > 0 }
            waitFrames(8)
            main {
                val now = media().currentPosition
                assertTrue(
                    "the paused clip must stay at $position ms, not $now ms",
                    abs(now - position) <= MEDIA_TOLERANCE_MS,
                )
                assertFalse("the paused clip must stay paused", media().isPlaying)
            }
        }

        /** Plays from the native controls until the clip is past [position] ms; returns where it is. */
        fun playPast(position: Int): Int {
            awaitTrue("the clip is prepared") { media().duration > 0 }
            main { media().start() }
            awaitTrue("the clip plays past $position ms") { media().currentPosition >= position }
            return main { media().currentPosition }
        }

        /** Still playing after the change, from where it was: neither stopped nor restarted. */
        fun assertPlaysOnFrom(position: Int) {
            val playing = waitFor { media().isPlaying }
            waitFrames(2)
            main {
                val now = media().currentPosition
                assertTrue("the clip must keep playing: it stopped at $now ms (it played at $position ms)", playing)
                assertTrue(
                    "the clip must play on from $position ms, not restart: it is at $now ms",
                    now >= position - MEDIA_TOLERANCE_MS,
                )
            }
        }

        /**
         * The app paused and stopped, as when the user opens the system
         * settings (media decoders are freed), while [change] runs; then
         * resumed.
         */
        fun awayWhile(change: () -> Unit) {
            main {
                renderer.onHostPause()
                renderer.onHostBackground()
            }
            try {
                awaitTrue("the stopped app frees the clip's decoder") { media().releasedForBackground && !media().isPlaying }
                change()
            } finally {
                main { renderer.onHostResume() }
            }
        }

        /** Applies a real configuration change, then replays the tree the engine emits for it. */
        fun remount(fontScale: Float? = null, locale: Boolean = false, tablet: Boolean = false) {
            if (tablet) {
                displayChanged = true
                shell("wm size $TABLET_SIZE")
                shell("wm density $TABLET_DENSITY")
                // Both changes, not the first one: on a 420 dpi Pixel Fold
                // the size alone is already sw609dp, and a remount before
                // the density arrives restores the anchor in the old
                // density's pixels (row 40 at 0.34 instead of 0.26).
                val widened = waitFor {
                    val configuration = activity.resources.configuration
                    configuration.densityDpi == TABLET_DENSITY && configuration.smallestScreenWidthDp >= TABLET_SMALLEST_WIDTH_DP
                }
                assertTrue(
                    if (widened) {
                        ""
                    } else {
                        "the tablet display never reached the activity (${activity.resources.configuration.densityDpi} dpi, " +
                            "sw${activity.resources.configuration.smallestScreenWidthDp}dp): " +
                            DeviceScreen.describe(instrumentation, activity)
                    },
                    widened,
                )
            }
            if (fontScale != null) applyFontScale(fontScale)
            if (locale && Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                localeChanged = true
                context.getSystemService(LocaleManager::class.java).applicationLocales = LocaleList.forLanguageTags("de")
                val localized = waitFor { activity.resources.configuration.locales[0].language == "de" }
                assertTrue(
                    if (localized) "" else "the de locale never reached the activity: ${DeviceScreen.describe(instrumentation, activity)}",
                    localized,
                )
            }
            assertFalse("the activity is updated in place", activity.isDestroyed)
            instrumentation.waitForIdleSync()
            main {
                renderer.resetTree(preserveViewState = true)
                try {
                    renderer.commit(listOf(tree(fontScale ?: 1f, locale)))
                } finally {
                    renderer.finishRemount()
                }
            }
            waitFrames(4)
        }
    }

    private fun withSurface(
        tree: (Float, Boolean) -> List<Mutation>,
        events: MutableList<Pair<Long, Int>>? = null,
        body: (Surface) -> Unit,
    ) {
        // A fold in an earlier class can leave the emulator asleep or locked.
        DeviceScreen.wakeAndUnlock(instrumentation)
        val activity = instrumentation.startActivitySync(
            Intent(context, PamTestActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        ) as PamTestActivity
        lateinit var renderer: PamRenderer
        var surface: Surface? = null
        try {
            main {
                renderer = PamRenderer(activity, activity.host) { id, kind, _ -> events?.add(id to kind) }
                if (naturalConfiguration == null) naturalConfiguration = Configuration(activity.resources.configuration)
                var applied = Configuration(activity.resources.configuration)
                // As PamActivity.onConfigurationChanged: a change that remounts
                // the surface, or one that keeps the views (rotation, window
                // size), before the IME hiding for it can blur the input.
                activity.onConfigurationApplied = { configuration ->
                    configurationChanges.add(SystemClock.uptimeMillis())
                    val changes = applied.diff(configuration)
                    applied = Configuration(configuration)
                    if (PamActivity.requiresSurfaceRemount(changes)) {
                        renderer.prepareConfigurationRemount()
                    } else if (changes != 0) {
                        renderer.holdFocusAcrossConfigurationChange()
                    }
                }
                renderer.commit(listOf(tree(1f, false)))
            }
            instrumentation.waitForIdleSync()
            waitFrames(6)
            surface = Surface(activity, renderer, tree)
            body(surface)
        } finally {
            main {
                activity.onConfigurationApplied = null
                renderer.close()
                activity.finish()
                surface?.takeIf { it.activity !== activity }?.let {
                    it.renderer.close()
                    it.activity.finish()
                }
            }
        }
    }

    // Rows of varied heights (dp); a locale change rewrites their text, so
    // some grow and some shrink.
    private fun rowHeight(index: Int, scale: Float, locale: Boolean = false): Float {
        val base = 48f + (index % 5) * 14f
        val translated = if (locale) base * (if (index % 3 == 0) 1.35f else 0.9f) else base
        return translated * scale
    }

    private fun rowsTop(index: Int, scale: Float, locale: Boolean = false): Float =
        (0 until index).sumOf { rowHeight(it, scale, locale).toDouble() }.toFloat()

    private fun rows(parent: Long, scale: Float, locale: Boolean, text: Boolean = true): List<Mutation> {
        val mutations = ArrayList<Mutation>()
        var y = 0f
        repeat(ROWS) { index ->
            val id = ROW_BASE + index
            val height = rowHeight(index, scale, locale)
            mutations += Mutation.Create(
                spec(id, parent, index, NodeKind.VIEW, mapOf(PropKey.BACKGROUND_COLOR to PropValue.Integer(if (index % 2 == 0) 0xFFEFEFEFL else 0xFFDADADAL))),
            )
            mutations += Mutation.Layout(id, Frame(0f, y, VIEWPORT_WIDTH, height))
            if (text) {
                mutations += Mutation.Create(
                    spec(TEXT_BASE + index, id, 0, NodeKind.TEXT, mapOf(PropKey.TEXT to PropValue.Text(if (locale) "Zeile $index" else "Row $index"))),
                )
                mutations += Mutation.Layout(TEXT_BASE + index, Frame(8f, y + 8f, 200f, height - 16f))
            }
            y += height
        }
        return mutations
    }

    private fun scrollTree(scale: Float, locale: Boolean): List<Mutation> {
        val content = rows(CONTENT_ID, scale, locale)
        val total = rowsTop(ROWS, scale, locale)
        return listOf(
            Mutation.Create(spec(SCREEN_ID, 0, 0, NodeKind.SCREEN)),
            Mutation.Create(spec(SCROLLER_ID, SCREEN_ID, 0, NodeKind.SCROLL)),
            // A layout-only content column, like a ScrollView's content container.
            Mutation.Create(spec(CONTENT_ID, SCROLLER_ID, 0, NodeKind.COLUMN)),
        ) + content + listOf(
            Mutation.Layout(SCREEN_ID, Frame(0f, 0f, VIEWPORT_WIDTH, VIEWPORT_HEIGHT)),
            Mutation.Layout(SCROLLER_ID, Frame(0f, 0f, VIEWPORT_WIDTH, VIEWPORT_HEIGHT)),
            Mutation.Layout(CONTENT_ID, Frame(0f, 0f, VIEWPORT_WIDTH, total)),
            Mutation.SetRoot(SCREEN_ID),
        )
    }

    private fun listTree(scale: Float, locale: Boolean): List<Mutation> = anyListTree(scale, locale, inverted = false)

    /** A horizontal paging ScrollView: page-wide pages, each a column of text rows. */
    private fun pagerTree(scale: Float, locale: Boolean): List<Mutation> {
        val mutations = ArrayList<Mutation>()
        mutations += Mutation.Create(spec(SCREEN_ID, 0, 0, NodeKind.SCREEN))
        mutations += Mutation.Create(
            spec(
                SCROLLER_ID,
                SCREEN_ID,
                0,
                NodeKind.SCROLL,
                mapOf(PropKey.SCROLL_HORIZONTAL to PropValue.Flag(true), PropKey.SCROLL_PAGING_ENABLED to PropValue.Flag(true)),
            ),
        )
        mutations += Mutation.Create(spec(CONTENT_ID, SCROLLER_ID, 0, NodeKind.ROW))
        repeat(PAGES) { page ->
            val id = ROW_BASE + page
            val x = page * VIEWPORT_WIDTH
            mutations += Mutation.Create(
                spec(id, CONTENT_ID, page, NodeKind.VIEW, mapOf(PropKey.BACKGROUND_COLOR to PropValue.Integer(if (page % 2 == 0) 0xFFEFEFEFL else 0xFFDADADAL))),
            )
            mutations += Mutation.Layout(id, Frame(x, 0f, VIEWPORT_WIDTH, VIEWPORT_HEIGHT))
            repeat(4) { line ->
                val text = TEXT_BASE + page * 10 + line
                val height = 40f * scale
                mutations += Mutation.Create(
                    spec(text, id, line, NodeKind.TEXT, mapOf(PropKey.TEXT to PropValue.Text(if (locale) "Seite $page" else "Page $page"))),
                )
                mutations += Mutation.Layout(text, Frame(x, line * height, VIEWPORT_WIDTH, height))
            }
        }
        mutations += Mutation.Layout(SCREEN_ID, Frame(0f, 0f, VIEWPORT_WIDTH, VIEWPORT_HEIGHT))
        mutations += Mutation.Layout(SCROLLER_ID, Frame(0f, 0f, VIEWPORT_WIDTH, VIEWPORT_HEIGHT))
        mutations += Mutation.Layout(CONTENT_ID, Frame(0f, 0f, VIEWPORT_WIDTH * PAGES, VIEWPORT_HEIGHT))
        mutations += Mutation.SetRoot(SCREEN_ID)
        return mutations
    }

    private fun anyListTree(scale: Float, locale: Boolean, inverted: Boolean): List<Mutation> {
        val properties = if (inverted) mapOf(PropKey.LIST_INVERTED to PropValue.Flag(true)) else emptyMap()
        return listOf(
            Mutation.Create(spec(SCREEN_ID, 0, 0, NodeKind.SCREEN)),
            Mutation.Create(spec(SCROLLER_ID, SCREEN_ID, 0, NodeKind.VIRTUAL_LIST, properties)),
            // Cells are plain rows: their frames are what the list lays out.
        ) + rows(SCROLLER_ID, scale, locale, text = false) + listOf(
            Mutation.Layout(SCREEN_ID, Frame(0f, 0f, VIEWPORT_WIDTH, VIEWPORT_HEIGHT)),
            Mutation.Layout(SCROLLER_ID, Frame(0f, 0f, VIEWPORT_WIDTH, VIEWPORT_HEIGHT)),
            Mutation.SetRoot(SCREEN_ID),
        )
    }

    @Suppress("UNUSED_PARAMETER")
    private fun inputTree(scale: Float, locale: Boolean): List<Mutation> = listOf(
        Mutation.Create(spec(SCREEN_ID, 0, 0, NodeKind.SCREEN)),
        Mutation.Create(
            spec(
                INPUT_ID,
                SCREEN_ID,
                0,
                NodeKind.INPUT,
                mapOf(
                    PropKey.VALUE to PropValue.Text("draft message"),
                    PropKey.ON_FOCUS to PropValue.Flag(true),
                    PropKey.ON_BLUR to PropValue.Flag(true),
                ),
            ),
        ),
        Mutation.Layout(SCREEN_ID, Frame(0f, 0f, VIEWPORT_WIDTH, VIEWPORT_HEIGHT)),
        Mutation.Layout(INPUT_ID, Frame(16f, 80f, 300f, 44f * scale)),
        Mutation.SetRoot(SCREEN_ID),
    )

    /** A 2 s clip, not autoplaying: the test plays and pauses it as a user would. */
    @Suppress("UNUSED_PARAMETER")
    private fun mediaTree(scale: Float, locale: Boolean): List<Mutation> = listOf(
        Mutation.Create(spec(SCREEN_ID, 0, 0, NodeKind.SCREEN)),
        Mutation.Create(
            spec(
                MEDIA_ID,
                SCREEN_ID,
                0,
                NodeKind.MEDIA,
                mapOf(
                    PropKey.MEDIA_SOURCE to PropValue.Text(clip().toURI().toString()),
                    PropKey.MEDIA_MUTED to PropValue.Flag(true),
                ),
            ),
        ),
        Mutation.Layout(SCREEN_ID, Frame(0f, 0f, VIEWPORT_WIDTH, VIEWPORT_HEIGHT)),
        Mutation.Layout(MEDIA_ID, Frame(0f, 0f, VIEWPORT_WIDTH, VIEWPORT_WIDTH * 9f / 16f)),
        Mutation.SetRoot(SCREEN_ID),
    )

    /** The 2 s clip at a quarter speed: 8 s of playback, room for a change while it plays. */
    private fun slowMediaTree(scale: Float, locale: Boolean): List<Mutation> = mediaTree(scale, locale).map { mutation ->
        if (mutation is Mutation.Create && mutation.node.id == MEDIA_ID) {
            Mutation.Create(
                mutation.node.copy(properties = mutation.node.properties + (PropKey.MEDIA_PLAYBACK_RATE to PropValue.Decimal(0.25))),
            )
        } else {
            mutation
        }
    }

    /** The media tree; at a grown font scale PHP also sends a new currentTime (a re-render that seeks). */
    private fun seekingMediaTree(scale: Float, locale: Boolean): List<Mutation> = mediaTree(scale, locale).map { mutation ->
        if (scale > 1f && mutation is Mutation.Create && mutation.node.id == MEDIA_ID) {
            Mutation.Create(
                mutation.node.copy(
                    properties = mutation.node.properties +
                        (PropKey.MEDIA_CURRENT_TIME to PropValue.Decimal(PHP_CURRENT_TIME_MS / 1_000.0)),
                ),
            )
        } else {
            mutation
        }
    }

    private fun clip(): File = File(context.cacheDir, "pam-remount-red-blue.mp4").also { file ->
        if (!file.isFile) {
            instrumentation.context.assets.open("pam-video/red-blue.mp4").use { input ->
                file.outputStream().use(input::copyTo)
            }
        }
    }

    /** Main thread. */
    private fun imeVisible(view: View): Boolean =
        Build.VERSION.SDK_INT >= Build.VERSION_CODES.R &&
            view.rootWindowInsets?.isVisible(WindowInsets.Type.ime()) == true

    private fun spec(
        id: Long,
        parent: Long,
        index: Int,
        kind: NodeKind,
        properties: Map<PropKey, PropValue> = emptyMap(),
    ): NodeSpec = NodeSpec(id = id, parent = parent, index = index, kind = kind, properties = properties)

    private fun <T> main(block: () -> T): T {
        var result: Result<T>? = null
        instrumentation.runOnMainSync { result = runCatching(block) }
        return result!!.getOrThrow()
    }

    private fun waitFor(timeoutMs: Long = 10_000, condition: () -> Boolean): Boolean {
        val until = SystemClock.uptimeMillis() + timeoutMs
        while (SystemClock.uptimeMillis() < until) {
            if (main(condition)) return true
            SystemClock.sleep(32)
        }
        return false
    }

    private fun awaitTrue(description: String, condition: () -> Boolean) {
        assertTrue("timed out: $description", waitFor(condition = condition))
    }

    /** Like [awaitTrue], with [trace] (read once it timed out) in the failure. */
    private fun awaitTrue(description: String, trace: () -> String, condition: () -> Boolean) {
        if (!waitFor(condition = condition)) throw AssertionError("timed out: $description\n${trace()}")
    }

    private fun waitFrames(count: Int) {
        repeat(count) {
            val latch = CountDownLatch(1)
            instrumentation.runOnMainSync { Choreographer.getInstance().postFrameCallback { latch.countDown() } }
            latch.await(1, TimeUnit.SECONDS)
        }
        instrumentation.waitForIdleSync()
    }

    private fun shell(command: String): String = shell(instrumentation, command)

    private fun awaitKeyboardDown() = awaitKeyboardDown(instrumentation)

    companion object {
        /** The system font scale before the class raised it ("null" when unset). */
        private var originalFontScale: String? = null

        /** The device's own configuration, which a rotation or display test puts back. */
        private var naturalConfiguration: Configuration? = null

        /**
         * Leaves the device as found before the next test class runs: the
         * font scale is restored and applied, the IME (restarted by that
         * change) has settled and the keyboard is down. Keyboard contracts
         * that run later met an IME still restarting and dropped their first
         * show request.
         */
        @JvmStatic
        @AfterClass
        fun restoreFontScale() {
            val original = originalFontScale ?: return
            originalFontScale = null
            val instrumentation = InstrumentationRegistry.getInstrumentation()
            val unset = original == "null" || original.isBlank()
            shell(instrumentation, if (unset) "settings delete system font_scale" else "settings put system font_scale $original")
            val expected = if (unset) 1f else original.toFloatOrNull() ?: 1f
            val until = SystemClock.uptimeMillis() + 10_000
            while (
                SystemClock.uptimeMillis() < until &&
                instrumentation.targetContext.applicationContext.resources.configuration.fontScale != expected
            ) {
                SystemClock.sleep(50)
            }
            // The IME process restarts for the change: give it time to bind
            // again before the next class asks for the keyboard.
            SystemClock.sleep(IME_RESTART_SETTLE_MS)
            awaitKeyboardDown(instrumentation)
        }

        private fun awaitKeyboardDown(instrumentation: android.app.Instrumentation) {
            val until = SystemClock.uptimeMillis() + 5_000
            while (
                SystemClock.uptimeMillis() < until &&
                shell(instrumentation, "dumpsys input_method").contains("mInputShown=true")
            ) {
                SystemClock.sleep(100)
            }
        }

        private fun shell(instrumentation: android.app.Instrumentation, command: String): String =
            android.os.ParcelFileDescriptor.AutoCloseInputStream(instrumentation.uiAutomation.executeShellCommand(command))
                .bufferedReader()
                .use { it.readText() }

        private const val IME_RESTART_SETTLE_MS = 1_500L
        private const val SCREEN_ID = 1L
        private const val SCROLLER_ID = 2L
        private const val CONTENT_ID = 3L
        private const val INPUT_ID = 4L
        private const val MEDIA_ID = 5L
        private const val ROW_BASE = 100L
        private const val TEXT_BASE = 1_000L
        private const val ROWS = 80
        private const val PAGES = 6
        private const val VIEWPORT_WIDTH = 320f
        private const val VIEWPORT_HEIGHT = 420f
        private const val TOLERANCE_PX = 3f
        private const val MEDIA_TOLERANCE_MS = 150
        private const val SLOW_MEDIA_START_MS = 600
        private const val PHP_CURRENT_TIME_MS = 500

        /** A 10-inch tablet: 1600x2560 px at 320 dpi is 800x1280 dp. */
        private const val TABLET_SIZE = "1600x2560"
        private const val TABLET_DENSITY = 320
        private const val TABLET_SMALLEST_WIDTH_DP = 600
    }
}
