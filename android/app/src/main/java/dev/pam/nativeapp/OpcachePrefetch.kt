package dev.pam.nativeapp

import java.io.File
import java.io.FileInputStream
import java.io.IOException
import java.util.concurrent.ConcurrentLinkedQueue
import java.util.concurrent.atomic.AtomicInteger
import java.util.concurrent.atomic.AtomicLong
import java.util.concurrent.locks.LockSupport

/**
 * Reads the OPcache file cache (`<state>/opcache`) into the page cache as
 * the process starts, so PHP finds its opcodes in memory (board #1191).
 *
 * A cold start of an installed app whose pages left the page cache (it has
 * not run for a while) found every compiled script on disk: PHP loads them
 * one at a time while the entry script runs, about 180 serial disk waits on
 * the emulator, and the entry took 430-460 ms instead of 64-82 ms with a warm
 * cache. Several readers keep the disk queue full instead, and they run while
 * the platform binds the application and loads the engine library.
 *
 * Only the page cache is filled: nothing is mapped or kept, and the readers
 * stop once the tree is read. Each reader copies through a [BUFFER_BYTES]
 * array, small enough to stay out of ART's large object space (board #1362).
 * The cache always belongs to the release the launch will run, because
 * [OpcacheStamp] drops it whenever the release changes; the read is
 * capped at [maxBytes] all the same. A file or directory that disappears
 * meanwhile (the stamp dropped the cache) is skipped.
 */
internal object OpcachePrefetch {
    const val DEFAULT_MAX_BYTES = 32L shl 20
    private const val DEFAULT_THREADS = 4

    /**
     * Below ART's large object threshold (three pages, 12 KiB with 4 KiB
     * pages): a primitive array of that size or more goes to the large
     * object space, which only a GC gives back, and an idle app runs none.
     * Four 128 KiB buffers kept 512 KiB of garbage resident in an idle app
     * (`.LOS` in `dumpsys meminfo`). The kernel's readahead still reads each
     * file in large requests, so the disk queue stays as full.
     */
    internal const val BUFFER_BYTES = 8 * 1024
    private const val IDLE_WAIT_NANOS = 200_000L

    /** Bytes read by the last [start] of this process, -1 until it finishes. */
    @Volatile
    var lastBytes = -1L
        private set

    /** Starts the readers on daemon threads named `pam-opcache-prefetch` and returns at once. */
    fun start(cache: File, threads: Int = DEFAULT_THREADS, maxBytes: Long = DEFAULT_MAX_BYTES): Thread =
        Thread(
            { lastBytes = PamTrace.section(PamTrace.BUNDLE_PREFETCH) { read(cache, threads, maxBytes) } },
            THREAD_NAME,
        ).apply {
            isDaemon = true
            start()
        }

    /**
     * Reads every regular file under [cache] on [threads] threads (the caller
     * included), [maxBytes] at most in total, and returns the bytes read.
     * Directories are listed by the readers too: the tree mirrors each
     * script's absolute path, so a serial walk would wait on the disk once
     * per directory before the first file is read.
     */
    fun read(cache: File, threads: Int = DEFAULT_THREADS, maxBytes: Long = DEFAULT_MAX_BYTES): Long {
        if (maxBytes <= 0L || !cache.isDirectory) return 0L
        val work = ConcurrentLinkedQueue<File>().apply { add(cache) }
        // Directories listed or queued but not finished: a reader that finds
        // the queue empty while others are listing waits for their entries.
        val pending = AtomicInteger(1)
        val budget = AtomicLong(maxBytes)
        val total = AtomicLong()

        fun drain() {
            val buffer = ByteArray(BUFFER_BYTES)
            while (budget.get() > 0L) {
                val next = work.poll()
                if (next == null) {
                    if (pending.get() == 0) return
                    // Another reader is listing a directory: wait for its
                    // entries without spinning on the CPUs the launch needs.
                    LockSupport.parkNanos(IDLE_WAIT_NANOS)
                    continue
                }
                try {
                    val entries = next.listFiles() ?: continue
                    for (entry in entries) {
                        if (budget.get() <= 0L) break
                        when (kind(entry)) {
                            Kind.DIRECTORY -> {
                                pending.incrementAndGet()
                                work.add(entry)
                            }
                            Kind.FILE -> total.addAndGet(readFile(entry, buffer, budget))
                            Kind.OTHER -> Unit
                        }
                    }
                } finally {
                    pending.decrementAndGet()
                }
            }
        }

        val helpers = (1 until threads.coerceIn(1, 8)).map {
            Thread(::drain, THREAD_NAME).apply {
                isDaemon = true
                start()
            }
        }
        drain()
        helpers.forEach(Thread::join)
        return total.get()
    }

    private const val THREAD_NAME = "pam-opcache-prefetch"

    private fun readFile(file: File, buffer: ByteArray, budget: AtomicLong): Long {
        var read = 0L
        try {
            FileInputStream(file).use { input ->
                while (true) {
                    // Reserve before reading, so readers never pass the cap together.
                    var granted: Int
                    do {
                        val allowed = budget.get()
                        if (allowed <= 0L) return read
                        granted = minOf(buffer.size.toLong(), allowed).toInt()
                    } while (!budget.compareAndSet(allowed, allowed - granted))
                    val count = input.read(buffer, 0, granted)
                    if (count < granted) budget.addAndGet((granted - maxOf(count, 0)).toLong())
                    if (count < 0) break
                    read += count
                }
            }
        } catch (_: IOException) {
            // Gone (the stamp dropped the cache) or unreadable: PHP recompiles it.
        }
        return read
    }

    private enum class Kind { DIRECTORY, FILE, OTHER }

    /**
     * One `lstat` per entry: a symbolic link (OPcache never writes one) is
     * neither listed nor read, so no link can lead the readers out of the
     * cache or around a loop.
     */
    @Suppress("NewApi") // java.nio.file only in the JVM unit tests; Android takes Os.lstat.
    private fun kind(file: File): Kind {
        val mode = try {
            android.system.Os.lstat(file.path).st_mode
        } catch (_: android.system.ErrnoException) {
            return Kind.OTHER
        } catch (_: Throwable) {
            // JVM unit tests: no android.system.Os.
            return when {
                java.nio.file.Files.isSymbolicLink(file.toPath()) -> Kind.OTHER
                file.isDirectory -> Kind.DIRECTORY
                file.isFile -> Kind.FILE
                else -> Kind.OTHER
            }
        }
        return when {
            android.system.OsConstants.S_ISDIR(mode) -> Kind.DIRECTORY
            android.system.OsConstants.S_ISREG(mode) -> Kind.FILE
            else -> Kind.OTHER
        }
    }
}
