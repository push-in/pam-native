package dev.pam.nativeapp

import android.os.Handler
import android.os.Message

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
