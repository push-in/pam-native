package dev.pam.nativeapp.render

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class PamSurfaceHandoffTest {
    private val scheduled = mutableListOf<Pair<Runnable, Long>>()
    private val handoff = PamSurfaceHandoff(
        schedule = { task, delayMs -> scheduled += task to delayMs },
        unschedule = { task -> scheduled.removeAll { it.first === task } },
    )
    private val created = mutableListOf<String>()

    @Test fun nothingReleasingCreatesAtOnce() {
        handoff.whenFree(buffered = true) { created += "buffered" }
        handoff.whenFree(buffered = false) { created += "platform" }
        assertEquals(listOf("buffered", "platform"), created)
        assertFalse(handoff.pending)
    }

    @Test fun aBufferedPlayerWaitsForTheMediaPlayerDiscard() {
        val released = handoff.platformReleasing()
        handoff.whenFree(buffered = true) { created += "buffered" }
        assertEquals(emptyList<String>(), created)
        assertTrue(handoff.pending)
        released()
        assertEquals(listOf("buffered"), created)
        assertFalse(handoff.pending)
    }

    @Test fun aMediaPlayerWaitsForTheBufferedRelease() {
        val released = handoff.bufferedReleasing()
        handoff.whenFree(buffered = false) { created += "platform" }
        assertEquals(emptyList<String>(), created)
        released()
        assertEquals(listOf("platform"), created)
        assertTrue("the fallback goes with the release", scheduled.isEmpty())
    }

    /** MediaPlayers of one view are serialized on one executor: no wait after a prepared one. */
    @Test fun aMediaPlayerDoesNotWaitForAnotherMediaPlayer() {
        handoff.platformReleasing()
        handoff.whenFree(buffered = false) { created += "platform" }
        assertEquals(listOf("platform"), created)
    }

    /**
     * A MediaPlayer given up while still being created is discarded only
     * after its creation returns to the main thread: the next MediaPlayer's
     * surface task would reach the executor first, so it waits too.
     */
    @Test fun aMediaPlayerWaitsForAGivenUpCreation() {
        val creation = handoff.creationReleasing()
        handoff.whenFree(buffered = false) { created += "platform" }
        assertEquals(emptyList<String>(), created)
        assertTrue(handoff.pending)
        creation()
        assertEquals(listOf("platform"), created)
        creation()
        handoff.whenFree(buffered = false) { created += "again" }
        assertEquals("reported twice, it counts once", listOf("platform", "again"), created)
    }

    @Test fun aBufferedPlayerWaitsForAGivenUpCreation() {
        val creation = handoff.creationReleasing()
        val prepared = handoff.platformReleasing()
        handoff.whenFree(buffered = true) { created += "buffered" }
        prepared()
        assertEquals(emptyList<String>(), created)
        creation()
        assertEquals(listOf("buffered"), created)
    }

    @Test fun aBufferedPlayerWaitsForEveryPendingRelease() {
        val platform = handoff.platformReleasing()
        val buffered = handoff.bufferedReleasing()
        handoff.whenFree(buffered = true) { created += "buffered" }
        buffered()
        assertEquals(emptyList<String>(), created)
        platform()
        assertEquals(listOf("buffered"), created)
    }

    /** A quick A → B → A swap: only the last request connects, once. */
    @Test fun onlyTheLastWaitingCreationRuns() {
        val released = handoff.bufferedReleasing()
        handoff.whenFree(buffered = false) { created += "first" }
        handoff.cancel()
        val second = handoff.platformReleasing()
        handoff.whenFree(buffered = true) { created += "last" }
        released()
        assertEquals(emptyList<String>(), created)
        second()
        assertEquals(listOf("last"), created)
        second()
        released()
        assertEquals("a release reported twice counts once", listOf("last"), created)
    }

    /** A newer request replaces a waiting one even when it can run at once. */
    @Test fun aNewerRequestThatRunsAtOnceDropsTheWaitingOne() {
        val platform = handoff.platformReleasing()
        handoff.whenFree(buffered = true) { created += "buffered" }
        handoff.whenFree(buffered = false) { created += "platform" }
        assertEquals(listOf("platform"), created)
        platform()
        assertEquals("the replaced request never runs", listOf("platform"), created)
        assertFalse(handoff.pending)
    }

    /** A MediaPlayer discard reported twice must not cancel out another one still pending. */
    @Test fun aDoubleReportedDiscardDoesNotHideAnotherPendingOne() {
        val first = handoff.platformReleasing()
        first()
        first()
        val other = handoff.platformReleasing()
        handoff.whenFree(buffered = true) { created += "buffered" }
        assertEquals(emptyList<String>(), created)
        other()
        assertEquals(listOf("buffered"), created)
    }

    @Test fun cancelDropsTheWaitingCreation() {
        val released = handoff.bufferedReleasing()
        handoff.whenFree(buffered = false) { created += "platform" }
        handoff.cancel()
        released()
        assertEquals(emptyList<String>(), created)
        assertFalse(handoff.pending)
    }

    @Test fun aBufferedPlayerThatNeverReportsItsReleaseFreesTheSurfaceAfterTheTimeout() {
        val released = handoff.bufferedReleasing()
        handoff.whenFree(buffered = false) { created += "platform" }
        assertEquals(1, scheduled.size)
        assertEquals(PamSurfaceHandoff.BUFFERED_RELEASE_TIMEOUT_MS, scheduled.single().second)
        scheduled.single().first.run()
        assertEquals(listOf("platform"), created)
        released()
        handoff.whenFree(buffered = true) { created += "buffered" }
        assertEquals("the late report does not go below zero", listOf("platform", "buffered"), created)
    }
}
