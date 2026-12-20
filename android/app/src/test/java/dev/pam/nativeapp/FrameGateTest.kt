package dev.pam.nativeapp

import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class FrameGateTest {
    @Test
    fun holdsWorkUntilTheGateOpens() {
        val gate = FrameGate(limitMillis = 60_000L)
        val ran = CountDownLatch(1)
        val thread = gate.after("frame-gate-test") { ran.countDown() }

        assertFalse("Work waits for the first frame", ran.await(200, TimeUnit.MILLISECONDS))
        gate.open()
        assertTrue(ran.await(5, TimeUnit.SECONDS))
        thread.join(5_000)
        assertEquals("frame-gate-test", thread.name)
        assertTrue(thread.isDaemon)
    }

    @Test
    fun workAfterTheGateOpenedRunsAtOnce() {
        val gate = FrameGate(limitMillis = 60_000L)
        gate.open()
        val ran = CountDownLatch(1)
        gate.after("frame-gate-test") { ran.countDown() }

        assertTrue(ran.await(5, TimeUnit.SECONDS))
    }

    @Test
    fun aProcessThatNeverDrawsStillRunsTheWork() {
        val gate = FrameGate(limitMillis = 100L)
        val ran = CountDownLatch(1)
        gate.after("frame-gate-test") { ran.countDown() }

        assertTrue("The limit releases the work without a frame", ran.await(5, TimeUnit.SECONDS))
    }

    @Test
    fun anInterruptedWaitStillRunsTheWork() {
        val gate = FrameGate(limitMillis = 60_000L)
        val ran = CountDownLatch(1)
        val thread = gate.after("frame-gate-test") { ran.countDown() }
        thread.interrupt()

        assertTrue(ran.await(5, TimeUnit.SECONDS))
    }
}
