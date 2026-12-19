package dev.pam.nativeapp.render

import org.junit.Assert.assertEquals
import org.junit.Test

class PamScrollPagingTest {
    @Test
    fun pagingMovesAtMostOnePageFromGestureOrigin() {
        assertEquals(800, pamOnePageTarget(400, 1_480, 5_000, 400, 2_000))
    }

    @Test
    fun pagingUsesDisplacementWhenVelocityIsLow() {
        assertEquals(1_200, pamOnePageTarget(800, 900, 0, 400, 2_000))
        assertEquals(800, pamOnePageTarget(800, 840, 0, 400, 2_000))
    }

    @Test
    fun pagingClampsToPartialFinalPage() {
        assertEquals(1_850, pamOnePageTarget(1_600, 1_850, 1_000, 400, 1_850))
    }

    @Test
    fun nonPagingExtentPreservesClampedPosition() {
        assertEquals(600, pamOnePageTarget(0, 900, 0, 0, 600))
    }

    @Test
    fun flingPagesFromThePageTheGestureStartedOn() {
        // Dragged 700 px of a 1000 px page before the fling: one page, not two.
        assertEquals(1_000, pamOnePageTarget(0, 700, 4_000, 1_000, 4_000))
    }

    @Test
    fun aTapThatCatchesASettlingPagerRestsOnTheNearestPage() {
        // Caught at 60% of the way to page 1 (of 1000 px pages): page 1, not
        // one page back from it.
        assertEquals(1_000, pamOnePageTarget(600, 600, 0, 1_000, 4_000))
        assertEquals(1_000, pamOnePageTarget(820, 820, 0, 1_000, 4_000))
        // Caught at 40%: back to page 0.
        assertEquals(0, pamOnePageTarget(400, 400, 0, 1_000, 4_000))
        // A small drag after the catch still rests on the nearest page.
        assertEquals(1_000, pamOnePageTarget(450, 550, 0, 1_000, 4_000))
    }

    @Test
    fun aGestureFromBetweenPagesMovesToTheNextBoundaryInItsDirection() {
        // Caught at 0.6 pages: a drag on to 0.9 rests on page 1, not page 2.
        assertEquals(1_000, pamOnePageTarget(600, 900, 0, 1_000, 4_000))
        // A drag back to 0.3, or a fling back, rests on page 0.
        assertEquals(0, pamOnePageTarget(600, 300, 0, 1_000, 4_000))
        assertEquals(0, pamOnePageTarget(600, 560, -2_000, 1_000, 4_000))
        // From 1.4 pages a forward fling ends on page 2, a backward one on page 1.
        assertEquals(2_000, pamOnePageTarget(1_400, 1_450, 2_000, 1_000, 4_000))
        assertEquals(1_000, pamOnePageTarget(1_400, 1_350, -2_000, 1_000, 4_000))
    }

    @Test
    fun aSecondSwipeThatCatchesTheSettlingPagerStillMovesOnePage() {
        // Swiping twice in a row: the second swipe catches the pager in the
        // last part of its way to page 1 and goes on to page 2, never back
        // against the finger to page 1.
        assertEquals(2_000, pamOnePageTarget(850, 1_050, 2_000, 1_000, 4_000))
        assertEquals(2_000, pamOnePageTarget(950, 1_130, 2_000, 1_000, 4_000))
        assertEquals(2_000, pamOnePageTarget(900, 1_100, 0, 1_000, 4_000))
        // The same backwards: caught on its way back to page 1, a fling back ends on page 0.
        assertEquals(0, pamOnePageTarget(1_100, 870, -2_000, 1_000, 4_000))
    }

    @Test
    fun aTapOnAPartialFinalPageStaysThere() {
        // At rest at the end of 2.5 pages (max scroll 1.5 pages), a tap used
        // to pull the pager back to page 1.
        assertEquals(1_500, pamOnePageTarget(1_500, 1_500, 0, 1_000, 1_500))
        assertEquals(1_000, pamOnePageTarget(1_500, 1_200, 0, 1_000, 1_500))
        // Less than half a page past the last boundary is still the end.
        assertEquals(1_400, pamOnePageTarget(1_400, 1_400, 0, 1_000, 1_400))
        assertEquals(1_400, pamOnePageTarget(1_400, 1_320, 0, 1_000, 1_400))
        assertEquals(1_000, pamOnePageTarget(1_400, 1_100, 0, 1_000, 1_400))
    }

    @Test
    fun longAnimatedScrollJumpsToOneViewportFromTheTarget() {
        // Two viewports or less: glide the whole way.
        assertEquals(1_000, longGlideStart(current = 1_000, target = 0, viewport = 800))
        // Far below the top: start one screen above the target.
        assertEquals(800, longGlideStart(current = 160_000, target = 0, viewport = 800))
        // Far above the end: start one screen before it.
        assertEquals(49_200, longGlideStart(current = 0, target = 50_000, viewport = 800))
        assertEquals(5_000, longGlideStart(current = 5_000, target = 0, viewport = 0))
    }
}
