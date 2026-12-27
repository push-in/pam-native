package dev.pam.nativeapp.render

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class PamHeadInsertAnchorTest {
    @Test
    fun rowsPrependedAboveTheFirstVisibleRowNeedNoExtraAnchor() {
        // RecyclerView keeps its first visible child in place by itself.
        assertNull(headInsertAnchor(listOf(1L, 2L, 3L), listOf(-2L, -1L, 1L, 2L, 3L), firstVisible = 0))
    }

    @Test
    fun rowsInsertedRightAfterAVisibleHeaderAnchorTheFollowingRow() {
        // [header, a, b] -> [header, x, y, a, b] with the header on screen.
        assertEquals(10L, headInsertAnchor(listOf(99L, 10L, 11L), listOf(99L, 1L, 2L, 10L, 11L), firstVisible = 0))
        // Two leading rows (header, loader).
        assertEquals(10L, headInsertAnchor(listOf(98L, 99L, 10L), listOf(98L, 99L, 1L, 10L), firstVisible = 0))
    }

    @Test
    fun insertsAwayFromTheHeadOrBelowTheViewportAreLeftAlone() {
        assertNull(headInsertAnchor(listOf(1L, 2L, 3L), listOf(1L, 2L, 3L, 4L), firstVisible = 0))
        val previous = (1L..20L).toList()
        val next = previous.take(10) + listOf(100L) + previous.drop(10)
        assertNull(headInsertAnchor(previous, next, firstVisible = 8))
        assertNull(headInsertAnchor(previous, next, firstVisible = -1))
    }

    @Test
    fun anInvertedListOnItsNewestRowFollowsTheRowThatBecomesTheNewest() {
        val history = listOf(40L, 39L, 38L)
        // Received, a burst, replaced (optimistic -> server id), newest deleted.
        assertTrue(keepsNewestRow(history, listOf(41L) + history, restingAtNewest = true))
        assertTrue(keepsNewestRow(history, listOf(43L, 42L, 41L) + history, restingAtNewest = true))
        assertTrue(keepsNewestRow(listOf(-1L) + history, listOf(41L) + history, restingAtNewest = true))
        assertTrue(keepsNewestRow(history, history.drop(1), restingAtNewest = true))
    }

    @Test
    fun theSameNewestRowOrAReaderInTheHistoryIsLeftAlone() {
        val history = listOf(40L, 39L, 38L)
        assertFalse(keepsNewestRow(history, listOf(41L) + history, restingAtNewest = false))
        // Older rows paged in at the far end, or the newest re-measured.
        assertFalse(keepsNewestRow(history, history + listOf(37L, 36L), restingAtNewest = true))
        assertFalse(keepsNewestRow(history, history, restingAtNewest = true))
        assertFalse(keepsNewestRow(emptyList(), listOf(1L), restingAtNewest = true))
        assertFalse(keepsNewestRow(history, emptyList(), restingAtNewest = true))
    }
}
