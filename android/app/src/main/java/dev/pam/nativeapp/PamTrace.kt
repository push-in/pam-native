package dev.pam.nativeapp

import android.os.Build
import android.os.Trace
import java.util.concurrent.atomic.AtomicInteger

/**
 * Async trace slices for waits that start on one thread and end on another
 * (a timer between arm and fire, a batch between decode and mount; board
 * #730, read by the phpStateStream macrobenchmark). Outside a trace capture,
 * or below API 29, [beginAsync] returns 0 and starts nothing.
 *
 * [section] wraps one cold-start stage (board #731, read by the
 * coldStartup macrobenchmark). Outside a trace capture it only runs the
 * block: API 29+ checks `Trace.isEnabled()` first, and below it
 * `Trace.beginSection` is a no-op unless the app tag is being traced.
 */
internal object PamTrace {
    const val TIMER = "PamNative.timer"
    const val BATCH_QUEUE = "PamNative.queue.batch"

    /** Cold-start stages, in the order a launch reaches them. */
    const val START_BUNDLE_INSTALL = "PamNative.start.bundleInstall"
    const val START_ON_CREATE = "PamNative.start.onCreate"
    const val START_LIBRARY = "PamNative.start.library"
    const val START_BUNDLE_RESOLVE = "PamNative.start.bundleResolve"

    /** Inside [START_BUNDLE_RESOLVE], only with an active OTA update. */
    const val START_OTA_DIGEST = "PamNative.start.otaDigest"
    const val START_OTA_SLOT = "PamNative.start.otaSlot"
    const val START_AWAIT_BUNDLE = "PamNative.start.awaitBundle"
    const val START_RUNTIME = "PamNative.start.runtime"
    const val START_FULLY_DRAWN = "PamNative.start.reportFullyDrawn"

    inline fun <T> section(name: String, block: () -> T): T {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q && !Trace.isEnabled()) return block()
        Trace.beginSection(name)
        try {
            return block()
        } finally {
            Trace.endSection()
        }
    }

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
