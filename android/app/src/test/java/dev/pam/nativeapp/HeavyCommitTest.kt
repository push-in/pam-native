package dev.pam.nativeapp

import dev.pam.nativeapp.protocol.Frame
import dev.pam.nativeapp.protocol.Mutation
import dev.pam.nativeapp.protocol.PropKey
import dev.pam.nativeapp.protocol.PropValue
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class HeavyCommitTest {
    private fun heavy(vararg batches: List<Mutation>) =
        isHeavyCommit(batches.toList(), threshold = 32) { it }

    /** One tick of the PHP state stream of the benchmark: a text, a bar and its layout. */
    private fun streamTick(tick: Int): List<Mutation> = listOf(
        Mutation.Update(10L, PropKey.TEXT, PropValue.Text("tick $tick")),
        Mutation.Update(11L, PropKey.WIDTH, PropValue.Decimal(tick.toDouble())),
        Mutation.Update(11L, PropKey.BACKGROUND_COLOR, PropValue.Integer(tick.toLong())),
        Mutation.Layout(11L, Frame(0f, 0f, tick.toFloat(), 4f)),
        Mutation.Layout(10L, Frame(0f, 8f, 100f, 20f)),
    )

    @Test
    fun smallBatchesOfAStreamPiledUpInOneFrameAreNotHeavy() {
        // 7 ticks of 5 mutations: 35 counted one by one, 5 distinct targets.
        assertFalse(heavy(*Array(7) { streamTick(it) }))
        assertFalse(heavy(*Array(100) { streamTick(it) }))
    }

    @Test
    fun manyDifferentPropertiesAreHeavyInOneBatchOrSpreadOverMany() {
        val texts = List(40) { Mutation.Update(100L + it, PropKey.TEXT, PropValue.Text("changed")) }
        assertTrue(heavy(texts))
        assertTrue(heavy(texts.subList(0, 20), texts.subList(20, 40)))
        assertFalse(heavy(texts.subList(0, 31)))
        assertTrue(heavy(texts.subList(0, 32)))
    }

    @Test
    fun theSamePropertyOnDifferentNodesOrDifferentPropertiesOnOneNodeCountApart() {
        val nodes = List(16) { Mutation.Update(200L + it, PropKey.TEXT, PropValue.Text("a")) }
        val keys = PropKey.entries.take(16).map { Mutation.Update(300L, it, null) }
        assertFalse(heavy(nodes, nodes, nodes))
        assertTrue(heavy(nodes, keys))
    }

    @Test
    fun structuralMutationsAlwaysCount() {
        val removes = List(16) { Mutation.Remove(400L) }
        val moves = List(16) { Mutation.Move(401L, 1L, it) }
        assertTrue(heavy(removes, moves))
        assertFalse(heavy(removes.subList(0, 15), moves))
        assertTrue(heavy(List(32) { Mutation.SetRoot(1L) }))
    }

    @Test
    fun repeatedLayoutsOfOneNodeCountOnce() {
        val layouts = List(40) { Mutation.Layout(500L, Frame(0f, 0f, it.toFloat(), 1f)) }
        assertFalse(heavy(layouts))
        assertTrue(heavy(List(32) { Mutation.Layout(600L + it, Frame(0f, 0f, 1f, 1f)) }))
    }

    @Test
    fun belowTheThresholdNothingIsInspected() {
        var reads = 0
        val batches = List(3) { List(10) { Mutation.Remove(1L) } }
        assertFalse(isHeavyCommit(batches, threshold = 32) { reads++; it })
        // One pass for the raw count only.
        assertEquals(batches.size, reads)
    }
}
