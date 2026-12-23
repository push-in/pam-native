package dev.pam.nativeapp.render

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class PamKeyboardFollowTest {
    @Test fun aClosingKeyboardReachesZeroOnlyWhenItsAnimationEnds() {
        assertEquals(640, imeAnimationFrameInset(640, 991))
        assertEquals(1, imeAnimationFrameInset(0, 12))
        assertEquals(0, imeAnimationFrameInset(0, 0))
        assertEquals(0, imeAnimationFrameInset(-3, 0))
    }

    @Test fun observersSeeAClosingKeyboardHiddenAtOnceAndAnOpeningOneOnceItIsUp() {
        assertEquals(0, publishedImeDuringAnimation(target = 0, previous = 991))
        assertEquals(0, publishedImeDuringAnimation(target = 991, previous = 0))
        assertEquals(991, publishedImeDuringAnimation(target = 1020, previous = 991))
    }

    @Test fun aVisibleKeyboardWithoutAnInsetIsNotAClosedOne() {
        // Docked to floating (Gboard "Floating") or to fullscreen (extract
        // mode in landscape): the inset drops to 0, the IME is still up.
        assertEquals(0, visibleImeInset(rawInset = 0, visible = true))
        assertFalse(imeClosed(wasVisible = true, visible = true))
        // The user closing it, docked or floating.
        assertTrue(imeClosed(wasVisible = true, visible = false))
        // Opening, or nothing to close.
        assertFalse(imeClosed(wasVisible = false, visible = true))
        assertFalse(imeClosed(wasVisible = false, visible = false))
    }

    @Test fun aConfigurationHoldAbsorbsOnlyHidesBeforeTheKeyboardSettles() {
        // Rotation, resize or remount: the restarting IME's own hide.
        assertTrue(imeHideAbsorbedByHold(hold = true, settled = false))
        // It had stayed up: that hide is the user's (#909).
        assertFalse(imeHideAbsorbedByHold(hold = true, settled = true))
        // No hold: every hide is a close.
        assertFalse(imeHideAbsorbedByHold(hold = false, settled = false))
        assertFalse(imeHideAbsorbedByHold(hold = false, settled = true))
    }

    /** The docked keyboard's height in the API 36 runs (px). */
    private val docked = 883

    /** A settle tracker whose keyboard was last up docked, [docked] px, before the hold. */
    private fun dockedBeforeTheHold(): ImeHoldSettle = ImeHoldSettle(settledMs = 500).apply {
        changed(now = -5_000, visible = true, inset = docked, holding = false)
    }

    /** Shows the keyboard docked at [now] under a hold. */
    private fun ImeHoldSettle.shown(now: Long) {
        changed(now, visible = true, inset = docked, holding = true)
    }

    /** Hides the keyboard at [now] under a hold: whether it was a close. */
    private fun ImeHoldSettle.hidden(now: Long): Boolean = changed(now, visible = false, inset = 0, holding = true)

    @Test fun aRestartThatShowsAndHidesTwiceIsNotTakenForAClose() {
        // ime-timings-font-scale-api30 of #373: up at +173, hidden at +454,
        // up at +635, hidden at +680, up for good at +992.
        val settle = ImeHoldSettle(settledMs = 500)
        settle.holdStarted(now = 0)
        settle.shown(173)
        assertFalse("281 ms up is still the restart", settle.hidden(454))
        settle.shown(635)
        assertFalse("45 ms up is still the restart", settle.hidden(680))
        settle.shown(992)
        assertFalse(settle.settled(1_491))
        assertTrue(settle.settled(1_492))
        assertTrue("closed after it settled", settle.hidden(1_700))
    }

    @Test fun aKeyboardThatNeverHidSettlesFromTheStartOfTheHold() {
        // A resize (ime-timings-resize): the IME stays up across the change.
        val settle = dockedBeforeTheHold()
        settle.holdStarted(now = 0)
        assertFalse("a hide right after the change is the restart's", settle.hidden(8))
        settle.shown(300)
        settle.holdStarted(now = 1_000)
        // Up for 700 ms, but a second change (a fold's density after its
        // size) may restart the IME again: it settles from that change.
        assertFalse(settle.settled(1_400))
        assertTrue("closed 600 ms after the last change", settle.hidden(1_600))
    }

    @Test fun aKeyboardLeftUpAcrossARemountSettlesFromTheRebuiltEditorsConnection() {
        // CI run 50624815102 (API 30, font scale): the keyboard stayed up
        // across the remount; the rebuilt editor took the focus 1.2 s into
        // the hold and the restarting Gboard hid 233 ms later. Counted from
        // the start of the hold, that hide read as the user's close.
        val settle = dockedBeforeTheHold()
        settle.holdStarted(now = 0)
        assertTrue("from the hold alone, it reads as settled", settle.settled(1_200))
        settle.holdStarted(now = 1_200) // the IME serves the rebuilt editor
        assertFalse("the restart's hide is absorbed", settle.hidden(1_433))
        settle.shown(1_600)
        assertTrue("a close once it is back for good", settle.hidden(2_100))
    }

    @Test fun aDockedKeyboardVisibleWithoutItsHeightHasNotComeBack() {
        // Run 50860892182 (main b1da51d4, API 36, tablet): the app had both
        // changes by +140 and the rebuilt editor's connection at +332; the
        // Gboard read visible at +403 with no inset (its window not laid out
        // for the new display) and hid at +917 when it took its own density
        // change, 514 ms later; it came back docked at +1221.
        val settle = dockedBeforeTheHold()
        settle.holdStarted(now = 0)
        assertFalse(settle.hidden(8))
        settle.holdStarted(now = 140)
        settle.holdStarted(now = 332)
        settle.changed(403, visible = true, inset = 0, holding = true)
        assertFalse("not up while it has no height", settle.settled(917))
        assertEquals("checked again until it is", -1L, settle.msUntilSettled(917))
        assertFalse("the restart's hide, not a close", settle.hidden(917))
        settle.changed(1_221, visible = true, inset = 670, holding = true)
        assertEquals(500L, settle.msUntilSettled(1_221))
        assertTrue("a close once it is back with its height", settle.hidden(1_800))
    }

    @Test fun aDockedKeyboardThatLostItsHeightUnderTheHoldSettlesWhenItIsBack() {
        // Run 50850672892 (pn#392, attempt 3, API 36, tablet): up with
        // 1034 px at +6, hidden at +94, the second change at +191, the
        // connection at +315, visible without a height at +345, hidden at
        // +859 (514 ms later), back with 640 px at +1568.
        val settle = dockedBeforeTheHold()
        settle.holdStarted(now = 0)
        settle.changed(6, visible = true, inset = 1_034, holding = true)
        assertFalse(settle.hidden(94))
        settle.holdStarted(now = 191)
        settle.holdStarted(now = 315)
        settle.changed(345, visible = true, inset = 0, holding = true)
        assertFalse(settle.hidden(859))
        settle.changed(1_568, visible = true, inset = 640, holding = true)
        assertFalse(settle.settled(2_067))
        assertTrue(settle.hidden(2_068))
    }

    @Test fun aKeyboardCoveringOnlyTheNavigationBarHasNotComeBack() {
        // pam-native#404 (API 30, tablet; #1016): the changes at +316 and
        // +658, the rebuilt editor's connection at +897; the restarting
        // Gboard read visible with 96 px, the navigation bar's height, at
        // +973, +1665 and +1870, hid at +1329 and +1700, came back with
        // 770 px at +2231 and hid once more at +2389. Counted from the
        // 96 px, that last hide read as the user's close.
        val bars = 96
        val settle = ImeHoldSettle(settledMs = 500).apply {
            changed(now = -41, visible = true, inset = 867, holding = false, bars = bars)
        }
        settle.holdStarted(now = 316)
        settle.holdStarted(now = 658)
        settle.holdStarted(now = 897)
        settle.changed(973, visible = true, inset = bars, holding = true, bars = bars)
        assertEquals("not up with only the bar", -1L, settle.msUntilSettled(1_329))
        assertFalse(settle.changed(1_329, visible = false, inset = 0, holding = true, bars = bars))
        settle.changed(1_665, visible = true, inset = bars, holding = true, bars = bars)
        assertFalse(settle.changed(1_700, visible = false, inset = 0, holding = true, bars = bars))
        settle.changed(1_870, visible = true, inset = bars, holding = true, bars = bars)
        settle.changed(2_231, visible = true, inset = 770, holding = true, bars = bars)
        assertFalse("up only since +2231", settle.settled(2_389))
        assertFalse("the restart's hide, not a close", settle.changed(2_389, visible = false, inset = 0, holding = true, bars = bars))
        settle.changed(2_700, visible = true, inset = 770, holding = true, bars = bars)
        assertFalse(settle.settled(3_199))
        assertTrue(settle.settled(3_200))
        assertTrue("a close once it is back above the bar", settle.changed(3_300, visible = false, inset = 0, holding = true, bars = bars))
    }

    @Test fun theKeyboardHeightIsTheInsetAboveTheBars() {
        assertEquals(674, imeHeightAboveBars(inset = 770, bars = 96))
        assertEquals(0, imeHeightAboveBars(inset = 96, bars = 96))
        assertEquals("an animation frame below the bar", 0, imeHeightAboveBars(inset = 40, bars = 96))
        assertEquals("gesture navigation or no bar", 770, imeHeightAboveBars(inset = 770, bars = 0))
        assertEquals(770, imeHeightAboveBars(inset = 770, bars = -1))
    }

    @Test fun aDockedKeyboardDroppingItsHeightWhileVisibleSettlesAgainFromItsReturn() {
        val settle = dockedBeforeTheHold()
        settle.holdStarted(now = 0)
        settle.changed(400, visible = true, inset = 0, holding = true)
        settle.changed(450, visible = true, inset = docked, holding = true)
        assertFalse(settle.settled(900))
        assertFalse("up 450 ms since its height came back", settle.hidden(900))
    }

    @Test fun aDockedKeyboardChangingItsHeightKeepsSettlingFromWhenItCameBack() {
        // A suggestion strip or a new layout resizes the keyboard while it is
        // up: still the same keyboard, so the settle keeps its start.
        val settle = dockedBeforeTheHold()
        settle.holdStarted(now = 0)
        settle.changed(100, visible = true, inset = docked, holding = true)
        settle.changed(400, visible = true, inset = 700, holding = true)
        assertTrue("up since +100", settle.settled(600))
        assertTrue("a close", settle.hidden(650))
    }

    @Test fun aNewConnectionWhileTheDockedKeyboardHasNoHeightDoesNotStartTheSettle() {
        // The rebuilt editor's connection may come after the IME reads visible
        // with no inset: the keyboard is still not up.
        val settle = dockedBeforeTheHold()
        settle.holdStarted(now = 0)
        settle.changed(300, visible = true, inset = 0, holding = true)
        settle.holdStarted(now = 332)
        assertEquals(-1L, settle.msUntilSettled(900))
        assertFalse("the restart's hide, not a close", settle.hidden(900))
    }

    @Test fun aFloatingKeyboardIsUpWhileVisible() {
        // Gboard "Floating" reserves no area of the window, also outside a
        // hold: the hold counts it up from when it is visible, as before #993.
        val settle = ImeHoldSettle(settledMs = 500)
        settle.changed(-5_000, visible = true, inset = docked, holding = false)
        settle.changed(-4_000, visible = true, inset = 0, holding = false) // docked to floating
        settle.holdStarted(now = 0)
        assertFalse("the restart's hide", settle.changed(100, visible = false, inset = 0, holding = true))
        settle.changed(300, visible = true, inset = 0, holding = true)
        assertTrue(settle.settled(800))
        assertTrue("a close", settle.changed(900, visible = false, inset = 0, holding = true))
    }

    @Test fun aHiddenKeyboardHasNotSettled() {
        val settle = ImeHoldSettle(settledMs = 500)
        settle.holdStarted(now = 0)
        assertFalse(settle.settled(10_000))
        assertFalse(settle.hidden(10_000))
    }

    @Test fun theHoldWaitsForARestartingKeyboardToSettle() {
        // CI run 50617153203 (API 30, tablet): the hold reached its 2 s at
        // +2000 with the Gboard up for good only since +1857; it settles at
        // +2357. Deadline: 2 s + 1.5 s from the remount.
        val settle = ImeHoldSettle(settledMs = 500)
        settle.holdStarted(now = 0)
        settle.shown(1_857)
        assertEquals(357L, settle.msUntilSettled(2_000))
        assertEquals(357L, configurationHoldExtensionMs(true, settle.msUntilSettled(2_000), now = 2_000, deadline = 3_500))
        assertEquals("settled: the hold ends", 0L, configurationHoldExtensionMs(true, settle.msUntilSettled(2_357), now = 2_357, deadline = 3_500))
    }

    @Test fun aKeyboardStillDownIsCheckedAgainUntilTheDeadline() {
        val settle = ImeHoldSettle(settledMs = 500)
        settle.holdStarted(now = 0)
        assertEquals(-1L, settle.msUntilSettled(2_000))
        assertEquals(500L, configurationHoldExtensionMs(true, -1, now = 2_000, deadline = 3_500))
        assertEquals("never past the deadline", 300L, configurationHoldExtensionMs(true, -1, now = 3_200, deadline = 3_500))
        assertEquals(200L, configurationHoldExtensionMs(true, 450, now = 3_300, deadline = 3_500))
        assertEquals(0L, configurationHoldExtensionMs(true, -1, now = 3_500, deadline = 3_500))
    }

    @Test fun aHoldWithoutAKeyboardOrWithASettledOneEndsOnTime() {
        assertEquals("no keyboard was open (or the user closed it)", 0L, configurationHoldExtensionMs(false, -1, now = 2_000, deadline = 3_500))
        assertEquals(0L, configurationHoldExtensionMs(false, 300, now = 2_000, deadline = 3_500))
        val settle = dockedBeforeTheHold()
        settle.holdStarted(now = 0)
        assertEquals("up since the change, never hid", 0L, configurationHoldExtensionMs(true, settle.msUntilSettled(2_000), now = 2_000, deadline = 3_500))
    }

    @Test fun thePinnedLastRowEndsFlushWithTheResizedViewport() {
        // 1500 px viewport, 12 px padding each side, a 220 px newest row.
        val offset = pinnedEndOffset(1500, 24, 220)
        assertEquals(1500 - 12, 12 + offset + 220)
        // A row taller than the viewport keeps its bottom on the edge too.
        assertEquals(-724, pinnedEndOffset(500, 24, 1200))
    }
}
