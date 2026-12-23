package dev.pam.nativeapp

import android.os.Handler
import android.os.Message
import android.view.Choreographer
import java.util.concurrent.ConcurrentLinkedQueue
import java.util.concurrent.atomic.AtomicBoolean

/**
 * Posts a delivery from the runtime worker (a batch, a remount, a resync,
 * an error) to the UI thread.
 *
 * Engine patches depend on every preceding batch. Posting each interactive
 * batch at the front reverses pending deliveries while the UI thread is busy,
 * and can overtake an earlier non-interactive batch or remount as well.
 * Every runtime delivery goes through this one FIFO channel; interaction
 * latency is handled by flushing immediately inside the delivery, after its
 * predecessors arrived.
 *
 * The messages are asynchronous. Once a view asks for layout or a redraw,
 * the window holds synchronous messages behind a barrier until its next
 * traversal ran. A batch held there missed that frame: its delivery could
 * only ask for the frame after it, so a PHP state stream drew about one frame
 * in ten without the state that was already decoded (board #924). An
 * asynchronous delivery passes the barrier, arrives before the vsync, and
 * the batch mounts in the animation phase of the frame that draws next.
 * Asynchronous messages keep their order among themselves, and against
 * synchronous messages whenever no barrier is up, so the FIFO above holds.
 */
internal fun Handler.postRuntimeDelivery(delivery: Runnable): Boolean {
    val message = Message.obtain(this, delivery)
    message.isAsynchronous = true
    return sendMessage(message)
}

/**
 * The FIFO channel of [postRuntimeDelivery], with one more way in: the frame
 * that draws next.
 *
 * Every delivery waits in one queue, in order, and runs on the UI thread
 * when either of two things comes first: its message, or a frame callback
 * that a batch posts from the runtime worker ([post] with
 * `beforeNextFrame`). Both drain the whole queue, so the order between
 * batches, remounts, resyncs and errors stays the posting order.
 *
 * The frame callback is what a state stream needs. While the UI thread is
 * busy in a long frame, the runtime worker can decode the next batches.
 * When that frame ends, the vsync of the next one is dispatched with its
 * vsync timestamp, earlier than the messages of those batches, so the next
 * `Choreographer#doFrame` runs first and draws without them: a state that
 * was decoded in time showed one frame late, in about 6% of the frames of
 * a PHP state stream on the CI emulator (board #1057). A frame callback
 * that the worker registers itself (Choreographer is thread safe) is
 * already in that frame's queue, so the batch mounts in it.
 */
internal class RuntimeDeliveries(
    private val main: Handler,
    private val choreographer: Choreographer,
) {
    private val pending = ConcurrentLinkedQueue<Runnable>()
    private val frameHookPosted = AtomicBoolean(false)
    private val drainMessage = Runnable { drain() }

    /**
     * UI thread, inside the animation phase of the frame that drained at
     * least one delivery through the frame callback. A delivery can only
     * ask for the next frame from here (this frame's callbacks were already
     * taken), so the runtime commits what the deliveries queued right away.
     */
    var onDrainedInFrame: (frameTimeNanos: Long) -> Unit = {}

    private val frameHook = Choreographer.FrameCallback { frameTimeNanos ->
        frameHookPosted.set(false)
        if (drain()) onDrainedInFrame(frameTimeNanos)
    }

    /** Any thread. `beforeNextFrame`: a batch, which the next frame should show. */
    fun post(beforeNextFrame: Boolean = false, delivery: Runnable): Boolean {
        pending.add(delivery)
        val posted = main.postRuntimeDelivery(drainMessage)
        if (beforeNextFrame && frameHookPosted.compareAndSet(false, true)) {
            choreographer.postFrameCallback(frameHook)
        }
        return posted
    }

    /** UI thread: runs every queued delivery in order; false if there was none. */
    fun drain(): Boolean {
        var ran = false
        while (true) {
            val delivery = pending.poll() ?: return ran
            ran = true
            delivery.run()
        }
    }

    /** UI thread, when the runtime closes: the queued deliveries never run. */
    fun clear() {
        choreographer.removeFrameCallback(frameHook)
        frameHookPosted.set(false)
        main.removeCallbacks(drainMessage)
        pending.clear()
    }
}
