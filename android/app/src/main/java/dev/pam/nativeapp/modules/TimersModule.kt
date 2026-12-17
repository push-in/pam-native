package dev.pam.nativeapp.modules

import android.os.Process
import dev.pam.nativeapp.PamTrace
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.ScheduledFuture
import java.util.concurrent.ScheduledThreadPoolExecutor
import java.util.concurrent.ThreadFactory
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean

/**
 * PHP timers (`Timers::timeout` / `interval`).
 *
 * Timers fire on a dedicated thread, not on the main looper: the main thread
 * spends most of a state stream inside `Choreographer#doFrame`, so a main-looper
 * timer armed for 8 ms fired after 34-41 ms (board #730/#797). Completing a
 * timer only hands a result to the PHP worker; mounting stays on the main
 * thread, on vsync.
 *
 * The thread is created on the first timer and parks in the executor's delay
 * queue while nothing is pending, so an app without timers has no thread and an
 * idle app has nothing woken by this module.
 */
internal class TimersModule(
    private val threadSetup: () -> Unit = ::raiseToDisplayPriority,
) : NativeModule, AutoCloseable {
    private val closed = AtomicBoolean()
    private val pending = ConcurrentHashMap<Long, Pending>()
    private val lock = Any()
    private var executor: ScheduledThreadPoolExecutor? = null

    private class Pending(val completion: ModuleCompletion) {
        @Volatile var future: ScheduledFuture<*>? = null
    }

    override fun invoke(
        method: String,
        payload: ByteArray,
        completion: ModuleCompletion,
    ) {
        if (method != "after" && method != "cancel") {
            completion.complete(
                ModuleResultStatus.FAILURE,
                "Unknown timers method $method".toByteArray(),
            )
            return
        }
        if (closed.get()) {
            completion.complete(ModuleResultStatus.FAILURE, CLOSED)
            return
        }
        runCatching {
            val values = WireMap.decode(payload)
            val timer = (values["timer"] as? WireValue.Integer)?.value
            if (method == "cancel") {
                requireNotNull(timer) { "Timer id is required" }
                pending.remove(timer)?.let { cancelled ->
                    cancelled.future?.cancel(false)
                    cancelled.completion.complete(ModuleResultStatus.FAILURE, "Timer cancelled".toByteArray())
                }
                completion.complete(ModuleResultStatus.SUCCESS, ByteArray(0))
                return
            }
            val delay = ((values["milliseconds"] as? WireValue.Integer)?.value ?: 0L)
                .coerceIn(0L, 86_400_000L)
            val entry = Pending(completion)
            val trace = PamTrace.beginAsync(PamTrace.TIMER)
            val fire = Runnable {
                PamTrace.endAsync(PamTrace.TIMER, trace)
                if (timer != null && !pending.remove(timer, entry)) return@Runnable
                if (!closed.get()) completion.complete(ModuleResultStatus.SUCCESS, ByteArray(0))
            }
            if (timer != null) pending.put(timer, entry)?.future?.cancel(false)
            val scheduled = synchronized(lock) {
                if (closed.get()) null else scheduler().schedule(fire, delay, TimeUnit.MILLISECONDS)
            }
            if (scheduled == null) {
                if (timer != null) pending.remove(timer, entry)
                completion.complete(ModuleResultStatus.FAILURE, CLOSED)
                return
            }
            entry.future = scheduled
        }.onFailure { error ->
            completion.complete(
                ModuleResultStatus.FAILURE,
                (error.message ?: "Timer failed").toByteArray(),
            )
        }
    }

    /** Timers queued on the timer thread, not yet fired or cancelled. */
    internal fun queuedTimers(): Int = synchronized(lock) { executor?.queue?.size ?: 0 }

    /** Whether the timer thread was ever started (it is only started by the first timer). */
    internal fun threadStarted(): Boolean = synchronized(lock) { executor != null }

    /** Waits for the timer thread to exit after [close]; true when it has (or never started). */
    internal fun awaitThreadExit(timeoutMillis: Long): Boolean =
        synchronized(lock) { executor }?.awaitTermination(timeoutMillis, TimeUnit.MILLISECONDS) ?: true

    private fun scheduler(): ScheduledThreadPoolExecutor = executor ?: ScheduledThreadPoolExecutor(
        1,
        ThreadFactory { runnable ->
            Thread({
                runCatching(threadSetup)
                runnable.run()
            }, THREAD_NAME).apply { isDaemon = true }
        },
    ).apply {
        // A cancelled timer leaves the queue at once instead of waking the thread at its deadline.
        removeOnCancelPolicy = true
        executeExistingDelayedTasksAfterShutdownPolicy = false
        continueExistingPeriodicTasksAfterShutdownPolicy = false
    }.also { executor = it }

    override fun close() {
        if (closed.compareAndSet(false, true)) {
            pending.clear()
            synchronized(lock) { executor?.shutdownNow() }
        }
    }

    internal companion object {
        const val THREAD_NAME = "pam-timers"
        private val CLOSED = "Timers module is closed".toByteArray()

        /** Same priority as the platform's display threads: a timer feeds the next frame. */
        private fun raiseToDisplayPriority() {
            Process.setThreadPriority(Process.THREAD_PRIORITY_DISPLAY)
        }
    }
}
