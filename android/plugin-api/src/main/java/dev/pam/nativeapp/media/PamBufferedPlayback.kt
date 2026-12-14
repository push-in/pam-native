package dev.pam.nativeapp.media

import android.content.Context
import android.net.Uri
import android.view.Surface

/**
 * Buffer targets of a media element with `preloadSeconds` (the forward
 * buffer, like iOS `AVPlayerItem.preferredForwardBufferDuration`): the
 * player keeps about [maxBufferMs] of media loaded ahead of the playhead and
 * starts after [bufferForPlaybackMs] ([bufferForPlaybackAfterRebufferMs]
 * after a stall).
 */
public data class PamForwardBuffer(
    public val minBufferMs: Int,
    public val maxBufferMs: Int,
    public val bufferForPlaybackMs: Int,
    public val bufferForPlaybackAfterRebufferMs: Int,
)

/** An audio or text track of the playing media, as `onTracks` reports it to PHP. */
public data class PamMediaTrack(
    /** Stable within one media item: what PHP passes back to select the track. */
    public val id: String,
    /** `audio` or `text`. */
    public val type: String,
    public val language: String,
    public val label: String,
    public val selected: Boolean,
)

/**
 * A player that keeps a forward buffer, behind a `Video`/`MediaPlayer`
 * element with `preloadSeconds` or `startBufferMs`. The core plays every
 * other medium with the platform `MediaPlayer`; a plugin (pam-native-video,
 * with Media3 ExoPlayer) provides this one through [PamBufferedPlaybacks].
 *
 * Every method is called on the main thread and must not block it: the
 * player owns its own thread. [Listener] callbacks are delivered on the main
 * thread, never after [release].
 */
public interface PamBufferedPlayback {
    public interface Listener {
        /** Ready, with the first video frame on the surface (or no video). Sizes in pixels. */
        public fun onPrepared(width: Int, height: Int, durationMs: Long)
        public fun onVideoSize(width: Int, height: Int)
        public fun onBuffering(buffering: Boolean)
        public fun onCompletion()

        /** [transient]: a network or rate-limit failure worth preparing again later; false for 4xx and bad media. */
        public fun onError(message: String, transient: Boolean)

        /** The audio and text tracks, again whenever they or their selection change. */
        public fun onTracks(tracks: List<PamMediaTrack>) {}

        /** The subtitle lines to show now; empty clears them. */
        public fun onCues(text: String) {}
    }

    public val isPlaying: Boolean
    public val durationMs: Long

    /** The playhead, extrapolated between samples while playing (read every frame by bound clocks). */
    public val positionMs: Long
    public val bufferedPercentage: Int
    public val audioSessionId: Int

    public fun setSurface(surface: Surface?)
    public fun setLooping(looping: Boolean)
    public fun setVolume(volume: Float)
    public fun seekTo(positionMs: Long)
    public fun play(rate: Float)
    public fun pause()

    /** Track ids from [Listener.onTracks]; "" = the default audio track, no subtitles. */
    public fun selectTracks(audio: String, text: String)

    /**
     * Lets go of the video surface on the player's thread, then runs [done]
     * on the main thread: the surface may be released only after that, or a
     * codec still starting writes into an abandoned queue.
     */
    public fun detachSurface(done: () -> Unit)

    /** Runs [done] on the main thread after every command already issued. */
    public fun afterPending(done: () -> Unit)

    /** Stops and frees the player; [onReleased] runs on the main thread once it is gone. */
    public fun release(onReleased: (() -> Unit)? = null)
}

/**
 * The host's network policy for media loads, the one its images and its
 * platform player follow: retries with backoff honoring `Retry-After`, and a
 * per-host pause after 429/503 that holds every image and player of that
 * host. A [PamBufferedPlayback] uses it so one rate-limited media API is not
 * hammered by its player while the images back off.
 */
public interface PamMediaLoadPolicy {
    /** Retries of one load before the player fails. */
    public val maxLoadRetries: Int

    /** How long requests to [host] must wait (a 429/503 seen by any loader); 0 when they may go. */
    public fun pausedForMs(host: String?): Long

    /**
     * A load to [host] failed with HTTP [status] and the response's
     * `Retry-After` [retryAfter] header: the delay before retry [attempt]
     * (0 = first), or null when the status is permanent. A 429/503 also
     * pauses the host for every loader.
     */
    public fun httpRetryDelayMs(host: String?, status: Int, retryAfter: String?, attempt: Int): Long?

    /** The delay before retrying a load refused because its host is paused for [remainingMs]. */
    public fun pausedRetryDelayMs(remainingMs: Long): Long

    /** The delay before retry [attempt] after a network failure (timeout, reset, DNS, TLS). */
    public fun networkRetryDelayMs(attempt: Int): Long

    /** Statuses worth retrying (408, 429, 502, 503, 504); every other non-2xx is permanent. */
    public fun isTransientStatus(status: Int): Boolean
}

/** Creates a [PamBufferedPlayback] for one media item. */
public fun interface PamBufferedPlaybackProvider {
    /**
     * [context] is the application context attributed to the manifest's
     * "media" tag. The returned player starts preparing [uri] at once.
     */
    public fun create(
        context: Context,
        uri: Uri,
        buffer: PamForwardBuffer,
        policy: PamMediaLoadPolicy,
        listener: PamBufferedPlayback.Listener,
    ): PamBufferedPlayback
}

/**
 * Where a plugin installs the forward-buffered player. Without one, an
 * element with `preloadSeconds` or `startBufferMs` plays with the platform
 * `MediaPlayer`, without a forward buffer, and the host reports it once.
 *
 * ```kotlin
 * PamBufferedPlaybacks.install { context, uri, buffer, policy, listener ->
 *     ExoBufferedPlayback(context, uri, buffer, policy, listener)
 * }
 * ```
 */
public object PamBufferedPlaybacks {
    @Volatile
    private var installed: PamBufferedPlaybackProvider? = null

    /** Installs (or, with null, removes) the provider; players created before keep theirs. */
    @JvmStatic
    public fun install(provider: PamBufferedPlaybackProvider?) {
        installed = provider
    }

    /** The installed provider, or null. */
    @JvmStatic
    public val provider: PamBufferedPlaybackProvider? get() = installed
}
