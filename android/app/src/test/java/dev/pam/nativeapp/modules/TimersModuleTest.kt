package dev.pam.nativeapp.modules

import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicReference
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class TimersModuleTest {
    private fun module() = TimersModule(threadSetup = {})

    private fun after(milliseconds: Long, timer: Long? = null): Map<String, WireValue> = buildMap {
        put("milliseconds", WireValue.Integer(milliseconds))
        timer?.let { put("timer", WireValue.Integer(it)) }
    }

    private class Result {
        val done = CountDownLatch(1)
        val status = AtomicReference<ModuleResultStatus>()
        val thread = AtomicReference<String>()
        val firedAt = AtomicReference<Long>()
        val completion = ModuleCompletion { status, _ ->
            this.status.set(status)
            thread.set(Thread.currentThread().name)
            firedAt.set(System.nanoTime())
            done.countDown()
        }
    }

    private fun TimersModule.call(method: String, values: Map<String, WireValue>): Result =
        Result().also { invoke(method, WireMap.encode(values), it.completion) }

    @Test
    fun noThreadUntilTheFirstTimer() {
        val timers = module()
        assertFalse(timers.threadStarted())
        assertEquals(ModuleResultStatus.SUCCESS, timers.call("cancel", mapOf("timer" to WireValue.Integer(1))).status.get())
        assertFalse("cancel must not start the thread", timers.threadStarted())
        timers.close()
    }

    @Test
    fun threadSetupRunsOnceOnTheTimerThread() {
        val setupThreads = java.util.Collections.synchronizedList(mutableListOf<String>())
        val timers = TimersModule(threadSetup = { setupThreads += Thread.currentThread().name })
        val first = timers.call("after", after(1))
        val second = timers.call("after", after(1))

        assertTrue(first.done.await(2, TimeUnit.SECONDS))
        assertTrue(second.done.await(2, TimeUnit.SECONDS))
        assertEquals(listOf(TimersModule.THREAD_NAME), setupThreads.toList())
        timers.close()
    }

    @Test
    fun aFailingThreadSetupStillFiresTimers() {
        val timers = TimersModule(threadSetup = { throw SecurityException("no priority change") })
        val result = timers.call("after", after(1))

        assertTrue(result.done.await(2, TimeUnit.SECONDS))
        assertEquals(ModuleResultStatus.SUCCESS, result.status.get())
        timers.close()
    }

    @Test
    fun firesOnItsOwnThreadWhileTheCallingThreadIsBlocked() {
        val timers = module()
        val armed = CountDownLatch(1)
        val release = CountDownLatch(1)
        val result = AtomicReference<Result>()
        val started = AtomicReference<Long>()
        // The "main" thread arms an 8 ms timer and then stays busy for 300 ms,
        // like a long Choreographer#doFrame; the timer must not wait for it.
        val busy = Thread({
            started.set(System.nanoTime())
            result.set(timers.call("after", after(8, timer = 1)))
            armed.countDown()
            release.await(5, TimeUnit.SECONDS)
        }, "busy-main")
        busy.start()
        assertTrue(armed.await(5, TimeUnit.SECONDS))
        val fired = result.get()
        assertTrue("timer did not fire while the caller was busy", fired.done.await(250, TimeUnit.MILLISECONDS))
        release.countDown()
        busy.join()

        assertEquals(ModuleResultStatus.SUCCESS, fired.status.get())
        assertEquals(TimersModule.THREAD_NAME, fired.thread.get())
        assertNotEquals("busy-main", fired.thread.get())
        val elapsedMillis = TimeUnit.NANOSECONDS.toMillis(fired.firedAt.get() - started.get())
        assertTrue("fired after $elapsedMillis ms", elapsedMillis in 8L..200L)
        timers.close()
    }

    @Test
    fun cancelRemovesThePendingTimerAndItNeverSucceeds() {
        val timers = module()
        val waiting = timers.call("after", after(150, timer = 7))
        assertEquals(1, timers.queuedTimers())

        val cancel = timers.call("cancel", mapOf("timer" to WireValue.Integer(7)))

        assertEquals(ModuleResultStatus.SUCCESS, cancel.status.get())
        assertEquals(ModuleResultStatus.FAILURE, waiting.status.get())
        assertEquals("cancelled timer left in the queue", 0, timers.queuedTimers())
        waiting.status.set(null)
        Thread.sleep(300)
        assertEquals("cancelled timer completed again", null, waiting.status.get())
        timers.close()
    }

    @Test
    fun rearmingAnIdReplacesTheEarlierTimer() {
        val timers = module()
        val first = timers.call("after", after(5_000, timer = 3))
        val second = timers.call("after", after(10, timer = 3))

        assertTrue(second.done.await(2, TimeUnit.SECONDS))
        assertEquals(ModuleResultStatus.SUCCESS, second.status.get())
        // Checked long before the replaced timer's deadline: it must have left the queue, not wait to wake the thread.
        assertEquals("replaced timer still queued", 0, timers.queuedTimers())
        assertEquals("replaced timer fired", 1L, first.done.count)
        timers.close()
    }

    @Test
    fun closeStopsTheThreadAndPendingTimersNeverFire() {
        val timers = module()
        val waiting = timers.call("after", after(100, timer = 9))
        assertTrue(timers.threadStarted())

        timers.close()

        assertTrue("timer thread still running after close", timers.awaitThreadExit(2_000))
        Thread.sleep(200)
        assertEquals("pending timer fired after close", 1L, waiting.done.count)
        assertEquals(ModuleResultStatus.FAILURE, timers.call("after", after(1)).status.get())
    }

    @Test
    fun unknownMethodsAndMissingIdsFail() {
        val timers = module()
        assertEquals(ModuleResultStatus.FAILURE, timers.call("sleep", emptyMap()).status.get())
        assertEquals(ModuleResultStatus.FAILURE, timers.call("cancel", emptyMap()).status.get())
        timers.close()
    }
}
