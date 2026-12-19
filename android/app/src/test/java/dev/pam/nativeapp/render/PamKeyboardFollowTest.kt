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

    @Test fun aConfigurationHoldAbsorbsOnlyTheHideBeforeTheKeyboardReturns() {
        // Rotation, resize or remount: the restarted IME hides once.
        assertTrue(imeHideAbsorbedByHold(hold = true, returned = false))
        // It came back within the hold: the next hide is the user's (#909).
        assertFalse(imeHideAbsorbedByHold(hold = true, returned = true))
        // No hold: every hide is a close.
        assertFalse(imeHideAbsorbedByHold(hold = false, returned = false))
        assertFalse(imeHideAbsorbedByHold(hold = false, returned = true))
    }

    @Test fun thePinnedLastRowEndsFlushWithTheResizedViewport() {
        // 1500 px viewport, 12 px padding each side, a 220 px newest row.
        val offset = pinnedEndOffset(1500, 24, 220)
        assertEquals(1500 - 12, 12 + offset + 220)
        // A row taller than the viewport keeps its bottom on the edge too.
        assertEquals(-724, pinnedEndOffset(500, 24, 1200))
    }
}
