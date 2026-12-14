package dev.pam.nativeapp.render

import android.content.Context
import android.media.MediaPlayer
import android.media.PlaybackParams
import android.net.Uri
import android.os.Handler
import android.os.HandlerThread
import android.os.Looper
import android.os.SystemClock
import android.view.Surface
import dev.pam.nativeapp.media.PamBufferedPlayback
import dev.pam.nativeapp.media.PamBufferedPlaybackProvider
import dev.pam.nativeapp.media.PamBufferedPlaybacks
import dev.pam.nativeapp.media.PamForwardBuffer
import dev.pam.nativeapp.media.PamMediaLoadPolicy
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicInteger

/**
 * A [PamBufferedPlayback] over the platform MediaPlayer, with the threading
 * contract a real provider (pam-native-video's ExoPlayer) has: commands run
 * on the player's own thread, callbacks arrive on the main thread and never
 * after release, clocks read a snapshot. The core's tests use it to check
 * what [PamMediaView] does with a buffered player (lifecycle, poster,
 * replaced sources, clocks) without shipping Media3; the ExoPlayer itself is
 * tested in pam-native-video.
 */
internal class TestBufferedPlayback(
    context: Context,
    uri: Uri,
    val buffer: PamForwardBuffer,
    private val listener: PamBufferedPlayback.Listener,
) : PamBufferedPlayback {
    private data class Snapshot(
        val position: Long = 0,
        val duration: Long = 0,
        val playing: Boolean = false,
        val speed: Float = 1f,
        val audioSession: Int = 0,
        val sampledAt: Long = 0,
    )

    private val main = Handler(Looper.getMainLooper())
    private val ownerThread = HandlerThread("PamTestBufferedPlayback").apply { start() }
    private val owner = Handler(ownerThread.looper)
    private val released = AtomicBoolean(false)
    @Volatile private var snapshot = Snapshot()
    // Owner thread only.
    private var player: MediaPlayer? = null
    private var prepared = false

    private val clock = object : Runnable {
        override fun run() {
            val current = player ?: return
            sample(current)
            if (current.isPlaying) owner.postDelayed(this, 250)
        }
    }

    init {
        created.incrementAndGet()
        val appContext = context.applicationContext
        owner.post {
            if (released.get()) return@post
            runCatching {
                val current = MediaPlayer()
                player = current
                current.setOnPreparedListener {
                    prepared = true
                    sample(current)
                    val width = current.videoWidth
                    val height = current.videoHeight
                    val duration = current.duration.toLong().coerceAtLeast(0)
                    dispatch { listener.onPrepared(width, height, duration) }
                }
                current.setOnVideoSizeChangedListener { _, width, height ->
                    if (width > 0 && height > 0) dispatch { listener.onVideoSize(width, height) }
                }
                current.setOnCompletionListener {
                    sample(current)
                    dispatch { listener.onCompletion() }
                }
                current.setOnErrorListener { _, what, extra ->
                    dispatch { listener.onError("Media playback failed ($what/$extra)", false) }
                    true
                }
                current.setDataSource(appContext, uri)
                current.prepareAsync()
            }.onFailure { error ->
                runCatching { player?.release() }
                player = null
                dispatch { listener.onError(error.message ?: "Media source could not be prepared.", false) }
            }
        }
    }

    private fun dispatch(callback: () -> Unit) {
        main.post { if (!released.get()) callback() }
    }

    private fun sample(current: MediaPlayer) {
        snapshot = runCatching {
            Snapshot(
                position = current.currentPosition.toLong(),
                duration = if (prepared) current.duration.toLong().coerceAtLeast(0) else 0,
                playing = current.isPlaying,
                speed = snapshot.speed,
                audioSession = current.audioSessionId,
                sampledAt = SystemClock.elapsedRealtime(),
            )
        }.getOrDefault(snapshot)
    }

    private fun command(operation: (MediaPlayer) -> Unit) {
        if (released.get()) return
        owner.post {
            if (released.get()) return@post
            val current = player ?: return@post
            runCatching {
                operation(current)
                sample(current)
            }.onFailure { error ->
                dispatch { listener.onError(error.message ?: "Media command failed.", false) }
            }
        }
    }

    override val isPlaying: Boolean get() = !released.get() && snapshot.playing
    override val durationMs: Long get() = snapshot.duration
    override val positionMs: Long
        get() {
            val current = snapshot
            val elapsed = if (!released.get() && current.playing) {
                ((SystemClock.elapsedRealtime() - current.sampledAt).coerceAtLeast(0) * current.speed).toLong()
            } else 0L
            return (current.position + elapsed).coerceIn(0, current.duration.takeIf { it > 0 } ?: Long.MAX_VALUE)
        }
    override val bufferedPercentage: Int get() = if (snapshot.duration > 0) 100 else 0
    override val audioSessionId: Int get() = snapshot.audioSession

    override fun setSurface(surface: Surface?) = command { it.setSurface(surface) }
    override fun setLooping(looping: Boolean) = command { it.isLooping = looping }
    override fun setVolume(volume: Float) = command { it.setVolume(volume, volume) }
    override fun seekTo(positionMs: Long) = command { it.seekTo(positionMs.coerceAtLeast(0), MediaPlayer.SEEK_CLOSEST) }

    override fun play(rate: Float) = command {
        if (snapshot.speed != rate) {
            it.playbackParams = PlaybackParams().setSpeed(rate)
            snapshot = snapshot.copy(speed = rate)
        }
        it.start()
        owner.removeCallbacks(clock)
        owner.postDelayed(clock, 250)
    }

    override fun pause() = command { if (it.isPlaying) it.pause() }

    override fun selectTracks(audio: String, text: String) {
        selections += audio to text
    }

    override fun detachSurface(done: () -> Unit) {
        owner.post {
            runCatching { player?.setSurface(null) }
            main.post { done() }
        }
    }

    override fun afterPending(done: () -> Unit) {
        owner.post { main.post { done() } }
    }

    override fun release(onReleased: (() -> Unit)?) {
        if (!released.compareAndSet(false, true)) {
            onReleased?.let { done -> owner.post { main.post { done() } } }
            return
        }
        owner.removeCallbacksAndMessages(null)
        owner.post {
            runCatching { player?.release() }
            player = null
            snapshot = snapshot.copy(playing = false)
            onReleased?.let { done -> main.post { done() } }
            ownerThread.quitSafely()
        }
    }

    companion object {
        /** Players the provider created since [install]. */
        val created = AtomicInteger()

        /** Every [selectTracks] call since [install]. */
        val selections: MutableList<Pair<String, String>> = java.util.Collections.synchronizedList(mutableListOf())

        /** The policy the last player received (the host's, for checking it is passed). */
        @Volatile var lastPolicy: PamMediaLoadPolicy? = null

        val provider = PamBufferedPlaybackProvider { context, uri, buffer, policy, listener ->
            lastPolicy = policy
            TestBufferedPlayback(context, uri, buffer, listener)
        }

        /** Installs the test provider for [block], then restores the previous one. */
        fun <T> installed(block: () -> T): T {
            val previous = PamBufferedPlaybacks.provider
            created.set(0)
            selections.clear()
            lastPolicy = null
            PamBufferedPlaybacks.install(provider)
            try {
                return block()
            } finally {
                PamBufferedPlaybacks.install(previous)
            }
        }
    }
}
