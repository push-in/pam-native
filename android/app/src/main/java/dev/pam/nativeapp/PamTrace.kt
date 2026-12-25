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
 * coldStartup macrobenchmark). Outside a trace capture, or below API 29
 * (as [beginAsync]; it also keeps the JVM unit tests of the bundle
 * installer off the `android.os.Trace` stub), it only runs the block.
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

    /**
     * Inside `bundleInstall` (board #798), by thread: `pam-asset-install`
     * reads the manifest, checks for a complete release (`reuse`), reads the
     * pack `index`, then each compressed chunk (`read`, after `backpressure`
     * when the workers are 16 MiB behind), waits for the workers (`drain`)
     * and renames staging to the release (`activate`); PHP can start from
     * there. `pam-release-seal` then lists the tree (`inventory`, only for a
     * bundle without a pack index: a pack's seal takes the extracted files from
     * the index, board #898), fsyncs
     * files and directories (`syncFiles`, `syncDirectories`) and writes the
     * completion marker (`seal`). Each `pam-asset-install-worker` chunk is `inflate`,
     * `verify` (SHA-256 of its files) and `write`; `pam-asset-install-plain`
     * copies the plain APK assets (`plain`).
     */
    const val BUNDLE_MANIFEST = "PamNative.bundle.manifest"
    const val BUNDLE_REUSE = "PamNative.bundle.reuse"
    const val BUNDLE_INDEX = "PamNative.bundle.index"
    const val BUNDLE_BACKPRESSURE = "PamNative.bundle.backpressure"
    const val BUNDLE_READ = "PamNative.bundle.read"
    const val BUNDLE_DRAIN = "PamNative.bundle.drain"
    const val BUNDLE_INVENTORY = "PamNative.bundle.inventory"
    const val BUNDLE_SYNC_FILES = "PamNative.bundle.syncFiles"
    const val BUNDLE_SYNC_DIRECTORIES = "PamNative.bundle.syncDirectories"
    const val BUNDLE_ACTIVATE = "PamNative.bundle.activate"
    const val BUNDLE_SEAL = "PamNative.bundle.seal"
    const val BUNDLE_INFLATE = "PamNative.bundle.inflate"
    const val BUNDLE_VERIFY = "PamNative.bundle.verify"
    const val BUNDLE_WRITE = "PamNative.bundle.write"
    const val BUNDLE_PLAIN = "PamNative.bundle.plain"

    /**
     * On `pam-opcache-prefetch`, from the start of the process: the OPcache
     * file cache read into the page cache before PHP loads it (board #1191).
     */
    const val BUNDLE_PREFETCH = "PamNative.bundle.prefetch"

    inline fun <T> section(name: String, block: () -> T): T {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q || !Trace.isEnabled()) return block()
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
