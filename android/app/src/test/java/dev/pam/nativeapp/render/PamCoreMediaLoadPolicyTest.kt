package dev.pam.nativeapp.render

import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * The network policy the host hands a plugin's buffered player: the same
 * retries and per-host pause its images use, so a player cannot spend a
 * rate limit the images are waiting out.
 */
class PamCoreMediaLoadPolicyTest {
    @After
    fun resetGate() {
        PamMediaHostGate.clock = { System.nanoTime() / 1_000_000 }
        PamMediaHostGate.reset()
    }

    @Test
    fun `a 429 with Retry-After pauses the host for every loader and waits at least that long`() {
        var now = 10_000L
        PamMediaHostGate.clock = { now }

        val delay = PamCoreMediaLoadPolicy.httpRetryDelayMs("Media.Example", 429, "2", attempt = 0)!!

        assertTrue("waits the Retry-After, plus a bounded jitter: $delay", delay in 2_000L..3_000L)
        assertEquals(2_000L, PamCoreMediaLoadPolicy.pausedForMs("media.example"))
        assertEquals("the same gate the images read", 2_000L, PamMediaHostGate.remainingMs("media.example"))
        now += 2_000
        assertEquals(0L, PamCoreMediaLoadPolicy.pausedForMs("media.example"))
    }

    @Test
    fun `permanent statuses are not retried and do not pause the host`() {
        assertNull(PamCoreMediaLoadPolicy.httpRetryDelayMs("media.example", 404, null, attempt = 0))
        assertNull(PamCoreMediaLoadPolicy.httpRetryDelayMs("media.example", 403, "5", attempt = 0))
        assertEquals(0L, PamCoreMediaLoadPolicy.pausedForMs("media.example"))
    }

    @Test
    fun `transient statuses back off exponentially without Retry-After`() {
        val first = PamCoreMediaLoadPolicy.httpRetryDelayMs("media.example", 502, null, attempt = 0)!!
        val fourth = PamCoreMediaLoadPolicy.httpRetryDelayMs("media.example", 502, null, attempt = 3)!!

        assertTrue(first in 250L..500L)
        assertTrue(fourth in 2_000L..4_000L)
        assertEquals("a 502 does not pause the host", 0L, PamCoreMediaLoadPolicy.pausedForMs("media.example"))
        assertTrue(PamCoreMediaLoadPolicy.networkRetryDelayMs(1) in 500L..1_000L)
    }

    @Test
    fun `a paused host is retried once its pause is over`() {
        val delay = PamCoreMediaLoadPolicy.pausedRetryDelayMs(1_500)

        assertTrue(delay in 1_500L..1_900L)
    }

    @Test
    fun `transient statuses and retries match the image loader`() {
        for (status in listOf(408, 429, 502, 503, 504)) assertTrue(PamCoreMediaLoadPolicy.isTransientStatus(status))
        for (status in listOf(400, 401, 403, 404, 410, 500)) assertFalse(PamCoreMediaLoadPolicy.isTransientStatus(status))
        assertEquals(8, PamCoreMediaLoadPolicy.maxLoadRetries)
    }
}
