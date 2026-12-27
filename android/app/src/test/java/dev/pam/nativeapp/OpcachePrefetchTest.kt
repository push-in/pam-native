package dev.pam.nativeapp

import java.io.File
import java.nio.file.Files
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class OpcachePrefetchTest {
    private fun withCache(block: (File) -> Unit) {
        val root = Files.createTempDirectory("pam-opcache-prefetch").toFile()
        try {
            block(root)
        } finally {
            root.deleteRecursively()
        }
    }

    /** A file cache tree like OPcache's: `<system id>/<absolute script path>.bin`. */
    private fun populate(cache: File, files: Int, bytes: Int): Long {
        var total = 0L
        repeat(files) { index ->
            val file = File(cache, "0123abcd/data/user/0/app/files/pam/releases/r/vendor/p$index/src/Class$index.php.bin")
            file.parentFile!!.mkdirs()
            file.writeBytes(ByteArray(bytes + index) { it.toByte() })
            total += bytes + index
        }
        return total
    }

    @Test
    fun theReadBufferStaysOutOfTheLargeObjectSpace() {
        // ART puts a primitive array of three pages or more (12 KiB with
        // 4 KiB pages) in the large object space, which an idle app never
        // gives back: four readers with 128 KiB buffers kept 512 KiB (#1362).
        assertTrue(OpcachePrefetch.BUFFER_BYTES < 3 * 4096)
    }

    @Test
    fun readsEveryFileOfTheNestedCache() = withCache { root ->
        val cache = File(root, "opcache")
        val expected = populate(cache, files = 40, bytes = 300_000)

        for (threads in listOf(1, 4, 8)) {
            assertEquals("threads=$threads", expected, OpcachePrefetch.read(cache, threads, maxBytes = Long.MAX_VALUE))
        }
    }

    @Test
    fun stopsAtTheByteCap() = withCache { root ->
        val cache = File(root, "opcache")
        populate(cache, files = 20, bytes = 200_000)

        assertEquals(1_000_000L, OpcachePrefetch.read(cache, threads = 1, maxBytes = 1_000_000L))
        repeat(20) {
            val read = OpcachePrefetch.read(cache, threads = 8, maxBytes = 1_000_000L)
            assertTrue("read $read", read in 1..1_000_000L)
        }
        assertEquals(0L, OpcachePrefetch.read(cache, threads = 4, maxBytes = 0L))
    }

    @Test
    fun aMissingOrEmptyCacheReadsNothing() = withCache { root ->
        assertEquals(0L, OpcachePrefetch.read(File(root, "absent")))
        val empty = File(root, "opcache").apply { mkdirs() }
        assertEquals(0L, OpcachePrefetch.read(empty))
        val notADirectory = File(root, "file").apply { writeText("x") }
        assertEquals(0L, OpcachePrefetch.read(notADirectory))
    }

    @Test
    fun neverFollowsASymbolicLinkOutOfTheCacheOrAroundALoop() = withCache { root ->
        val cache = File(root, "opcache")
        val inside = populate(cache, files = 3, bytes = 1_000)
        val outside = File(root, "outside").apply { mkdirs() }
        File(outside, "secret.bin").writeBytes(ByteArray(50_000))
        Files.createSymbolicLink(File(cache, "out").toPath(), outside.toPath())
        Files.createSymbolicLink(File(cache, "file.bin").toPath(), File(outside, "secret.bin").toPath())
        // A directory link back to the cache root: followed, it would never end.
        Files.createSymbolicLink(File(cache, "0123abcd/loop").toPath(), cache.toPath())

        assertEquals(inside, OpcachePrefetch.read(cache, threads = 4, maxBytes = Long.MAX_VALUE))
    }

    @Test
    fun startReadsOnADaemonThreadAndRecordsTheBytes() = withCache { root ->
        val cache = File(root, "opcache")
        val expected = populate(cache, files = 5, bytes = 10_000)

        val thread = OpcachePrefetch.start(cache)
        thread.join(10_000)

        assertEquals("pam-opcache-prefetch", thread.name)
        assertTrue(thread.isDaemon)
        assertEquals(expected, OpcachePrefetch.lastBytes)
    }
}
