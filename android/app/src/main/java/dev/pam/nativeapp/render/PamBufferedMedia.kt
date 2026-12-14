package dev.pam.nativeapp.render

import android.util.Log
import dev.pam.nativeapp.media.PamBufferedPlaybackProvider
import dev.pam.nativeapp.media.PamBufferedPlaybacks
import dev.pam.nativeapp.media.PamForwardBuffer
import dev.pam.nativeapp.media.PamMediaLoadPolicy
import java.util.concurrent.atomic.AtomicBoolean

/**
 * `null` (platform MediaPlayer, no buffer control) when neither a forward
 * buffer ([seconds]) nor a start buffer ([startBufferMs], RN/ExoPlayer
 * `bufferForPlaybackMs`) is declared. A start buffer makes playback begin
 * once that much media is loaded (and resume after a stall once twice that
 * is, capped by the ExoPlayer default); without a forward buffer the
 * ExoPlayer default targets are kept.
 */
internal fun pamForwardBuffer(seconds: Int, startBufferMs: Int = 0): PamForwardBuffer? {
    val start = startBufferMs.coerceIn(0, MAX_START_BUFFER_MS)
    if (seconds <= 0 && start <= 0) return null
    val target = if (seconds > 0) {
        seconds.coerceAtMost(MAX_FORWARD_BUFFER_SECONDS) * 1_000
    } else {
        EXO_DEFAULT_BUFFER_MS
    }
    // Without a declared start buffer, playback starts after 1 s of media
    // (2 s after a stall), not ExoPlayer's 2.5 s / 5 s: feeds and viewers
    // start like AVPlayer does instead of holding the poster for seconds.
    val playback = if (start > 0) start else DEFAULT_START_BUFFER_MS
    val rebuffer = if (start > 0) {
        minOf(EXO_BUFFER_FOR_PLAYBACK_AFTER_REBUFFER_MS, start * 2)
    } else {
        DEFAULT_START_BUFFER_MS * 2
    }
    return PamForwardBuffer(
        minBufferMs = target,
        maxBufferMs = target,
        bufferForPlaybackMs = minOf(playback, target),
        bufferForPlaybackAfterRebufferMs = minOf(rebuffer, target),
    )
}

private const val MAX_START_BUFFER_MS = 30_000

/** `DefaultLoadControl.DEFAULT_MIN_BUFFER_MS` / `DEFAULT_MAX_BUFFER_MS`. */
private const val EXO_DEFAULT_BUFFER_MS = 50_000

private const val MAX_FORWARD_BUFFER_SECONDS = 300

/** Start buffer when only a forward buffer is declared (ExoPlayer: 2_500). */
private const val DEFAULT_START_BUFFER_MS = 1_000

/** `DefaultLoadControl.DEFAULT_BUFFER_FOR_PLAYBACK_AFTER_REBUFFER_MS`. */
private const val EXO_BUFFER_FOR_PLAYBACK_AFTER_REBUFFER_MS = 5_000

/**
 * The player's context, attributed to the manifest's "media" tag (API 30+):
 * an untagged audio track made AppOps log "attributionTag not declared".
 */
internal fun mediaContext(context: android.content.Context): android.content.Context {
    val application = context.applicationContext
    return if (android.os.Build.VERSION.SDK_INT >= 30) {
        application.createAttributionContext("media")
    } else {
        application
    }
}

/**
 * The forward-buffered player a plugin installed, or null. Without one, an
 * element asking for a buffer plays with MediaPlayer, and the first such
 * element says why in the log (once per process).
 */
internal fun pamBufferedPlaybackProvider(): PamBufferedPlaybackProvider? {
    val provider = PamBufferedPlaybacks.provider
    if (provider == null && missingProviderReported.compareAndSet(false, true)) {
        Log.w(
            "PamNative",
            "preloadSeconds/startBufferMs need a forward-buffered player: install it with " +
                "`pam composer require pushinbr/pam-native-video`. Until then the media plays " +
                "with the platform MediaPlayer, without a forward buffer.",
        )
    }
    return provider
}

private val missingProviderReported = AtomicBoolean(false)

/** Retries of one player load before it fails (images retry the same way). */
internal const val PLAYER_LOAD_RETRIES = 8

/** The host's media network policy ([NativeMediaNetwork]) for a plugin's buffered player. */
internal object PamCoreMediaLoadPolicy : PamMediaLoadPolicy {
    override val maxLoadRetries: Int get() = PLAYER_LOAD_RETRIES

    override fun pausedForMs(host: String?): Long = PamMediaHostGate.remainingMs(host)

    override fun httpRetryDelayMs(host: String?, status: Int, retryAfter: String?, attempt: Int): Long? {
        val retryAfterMs = parseRetryAfterMs(retryAfter)
        if (status in MEDIA_HOST_PAUSE_STATUS) PamMediaHostGate.pause(host, retryAfterMs)
        return mediaRetryDelayMs(MediaHttpException(status, retryAfterMs), attempt, random())
    }

    override fun pausedRetryDelayMs(remainingMs: Long): Long =
        mediaRetryDelayMs(MediaHostPausedException("", remainingMs.coerceAtLeast(0)), 0, random()) ?: remainingMs

    override fun networkRetryDelayMs(attempt: Int): Long = mediaBackoffMs(attempt, random())

    override fun isTransientStatus(status: Int): Boolean = status in MEDIA_TRANSIENT_STATUS

    private fun random(): Double = kotlin.random.Random.nextDouble()
}
