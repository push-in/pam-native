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

    @Test fun aRestartThatShowsAndHidesTwiceIsNotTakenForAClose() {
        // ime-timings-font-scale-api30 of #373: up at +173, hidden at +454,
        // up at +635, hidden at +680, up for good at +992.
        val settle = ImeHoldSettle(settledMs = 500)
        settle.holdStarted(now = 0, imeVisible = false)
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
        val settle = ImeHoldSettle(settledMs = 500)
        settle.shown(-5_000)
        settle.holdStarted(now = 0, imeVisible = true)
        assertFalse("a hide right after the change is the restart's", settle.hidden(8))
        settle.shown(300)
        settle.holdStarted(now = 1_000, imeVisible = true)
        // Up for 700 ms, but a second change (a fold's density after its
        // size) may restart the IME again: it settles from that change.
        assertFalse(settle.settled(1_400))
        assertTrue("closed 600 ms after the last change", settle.hidden(1_600))
    }

    @Test fun aHiddenKeyboardHasNotSettled() {
        val settle = ImeHoldSettle(settledMs = 500)
        settle.holdStarted(now = 0, imeVisible = false)
        assertFalse(settle.settled(10_000))
        assertFalse(settle.hidden(10_000))
    }

    @Test fun thePinnedLastRowEndsFlushWithTheResizedViewport() {
        // 1500 px viewport, 12 px padding each side, a 220 px newest row.
        val offset = pinnedEndOffset(1500, 24, 220)
        assertEquals(1500 - 12, 12 + offset + 220)
        // A row taller than the viewport keeps its bottom on the edge too.
        assertEquals(-724, pinnedEndOffset(500, 24, 1200))
    }
}
