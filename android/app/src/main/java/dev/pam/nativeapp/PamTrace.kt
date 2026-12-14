package dev.pam.nativeapp

import android.os.Build
import android.os.Trace
import java.util.concurrent.atomic.AtomicInteger

/**
 * Async trace slices for waits that start on one thread and end on another
 * (a timer between arm and fire, a batch between decode and mount; board
 * #730, read by the phpStateStream macrobenchmark). Outside a trace capture,
 * or below API 29, [beginAsync] returns 0 and starts nothing.
 */
internal object PamTrace {
    const val TIMER = "PamNative.timer"
    const val BATCH_QUEUE = "PamNative.queue.batch"

    private val cookies = AtomicInteger()

    fun beginAsync(name: String): Int {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q || !Trace.isEnabled()) return 0
        var cookie = cookies.incrementAndGet()
        if (cookie == 0) cookie = cookies.incrementAndGet()
        Trace.beginAsyncSection(name, cookie)
        return cookie
    }

    fun endAsync(name: String, cookie: Int) {
        if (cookie != 0 && Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            Trace.endAsyncSection(name, cookie)
        }
    }
}
