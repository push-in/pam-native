package dev.pam.nativeapp.render

import android.content.Intent
import android.media.MediaPlayer
import android.os.SystemClock
import android.view.View
import android.widget.FrameLayout
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleRegistry
import androidx.lifecycle.LifecycleOwner
import androidx.lifecycle.findViewTreeLifecycleOwner
import androidx.lifecycle.setViewTreeLifecycleOwner
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.PamTestActivity
import java.io.File
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import org.junit.Assert.assertFalse
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeFalse
import org.junit.Assume.assumeTrue
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class PamMediaPlaybackInstrumentedTest {
    @Test fun preparedAfterBackgroundWaitsForResumeAndRespectsManualPause() = withMedia { media, _, source ->
        val ready = CountDownLatch(1)
        main {
            media.onReady = { ready.countDown() }
            media.setAutoPlay(true)
            media.onHostPause()
            media.setPlaybackRate(2f)
            media.setSource(source)
        }
        assertTrue("Local media prepares in background", ready.await(5, TimeUnit.SECONDS))
        SystemClock.sleep(150)
        assertStopped(media)
        main { media.start(); media.setPlaybackRate(1.5f) }
        SystemClock.sleep(150)
        assertStopped(media)
        main { media.onHostResume() }
        awaitPlaying(media, true)
        main { media.pause(); media.onHostPause(); media.onHostResume(); media.setAutoPlay(true) }
        awaitPlaying(media, false)
        SystemClock.sleep(150)
        assertStopped(media)
    }

    @Test fun backgroundReleasesTheDecoderAndResumeRestoresOnlyThePlayingOne() = withMedia { media, _, source ->
        val ready = CountDownLatch(1)
        main {
            media.onReady = { ready.countDown() }
            media.setAutoPlay(true)
            media.setLoop(true)
            media.setSource(source)
        }
        assertTrue(ready.await(5, TimeUnit.SECONDS))
        awaitPlaying(media, true)
        main {
            media.onHostPause()
            media.onHostBackground()
            assertTrue(media.releasedForBackground)
            assertEquals(null, field(media, "preparedPlayer"))
            assertEquals(null, field(media, "exo"))
        }
        val restored = CountDownLatch(1)
        main {
            media.onReady = { restored.countDown() }
            media.onHostResume()
            assertFalse(media.releasedForBackground)
        }
        assertTrue("the playing player comes back", restored.await(5, TimeUnit.SECONDS))
        awaitPlaying(media, true)
    }

    @Test fun pausedPlayerStaysReleasedAfterResumeUntilPlayOrSeek() = withMedia { media, _, source ->
        val ready = CountDownLatch(1)
        main {
            media.onReady = { ready.countDown() }
            media.setSource(source)
        }
        assertTrue(ready.await(5, TimeUnit.SECONDS))
        main {
            media.onHostPause()
            media.onHostBackground()
            media.onHostResume()
            assertTrue("a paused neighbour warms again on demand", media.awaitingRestore)
            assertEquals(null, field(media, "preparedPlayer"))
        }
        SystemClock.sleep(150)
        main { assertEquals(null, field(media, "preparedPlayer")) }
        val restored = CountDownLatch(1)
        main {
            media.onReady = { restored.countDown() }
            media.setAutoPlay(true)
            assertFalse(media.awaitingRestore)
        }
        assertTrue(restored.await(5, TimeUnit.SECONDS))
        awaitPlaying(media, true)
    }

    @Test fun sourceSetInBackgroundAllocatesNothingUntilResume() = withMedia { media, _, source ->
        val ready = CountDownLatch(1)
        main {
            media.onReady = { ready.countDown() }
            media.setAutoPlay(true)
            media.onHostPause()
            PamMediaView.appInBackground = true
            media.onHostBackground()
            media.setSource(source)
            assertTrue(media.awaitingRestore)
        }
        assertFalse("no decoder while the app is in background", ready.await(400, TimeUnit.MILLISECONDS))
        main {
            PamMediaView.appInBackground = false
            media.onHostResume()
        }
        assertTrue(ready.await(5, TimeUnit.SECONDS))
        awaitPlaying(media, true)
    }

    @Test fun idleSurfaceReleasesThePlayerButKeepsTheSameVideoView() = withMedia { media, _, source ->
        val ready = CountDownLatch(1)
        lateinit var surface: View
        main {
            media.onReady = { ready.countDown() }
            media.setAutoPlay(true)
            media.setSource(source)
            surface = media.surfaceView
        }
        assertTrue(ready.await(5, TimeUnit.SECONDS))
        main {
            media.setIdleSurface(true)
            assertTrue("no player, no decoder", media.holdsIdleSurface)
            assertEquals(null, field(media, "preparedPlayer"))
            assertTrue("the empty surface stays mounted", surface.parent === media)
        }
        val again = CountDownLatch(1)
        main {
            media.onReady = { again.countDown() }
            media.setIdleSurface(false)
            assertTrue("the same TextureView is reused", media.surfaceView === surface && surface.parent === media)
        }
        assertTrue(again.await(5, TimeUnit.SECONDS))
        awaitPlaying(media, true)
    }

    @Test fun idleSurfaceFromTheFirstPropsNeverPrepares() = withMedia { media, _, source ->
        val ready = CountDownLatch(1)
        main {
            media.onReady = { ready.countDown() }
            media.setIdleSurface(true)
            media.setAutoPlay(true)
            media.setSource(source)
        }
        assertFalse(ready.await(400, TimeUnit.MILLISECONDS))
        main { assertTrue(media.holdsIdleSurface) }
    }

    @Test fun idleSurfaceGivesItsBuffersBackInBackground() = withMedia { media, _, source ->
        main {
            media.setSource(source)
            media.setIdleSurface(true)
            media.onHostPause()
            media.onHostBackground()
            assertTrue(media.surfaceView.parent == null)
            media.onHostResume()
            assertTrue("back in the foreground the idle surface is mounted again", media.surfaceView.parent === media)
            assertTrue(media.holdsIdleSurface)
        }
    }

    @Test fun keepAlivePlayerOnlyPausesInBackground() = withMedia { media, _, source ->
        val ready = CountDownLatch(1)
        main {
            media.onReady = { ready.countDown() }
            media.setKeepAliveWhenCovered(true)
            media.setAutoPlay(true)
            media.setSource(source)
        }
        assertTrue(ready.await(5, TimeUnit.SECONDS))
        main {
            media.onHostPause()
            media.onHostBackground()
            assertFalse(media.releasedForBackground)
            assertTrue(field(media, "preparedPlayer") != null)
            media.onHostResume()
        }
        awaitPlaying(media, true)
    }

    @Test fun hiddenParentBlocksLatePreparationAndDetachReleasesThePlayer() = withMedia { media, parent, source ->
        val ready = CountDownLatch(1)
        main {
            parent.visibility = View.INVISIBLE
            media.onReady = { ready.countDown() }
            media.setAutoPlay(true)
            media.setLoop(true)
            media.setSource(source)
        }
        assertTrue(ready.await(5, TimeUnit.SECONDS))
        SystemClock.sleep(150)
        assertStopped(media)
        main { parent.visibility = View.VISIBLE }
        awaitPlaying(media, true)
        main { parent.visibility = View.GONE }
        awaitPlaying(media, false)
        main { parent.visibility = View.VISIBLE }
        awaitPlaying(media, true)
        var player: MediaPlayer? = null
        main {
            player = PamMediaView::class.java.getDeclaredField("preparedPlayer").apply { isAccessible = true }.get(media) as MediaPlayer
            parent.removeView(media)
            media.onHostResume()
            media.start()
        }
        SystemClock.sleep(200)
        assertFalse("Detached native player must be stopped or released", runCatching { player?.isPlaying == true }.getOrDefault(false))
        assertStopped(media)
    }

    @Test fun createdAfterHostPauseDerivesInactiveStateFromItsLifecycleOwner() = withMedia(initiallyPaused = true) { media, parent, source ->
        val ready = CountDownLatch(1)
        main {
            media.onReady = { ready.countDown() }
            media.setAutoPlay(true)
            media.setSource(source)
        }
        assertTrue(ready.await(5, TimeUnit.SECONDS))
        SystemClock.sleep(150)
        assertStopped(media)
        main {
            ((parent.context as PamTestActivity).lifecycle as LifecycleRegistry).currentState = Lifecycle.State.RESUMED
            media.onHostResume()
        }
        awaitPlaying(media, true)
    }

    @Test fun routeViewResumesAfterAttachWithoutAnActivityResumeCallback() = withMedia(routeState = Lifecycle.State.CREATED) { media, parent, source ->
        val ready = CountDownLatch(1)
        lateinit var lifecycle: LifecycleRegistry
        main {
            lifecycle = parent.findViewTreeLifecycleOwner()!!.lifecycle as LifecycleRegistry
            media.onReady = { ready.countDown() }
            media.setAutoPlay(true)
            media.setSource(source)
        }
        assertTrue(ready.await(5, TimeUnit.SECONDS))
        assertStopped(media)
        // PamRouteFragment reaches RESUMED only after the view attaches.
        main { lifecycle.currentState = Lifecycle.State.RESUMED }
        awaitPlaying(media, true)
        main { lifecycle.currentState = Lifecycle.State.STARTED }
        awaitPlaying(media, false)
        main { media.pause(); lifecycle.currentState = Lifecycle.State.RESUMED }
        assertStopped(media)
        main { media.start() }
        awaitPlaying(media, true)
        main {
            media.onHostPause()
            lifecycle.currentState = Lifecycle.State.STARTED
            lifecycle.currentState = Lifecycle.State.RESUMED
        }
        awaitPlaying(media, false)
        main { media.onHostResume() }
        awaitPlaying(media, true)
        main {
            assertEquals(1, lifecycle.observerCount)
            parent.removeView(media)
            assertEquals("Detached media releases its lifecycle observer", 0, lifecycle.observerCount)
        }
        assertStopped(media)
    }

    /**
     * `preloadSeconds` (forward buffer) plays through the buffered player a
     * plugin installed (here [TestBufferedPlayback]; pam-native-video's
     * ExoPlayer in an app) with the same lifecycle contract as MediaPlayer:
     * background, manual pause, hidden parent and detach.
     */
    @Test fun forwardBufferedMediaUsesTheInstalledPlayerWithTheSameLifecycle() = withMedia(forwardBufferSeconds = 8) { media, parent, source ->
        val ready = CountDownLatch(1)
        var details: Triple<Int, Int, Double>? = null
        main {
            media.onReady = { ready.countDown() }
            media.onReadyDetails = { width, height, duration -> details = Triple(width, height, duration) }
            media.setAutoPlay(true)
            media.onHostPause()
            media.setSource(source)
        }
        assertTrue("Forward-buffered media prepares", ready.await(10, TimeUnit.SECONDS))
        main {
            assertTrue("Buffered engine", field(media, "exo") is TestBufferedPlayback)
            assertEquals("No MediaPlayer is created", null, field(media, "preparedPlayer"))
        }
        assertEquals(5.0, details!!.third, 0.25)
        SystemClock.sleep(150)
        assertStopped(media)
        main { media.onHostResume() }
        awaitPlaying(media, true)
        main { media.pause() }
        awaitPlaying(media, false)
        main { media.start(); parent.visibility = View.GONE }
        awaitPlaying(media, false)
        main { parent.visibility = View.VISIBLE }
        awaitPlaying(media, true)
        main { parent.removeView(media) }
        main { assertEquals("Detach releases the buffered player", null, field(media, "exo")) }
        assertStopped(media)
    }

    /**
     * Without a buffered player installed (no pam-native-video), a forward
     * buffer still plays: with MediaPlayer, without the buffer.
     */
    @Test fun forwardBufferWithoutAnInstalledPlayerPlaysWithMediaPlayer() =
        withMedia(forwardBufferSeconds = 8, bufferedPlayer = false) { media, _, source ->
            val ready = CountDownLatch(1)
            main {
                assertEquals(null, dev.pam.nativeapp.media.PamBufferedPlaybacks.provider)
                media.onReady = { ready.countDown() }
                media.setAutoPlay(true)
                media.setSource(source)
            }
            assertTrue("Forward-buffered media prepares without a provider", ready.await(10, TimeUnit.SECONDS))
            main {
                assertEquals(null, field(media, "exo"))
                assertTrue(field(media, "preparedPlayer") is MediaPlayer)
            }
            awaitPlaying(media, true)
        }

    /**
     * Switching between the buffered player and MediaPlayer with the media
     * loaded: the new player connects to the surface only after the previous
     * one let go of it. Connected earlier, it got BAD_VALUE from the surface's
     * queue and died before preparing (board #999, API 26).
     */
    @Test fun clearingTheForwardBufferReturnsToMediaPlayer() = withMedia(forwardBufferSeconds = 4) { media, _, source ->
        val swap = swapPlayers(media, source, listOf(0))
        main {
            assertEquals(null, field(media, "exo"))
            assertTrue(field(media, "preparedPlayer") is MediaPlayer)
        }
        swap.assertClean()
    }

    @Test fun settingAForwardBufferMovesAMediaPlayerToTheBufferedPlayer() =
        withMedia(forwardBufferSeconds = 0, bufferedPlayer = true) { media, _, source ->
            val swap = swapPlayers(media, source, listOf(4))
            main {
                assertTrue(field(media, "exo") is TestBufferedPlayback)
                assertEquals(null, field(media, "preparedPlayer"))
            }
            assertEquals("one buffered player", 1, TestBufferedPlayback.created.get())
            swap.assertClean()
        }

    /** buffered → MediaPlayer → buffered before anything let go: one live player, ready, no error. */
    @Test fun aQuickTripleSwapEndsWithOneReadyPlayer() = withMedia(forwardBufferSeconds = 4) { media, _, source ->
        val swap = swapPlayers(media, source, listOf(0, 4))
        main {
            assertTrue(field(media, "exo") is TestBufferedPlayback)
            assertEquals(null, field(media, "preparedPlayer"))
            assertFalse("no creation left waiting", media.surfaceHandoffPending)
        }
        assertEquals("the first and the last buffered players only", 2, TestBufferedPlayback.created.get())
        SystemClock.sleep(500)
        swap.assertClean()
        assertEquals("no late second ready", 2, swap.ready.get())
    }

    /**
     * A MediaPlayer that fails to be created reports the error on the main
     * thread (an exception escaping the media thread ended the app), and the
     * view plays again with the next source.
     */
    @Test fun aMediaPlayerThatFailsToBeCreatedReportsAnErrorAndTheNextOnePlays() = withMedia { media, _, source ->
        val errors = java.util.Collections.synchronizedList(mutableListOf<String>())
        val failed = CountDownLatch(1)
        val ready = CountDownLatch(1)
        main {
            media.onError = { errors += it; failed.countDown() }
            media.onReady = { ready.countDown() }
            media.newPlatformPlayer = { throw IllegalStateException("no media player") }
            media.setSource(source)
        }
        assertTrue("the failed creation is reported", failed.await(10, TimeUnit.SECONDS))
        main {
            assertEquals(listOf("no media player"), errors.toList())
            assertFalse(media.holdsPlayer)
            assertFalse(media.surfaceHandoffPending)
            media.newPlatformPlayer = ::MediaPlayer
            media.setSource("")
            media.setSource(source)
        }
        assertTrue("the next player prepares (errors: $errors)", ready.await(10, TimeUnit.SECONDS))
    }

    /**
     * A MediaPlayer given up while being created makes the next one wait for
     * its discard; when that creation throws instead, the next one still runs
     * (it waited forever, or the app ended) and the stale failure is not reported.
     */
    @Test fun aGivenUpCreationThatThrowsStillLetsTheNextMediaPlayerPrepare() = withMedia { media, _, source ->
        val errors = java.util.Collections.synchronizedList(mutableListOf<String>())
        val creating = CountDownLatch(1)
        val fail = CountDownLatch(1)
        val ready = CountDownLatch(1)
        main {
            media.onError = { errors += it }
            media.onReady = { ready.countDown() }
            media.newPlatformPlayer = {
                creating.countDown()
                fail.await(10, TimeUnit.SECONDS)
                throw IllegalStateException("no media player")
            }
            media.setSource(source)
        }
        assertTrue("the first creation starts", creating.await(10, TimeUnit.SECONDS))
        main {
            media.newPlatformPlayer = ::MediaPlayer
            media.setSource("")
            media.setSource(source)
        }
        // The source resolves through the media cache before the creation queues.
        val deadline = SystemClock.uptimeMillis() + 5_000
        var waiting = false
        while (!waiting && SystemClock.uptimeMillis() < deadline) {
            main { waiting = media.surfaceHandoffPending }
            if (!waiting) SystemClock.sleep(20)
        }
        assertTrue("the next player waits for the given-up one", waiting)
        fail.countDown()
        assertTrue("the next player prepares (errors: $errors)", ready.await(10, TimeUnit.SECONDS))
        main { assertFalse(media.surfaceHandoffPending) }
        assertEquals("the given-up creation's failure is not reported", emptyList<String>(), errors.toList())
    }

    private class Swap(val ready: java.util.concurrent.atomic.AtomicInteger, val errors: MutableList<String>) {
        fun assertClean() = assertEquals("no player error across the swap", emptyList<String>(), errors.toList())
    }

    /**
     * Prepares [source], then applies each forward buffer of [buffers] in one
     * main-thread turn and waits for the last player's ready.
     */
    private fun swapPlayers(media: PamMediaView, source: String, buffers: List<Int>): Swap {
        val first = CountDownLatch(1)
        val last = CountDownLatch(1)
        val ready = java.util.concurrent.atomic.AtomicInteger()
        val errors = java.util.Collections.synchronizedList(mutableListOf<String>())
        main {
            media.onError = { errors += it }
            media.onReady = {
                if (ready.incrementAndGet() == 1) first.countDown() else last.countDown()
            }
            media.setSource(source)
        }
        assertTrue("the first player prepares", first.await(10, TimeUnit.SECONDS))
        main { buffers.forEach(media::setForwardBufferSeconds) }
        assertTrue("the last player prepares (errors: $errors)", last.await(10, TimeUnit.SECONDS))
        return Swap(ready, errors)
    }

    /**
     * autoPlay=false: the paused player draws the frame at currentTime (like
     * expo-video) instead of a black surface. The clip is red for 1 s, then
     * blue. MediaPlayer renders nothing until it starts or seeks.
     */
    @Test fun pausedMediaPlayerDrawsTheFirstFrame() = pausedFrame(forwardBufferSeconds = 0, at = 0.0, red = true)

    @Test fun pausedMediaPlayerDrawsTheFrameAtCurrentTime() = pausedFrame(forwardBufferSeconds = 0, at = 1.5, red = false)

    private fun pausedFrame(forwardBufferSeconds: Int, at: Double, red: Boolean) =
        withMedia(forwardBufferSeconds = forwardBufferSeconds) { media, _, _ ->
            // MediaPlayer decodes this clip with c2.android.avc.decoder; on the
            // emulator its gralloc output reaches a TextureView without chroma
            // (every frame reads green, also while playing), so only a device
            // can check the colour of a MediaPlayer frame.
            assumeFalse(
                "software AVC frames render without chroma on the emulator",
                forwardBufferSeconds == 0 && isEmulator(),
            )
            val clip = File(media.context.cacheDir, "pam-red-blue.mp4")
            InstrumentationRegistry.getInstrumentation().context.assets.open("pam-video/red-blue.mp4").use { input ->
                clip.outputStream().use(input::copyTo)
            }
            try {
                val ready = CountDownLatch(1)
                main {
                    media.onReady = { ready.countDown() }
                    media.setAutoPlay(false)
                    if (at > 0) media.seek(at)
                    media.setSource(clip.toURI().toString())
                }
                assertTrue("Video prepares", ready.await(10, TimeUnit.SECONDS))
                val deadline = SystemClock.uptimeMillis() + 5_000
                var color = 0
                while (SystemClock.uptimeMillis() < deadline) {
                    main {
                        val texture = field(media, "video") as android.view.TextureView
                        color = texture.getBitmap(8, 8)?.let { bitmap ->
                            bitmap.getPixel(4, 4).also { bitmap.recycle() }
                        } ?: 0
                    }
                    val r = android.graphics.Color.red(color)
                    val b = android.graphics.Color.blue(color)
                    if (if (red) r > 180 && b < 80 else b > 180 && r < 80) break
                    SystemClock.sleep(50)
                }
                val expected = if (red) "red" else "blue"
                assertTrue(
                    "Paused frame at $at s should be $expected, was %08x".format(color),
                    if (red) android.graphics.Color.red(color) > 180 else android.graphics.Color.blue(color) > 180,
                )
                assertStopped(media)
            } finally {
                clip.delete()
            }
        }

    private fun isEmulator(): Boolean =
        android.os.Build.HARDWARE in setOf("ranchu", "goldfish") ||
            android.os.Build.PRODUCT.startsWith("sdk_gphone")

    @Test fun playingKeepsTheScreenOnAndSoundHoldsTheAudioFocus() = withMedia { media, _, source ->
        assertPlayingEffects(media, source)
    }

    @Test fun bufferedPlaybackKeepsTheScreenOnAndSoundHoldsTheAudioFocus() = withMedia(forwardBufferSeconds = 4) { media, _, source ->
        assertPlayingEffects(media, source)
    }

    private fun assertPlayingEffects(media: PamMediaView, source: String) {
        val ready = CountDownLatch(1)
        main {
            media.onReady = { ready.countDown() }
            media.setLoop(true)
            media.setAutoPlay(true)
            media.setSource(source)
        }
        assertTrue(ready.await(5, TimeUnit.SECONDS))
        awaitPlaying(media, true)
        main {
            assertTrue("a playing loop keeps the screen on", media.keepScreenOn)
            assertFalse("a muted player never takes the audio focus", media.holdsAudioFocus)
            media.setMuted(false)
            assertTrue("with sound it holds the focus", media.holdsAudioFocus)
        }
        // Another app takes the audio for good: the player pauses and lets go.
        val audio = InstrumentationRegistry.getInstrumentation().targetContext
            .getSystemService(android.media.AudioManager::class.java)
        val other = android.media.AudioManager.OnAudioFocusChangeListener { }
        @Suppress("DEPRECATION")
        val granted = audio.requestAudioFocus(
            other,
            android.media.AudioManager.STREAM_MUSIC,
            android.media.AudioManager.AUDIOFOCUS_GAIN,
        )
        try {
            assumeTrue(granted == android.media.AudioManager.AUDIOFOCUS_REQUEST_GRANTED)
            awaitPlaying(media, false)
            main {
                assertFalse(media.holdsAudioFocus)
                assertFalse("a paused player lets the screen sleep", media.keepScreenOn)
            }
        } finally {
            @Suppress("DEPRECATION")
            audio.abandonAudioFocus(other)
        }
        main {
            media.start()
            assertTrue("play asks for the focus again", media.holdsAudioFocus)
        }
        awaitPlaying(media, true)
        main {
            assertTrue(media.keepScreenOn)
            media.setMuted(true)
            assertFalse("muting gives the focus back", media.holdsAudioFocus)
            media.pause()
            assertFalse(media.keepScreenOn)
        }
    }

    private fun field(media: PamMediaView, name: String): Any? =
        PamMediaView::class.java.getDeclaredField(name).apply { isAccessible = true }.get(media)

    private fun withMedia(
        initiallyPaused: Boolean = false,
        routeState: Lifecycle.State? = null,
        forwardBufferSeconds: Int = 0,
        bufferedPlayer: Boolean = forwardBufferSeconds > 0,
        block: (PamMediaView, FrameLayout, String) -> Unit,
    ) {
        if (bufferedPlayer) return TestBufferedPlayback.installed {
            withMedia(initiallyPaused, routeState, forwardBufferSeconds, bufferedPlayer = false, block)
        }
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = instrumentation.startActivitySync(
            Intent(instrumentation.targetContext, PamTestActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        ) as PamTestActivity
        val cache = NativeMediaFileCache(activity)
        val loader = NativeImageLoader(activity)
        val sample = File(activity.cacheDir, "pam-playback-lifecycle.wav")
        val samples = 8_000 * 5 * 2
        sample.writeBytes(ByteBuffer.allocate(44 + samples).order(ByteOrder.LITTLE_ENDIAN).apply {
            put("RIFF".toByteArray()); putInt(36 + samples); put("WAVEfmt ".toByteArray())
            putInt(16); putShort(1); putShort(1); putInt(8_000); putInt(16_000)
            putShort(2); putShort(16); put("data".toByteArray()); putInt(samples)
        }.array())
        lateinit var media: PamMediaView
        lateinit var parent: FrameLayout
        try {
            main {
                if (initiallyPaused) (activity.lifecycle as LifecycleRegistry).currentState = Lifecycle.State.STARTED
                parent = FrameLayout(activity)
                if (routeState != null) {
                    parent.setViewTreeLifecycleOwner(object : LifecycleOwner {
                        override val lifecycle = LifecycleRegistry(this).apply { currentState = routeState }
                    })
                }
                media = PamMediaView(activity, cache, loader)
                media.setMuted(true)
                media.setForwardBufferSeconds(forwardBufferSeconds)
                parent.addView(media, FrameLayout.LayoutParams(200, 120))
                activity.host.addView(parent, FrameLayout.LayoutParams(200, 120))
            }
            instrumentation.waitForIdleSync()
            block(media, parent, sample.toURI().toString())
        } finally {
            main { activity.host.removeAllViews(); activity.finish() }
            loader.close()
            cache.close()
            sample.delete()
        }
    }

    private fun main(block: () -> Unit) = InstrumentationRegistry.getInstrumentation().runOnMainSync(block)
    private fun assertStopped(media: PamMediaView) { main { assertFalse(media.isPlaying()) } }
    private fun awaitPlaying(media: PamMediaView, expected: Boolean) {
        val deadline = SystemClock.uptimeMillis() + 3_000
        while (SystemClock.uptimeMillis() < deadline) {
            var playing = false
            main { playing = media.isPlaying() }
            if (playing == expected) return
            SystemClock.sleep(20)
        }
        main { assertTrue("Playback should be $expected", media.isPlaying() == expected) }
    }
}
