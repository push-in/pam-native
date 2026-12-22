package dev.pam.nativeapp.render

import android.os.Build
import android.annotation.SuppressLint
import android.content.Context
import android.graphics.SurfaceTexture
import android.media.MediaPlayer
import android.net.Uri
import android.os.Handler
import android.os.Looper
import android.view.MotionEvent
import android.view.Surface
import android.view.TextureView
import android.view.View
import android.view.animation.LinearInterpolator
import android.widget.TextView
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleOwner
import androidx.lifecycle.LifecycleEventObserver
import androidx.lifecycle.findViewTreeLifecycleOwner
import android.widget.FrameLayout
import android.widget.MediaController
import dev.pam.nativeapp.media.PamBufferedPlayback
import dev.pam.nativeapp.media.PamBufferedPlaybackProvider
import dev.pam.nativeapp.media.PamForwardBuffer
import dev.pam.nativeapp.media.PamMediaTrack
import java.io.File
import java.net.URI

internal fun resolvePamMediaFile(root: File, source: String): File {
    val uri = URI(source)
    require(uri.scheme.equals("pam-file", ignoreCase = true)) {
        "Invalid sandbox media URI."
    }
    require(uri.authority.isNullOrEmpty()) {
        "Sandbox media URI cannot contain an authority."
    }
    val sandbox = root.canonicalFile
    val relative = uri.path.orEmpty().removePrefix("/")
    require(relative.isNotEmpty()) { "Sandbox media path is empty." }
    val candidate = File(sandbox, relative).canonicalFile
    require(candidate.path.startsWith(sandbox.path + File.separator)) {
        "Sandbox media path escapes the application sandbox."
    }
    require(candidate.isFile) { "Sandbox media does not exist." }
    return candidate
}

internal fun shouldUseResolvedMediaUri(cachedIsEmpty: Boolean, cachedScheme: String?): Boolean =
    cachedIsEmpty || cachedScheme.equals("pam-file", ignoreCase = true)

/**
 * The frame shape a video view scales by: the decoded video size once the
 * player reports it, else its poster's (a frame of the same video), else
 * unknown (0, 0: the box itself).
 */
internal fun videoShape(videoWidth: Int, videoHeight: Int, posterWidth: Int, posterHeight: Int): Pair<Int, Int> = when {
    videoWidth > 0 && videoHeight > 0 -> videoWidth to videoHeight
    posterWidth > 0 && posterHeight > 0 -> posterWidth to posterHeight
    else -> 0 to 0
}

internal fun resolveVideoScale(
    resizeMode: Int,
    containerWidth: Int,
    containerHeight: Int,
    videoWidth: Int,
    videoHeight: Int,
): Pair<Float, Float> {
    if (containerWidth <= 0 || containerHeight <= 0 || videoWidth <= 0 || videoHeight <= 0) {
        return 1f to 1f
    }
    // The TextureView fills the container, so the decoder stretches every
    // frame to the container box. The view scale turns that stretched box
    // back into the requested fit: the displayed size divided by the box.
    val fitX = containerWidth.toFloat() / videoWidth
    val fitY = containerHeight.toFloat() / videoHeight
    val scale = when (resizeMode) {
        1 -> maxOf(fitX, fitY) // cover: fills the box, crops the overflow
        2 -> minOf(fitX, fitY) // contain: whole frame, letterboxed
        3 -> return 1f to 1f // fill: the stretched box itself
        else -> 1f // center / repeat: native pixel size
    }
    return (videoWidth * scale / containerWidth) to (videoHeight * scale / containerHeight)
}

@SuppressLint("ViewConstructor") // Programmatic renderer injects its shared cache coordinator.
internal class PamMediaView(
    context: Context,
    private val mediaCache: NativeMediaFileCache,
    private val imageLoader: NativeImageLoader,
) : FrameLayout(context),
    MediaController.MediaPlayerControl,
    TextureView.SurfaceTextureListener,
    PamSharedContentView,
    PamRouteCoverage.Aware {
    private val video = TextureView(context)
    private val poster = PamImageView(context)
    // Subtitles of the selected text track, sized to the view in onLayout.
    private val captions = TextView(context).apply {
        visibility = GONE
        gravity = android.view.Gravity.CENTER
        setTextColor(android.graphics.Color.WHITE)
        setBackgroundColor(0xA6000000.toInt())
        importantForAccessibility = IMPORTANT_FOR_ACCESSIBILITY_NO
    }
    private var audioTrack = ""
    private var textTrack = ""
    private val main = Handler(Looper.getMainLooper())
    private var source = ""
    private val playback = MediaPlaybackLifecycle()
    private val audioFocus = PamMediaAudioFocus(
        context,
        object : PamMediaAudioFocus.Listener {
            override fun pause() {
                // Another app's audio or unplugged headphones: like a native pause.
                playback.request(false)
                playback.focusGate(true)
                syncPlayback()
            }

            override fun hold(held: Boolean) {
                playback.focusGate(held)
                syncPlayback()
            }
        },
    )
    private var viewLifecycle: Lifecycle? = null
    private val viewLifecycleObserver = LifecycleEventObserver { _, _ -> syncViewLifecycle() }
    private var controls = true
    private var looping = false
    private var muted = false
    private var volume = 1f
    @Volatile private var rate = 1f
    private var resizeMode = 1
    private var currentTime = 0.0
    @Volatile private var preparedPlayer: MediaPlayer? = null
    @Volatile private var prepared = false
    private var bufferedPercentage = 0
    private var videoSurface: Surface? = null
    private var mediaController: MediaController? = null
    private var creatingPlayer = false
    @Volatile private var playerGeneration = 0L

    /** The MediaPlayer being created on [mediaExecutor], until it is handed to the main thread. */
    private var platformCreation: PlatformCreation? = null

    /** The next player connects to the video surface only after the previous one let go of it. */
    private val surfaceHandoff = PamSurfaceHandoff(
        schedule = { task, delayMs -> main.postDelayed(task, delayMs) },
        unschedule = { task -> main.removeCallbacks(task) },
    )

    /**
     * Creates the platform players, on [mediaExecutor]. Tests swap it for
     * one that throws: a creation that fails must still reach the main
     * thread, or the view never plays again.
     */
    internal var newPlatformPlayer: () -> MediaPlayer = ::MediaPlayer

    /** One MediaPlayer creation; [released] is set when the view gave it up before the hand-off. */
    private class PlatformCreation {
        var released: (() -> Unit)? = null
    }

    /** The current buffered player's first frame reached the surface before it reported ready. */
    private var frameBeforeReady = false
    private var frameRendered = false

    /**
     * Covered-route policy: while the route holding this player is covered
     * by a full-screen route (or its tab is inactive) the decoder, player
     * and video surface are released; they come back, at the same position
     * and play intent, when the route is visible again. `keepAliveWhenCovered`
     * opts out (audio that must continue under another screen).
     */
    private var keepAliveWhenCovered = false
    private var covered = false
    private var resumeSource = ""
    private var resumeAtSeconds = 0.0

    /**
     * Background suspension: while the app is in background the decoder,
     * player and video surface are released (keeping position and play
     * intent). On resume only a player with play intent is prepared again;
     * a paused one is restored on demand (play, seek). A view created or
     * given a source in background allocates nothing until then.
     */
    private var suspended = false
    private var pendingRestore = false

    /**
     * `idleSurface`: no player, decoder or cache work while true, but the
     * view and its TextureView stay mounted, so the same list cell playing
     * again reuses its surface instead of building a new video view.
     */
    private var idleSurface = false

    /**
     * `autoPlayVisible` (0 = off): [PamVisibleAutoplay] grants playback
     * while this share of the view shows and its list is at rest. Without the
     * grant the player is not created; a withdrawn grant pauses at once and
     * releases the decoder after [AUTOPLAY_RELEASE_MS], keeping the position.
     */
    private var autoplayFraction = 0f
    private var autoplayGroup = ""
    private var autoplayGrant = false
    private var autoplayObservers: PamVisibleAutoplay.Observers? = null
    private var thumbnailRequest: NativeImageRequest? = null
    private val autoplayRelease = Runnable { if (!autoplayGrant) releaseForAutoplay() }

    /** Views bound to a player `nativeRef` (`mediaClock`/`mediaProgress`), resolved by the renderer. */
    var boundViews: (() -> List<View>)? = null

    /**
     * `preloadSeconds` (forward buffer). Above 0 the media plays through the
     * buffered player a plugin installed ([exo]: pam-native-video's Media3
     * ExoPlayer), which keeps that much media ahead of the playhead; at 0, or
     * without that plugin, it keeps the platform MediaPlayer.
     */
    private var forwardBufferSeconds = 0
    private var startBufferMs = 0
    private var exo: PamBufferedPlayback? = null
    var onReady: (() -> Unit)? = null

    /** Ready with natural video size (px) and duration (s). */
    var onReadyDetails: ((Int, Int, Double) -> Unit)? = null
    var onLoadStart: (() -> Unit)? = null
    var onBuffering: ((Boolean) -> Unit)? = null
    var onProgress: ((Double, Double) -> Unit)? = null
    var onEnd: (() -> Unit)? = null
    var onError: ((String) -> Unit)? = null
    var onTracks: ((List<PamMediaTrack>) -> Unit)? = null
    var onCacheHit: ((String) -> Unit)? = null
    var onCacheMiss: ((String) -> Unit)? = null
    var onCacheProgress: ((String, Long, Long) -> Unit)? = null
    var onCacheReady: ((String, Long) -> Unit)? = null
    private var cacheRequest = MediaCacheRequest("", MEDIA_CACHE_NONE, null, 0, 0, null, false, false, false)
    private var sourceGeneration = 0L

    /** The cache work of the current source; cancelled with every new generation. */
    private var cacheHandle: MediaCacheHandle = MediaCacheHandle.NONE

    /**
     * A new source generation: callbacks of the previous one are ignored and
     * its cache work (a pending streamed copy, a download no other player
     * waits for) is cancelled, e.g. a viewer closed before the copy started.
     */
    private fun nextSourceGeneration() {
        sourceGeneration++
        cacheHandle.cancel()
        cacheHandle = MediaCacheHandle.NONE
    }

    /** Natural video size, cached from the prepared/size callbacks (no player query per layout). */
    private var videoWidthPx = 0
    private var videoHeightPx = 0

    /**
     * Progress polling: the player is queried on [mediaExecutor] (each query
     * is a binder call), the result is delivered on the main thread.
     */
    private var progressScheduled = false
    private val progress = object : Runnable {
        override fun run() {
            progressScheduled = false
            if (!shouldPollProgress()) return
            val bindings = bindingTargets()
            val exoPlayer = exo
            if (exoPlayer != null) {
                if (prepared && (onProgress != null || bindings.isNotEmpty()) && exoPlayer.isPlaying) {
                    val generation = playerGeneration
                    val position = exoPlayer.positionMs / 1_000.0
                    val duration = exoPlayer.durationMs / 1_000.0
                    onProgress?.invoke(position, duration)
                    if (generation == playerGeneration && shouldPollProgress()) {
                        updateBindings(bindings, position, duration, animate = true)
                    }
                }
                scheduleProgress(250)
                return
            }
            val player = preparedPlayer
            if (prepared && player != null && (onProgress != null || bindings.isNotEmpty())) {
                val generation = playerGeneration
                mediaExecutor.execute {
                    val sample = runCatching {
                        if (player.isPlaying) player.currentPosition to player.duration else null
                    }.getOrNull() ?: return@execute
                    main.post {
                        if (generation == playerGeneration && shouldPollProgress()) {
                            val position = sample.first / 1_000.0
                            val duration = sample.second.coerceAtLeast(0) / 1_000.0
                            onProgress?.invoke(position, duration)
                            if (generation == playerGeneration && shouldPollProgress()) {
                                updateBindings(bindingTargets(), position, duration, animate = true)
                            }
                        }
                    }
                }
            }
            scheduleProgress(250)
        }
    }

    private fun shouldPollProgress(): Boolean =
        prepared && playback.mayPlay && isAttachedToWindow &&
            !covered && !suspended && !hiddenRelease && !idleSurface

    private fun scheduleProgress(delayMs: Long = 0) {
        if (progressScheduled || !shouldPollProgress()) return
        progressScheduled = true
        main.postDelayed(progress, delayMs)
    }

    private fun stopProgressPolling() {
        main.removeCallbacks(progress)
        progressScheduled = false
    }

    private fun syncProgressPolling() {
        if (shouldPollProgress()) scheduleProgress() else stopProgressPolling()
    }

    /** Runs a player command off the UI thread, in order with creation and release. */
    private fun command(block: (MediaPlayer) -> Unit) {
        val player = preparedPlayer ?: return
        val generation = playerGeneration
        mediaExecutor.execute {
            if (generation == playerGeneration && preparedPlayer === player) runCatching { block(player) }
        }
    }

    init {
        addView(
            video,
            LayoutParams(LayoutParams.MATCH_PARENT, LayoutParams.MATCH_PARENT).apply {
                gravity = android.view.Gravity.CENTER
            },
        )
        addView(
            poster,
            LayoutParams(LayoutParams.MATCH_PARENT, LayoutParams.MATCH_PARENT),
        )
        addView(
            captions,
            LayoutParams(LayoutParams.WRAP_CONTENT, LayoutParams.WRAP_CONTENT).apply {
                gravity = android.view.Gravity.BOTTOM or android.view.Gravity.CENTER_HORIZONTAL
            },
        )
        video.surfaceTextureListener = this
        clipChildren = true
        clipToPadding = true
    }

    fun setSource(value: String) {
        if (source == value) return
        if (value != failedSource) {
            failedSource = null
            playbackRecoveries = 0
            removeCallbacks(recoverPlayback)
        }
        source = value
        if (value != resumeSource) {
            resumeSource = ""
            resumeAtSeconds = 0.0
        }
        nextSourceGeneration()
        // Resolving the next source may wait on disk/network or fail before
        // prepareMedia. Stop the previous item and invalidate its listeners now.
        releasePlayer()
        pendingRestore = false
        if (value.isNotEmpty() && appInBackground && !keepAliveWhenCovered) suspended = true
        if (value.isEmpty() || covered || suspended || hiddenRelease || idleSurface) {
            // A covered (or hidden, or idle) route prepares its player when it is visible again;
            // a suspended app when it is active again.
            if (suspended && value.isNotEmpty()) pendingRestore = true
        } else if (autoplayFraction > 0f && !autoplayGrant) {
            // Visible autoplay: prepared once the policy grants playback.
            stopScreenWatcher()
        } else if (!awaitScreen()) {
            val uri = Uri.parse(value)
            val resolved = runCatching {
                when {
                    uri.scheme == null -> {
                        val root = File(context.filesDir, "pam-files").canonicalFile
                        val file = File(root, value).canonicalFile
                        require(file.path.startsWith(root.path + File.separator)) {
                            "Media path escapes the application sandbox"
                        }
                        require(file.isFile) { "Media does not exist." }
                        Uri.fromFile(file)
                    }
                    uri.scheme.equals("pam-file", ignoreCase = true) ->
                        Uri.fromFile(resolvePamMediaFile(File(context.filesDir, "pam-files"), value))
                    else -> uri
                }
            }.getOrElse {
                onError?.invoke(it.message ?: "Media source is invalid.")
                return
            }
            val generation = sourceGeneration
            cacheHandle = mediaCache.resolve(
                cacheRequest.copy(source = value),
                MediaCacheCallbacks(
                    hit = { if (generation == sourceGeneration) onCacheHit?.invoke(it) },
                    miss = { if (generation == sourceGeneration) onCacheMiss?.invoke(it) },
                    progress = { key, loaded, total ->
                        if (generation == sourceGeneration) onCacheProgress?.invoke(key, loaded, total)
                    },
                    ready = { key, bytes -> if (generation == sourceGeneration) onCacheReady?.invoke(key, bytes) },
                    error = { if (generation == sourceGeneration) onError?.invoke(it) },
                ),
            ) { cached ->
                if (generation == sourceGeneration && !covered && !suspended && !hiddenRelease && !idleSurface) {
                    prepareMedia(
                        if (shouldUseResolvedMediaUri(cached == Uri.EMPTY, cached.scheme)) {
                            resolved
                        } else {
                            cached
                        },
                    )
                }
            }
        }
    }

    fun setThumbnail(request: NativeImageRequest?) {
        thumbnailRequest = request
        if (frameRendered) {
            // A renewed poster must never cover a rendered, paused frame.
            // Keep only its request; releasePlayer restores it when needed.
            imageLoader.cancel(poster)
            poster.visibility = GONE
            return
        }
        if (autoplayFraction > 0f && !autoplayGrant) {
            // Visible autoplay: the poster is decoded when playback is granted
            // (it shapes the first frames); until then whatever the
            // application draws under the player shows through.
            imageLoader.cancel(poster)
            poster.setImageDrawable(null)
            poster.visibility = GONE
            return
        }
        if (request == null || request.source.isBlank()) {
            imageLoader.cancel(poster)
            poster.visibility = GONE
            return
        }
        poster.visibility = VISIBLE
        imageLoader.load(request, poster, NativeImageCallbacks())
    }

    /**
     * `preloadSeconds` (forward buffer) and `startBufferMs` (media buffered
     * before playback starts, ExoPlayer `bufferForPlaybackMs`) together, so a
     * render that changes both re-prepares the player once.
     */
    fun setBufferTargets(forwardSeconds: Int, startMs: Int) {
        val seconds = forwardSeconds.coerceIn(0, 300)
        val start = startMs.coerceIn(0, 30_000)
        if (forwardBufferSeconds == seconds && startBufferMs == start) return
        forwardBufferSeconds = seconds
        startBufferMs = start
        if (source.isNotEmpty()) {
            val current = source
            source = ""
            setSource(current)
        }
    }

    fun setForwardBufferSeconds(seconds: Int) = setBufferTargets(seconds, startBufferMs)

    fun setCacheRequest(request: MediaCacheRequest) {
        if (cacheRequest == request) return
        cacheRequest = request
        if (source.isNotEmpty()) {
            val current = source
            source = ""
            setSource(current)
        }
    }

    fun setAutoPlay(value: Boolean) {
        playback.autoPlay(value)
        if (value) restoreOnDemand()
        syncPlayback()
    }

    fun setAutoPlayVisible(fraction: Float) {
        val value = if (fraction.isFinite()) fraction.coerceIn(0f, 1f) else 0f
        if (value == autoplayFraction) return
        val enabling = autoplayFraction == 0f
        autoplayFraction = value
        if (value > 0f) {
            if (enabling) {
                autoplayGrant = false
                playback.visibleGate(false)
                // A player prepared before the policy took over waits for its grant.
                if (preparedPlayer != null || exo != null || creatingPlayer) releaseForAutoplay()
                // No TextureView (nor its SurfaceTexture) for a card that never plays.
                if (video.parent === this) removeViewInLayout(video)
                setThumbnail(thumbnailRequest)
            }
            if (isAttachedToWindow) PamVisibleAutoplay.join(this)
        } else {
            PamVisibleAutoplay.leave(this)
            removeCallbacks(autoplayRelease)
            autoplayGrant = false
            playback.visibleGate(true)
            setThumbnail(thumbnailRequest)
            if (isAttachedToWindow && !covered && !suspended) ensureVideoAttached()
            prepareIfIdle()
        }
        syncPlayback()
    }

    fun setAutoPlayGroup(value: String) {
        if (autoplayGroup == value) return
        autoplayGroup = value
        PamVisibleAutoplay.schedule()
    }

    internal val autoplayThreshold: Float get() = autoplayFraction
    internal val autoplayGroupName: String get() = autoplayGroup

    /** True while a player exists or is being created (tests, diagnostics). */
    internal val holdsPlayer: Boolean get() = preparedPlayer != null || exo != null || creatingPlayer

    /** True while a player waits for the previous one to let go of the surface (tests, diagnostics). */
    internal val surfaceHandoffPending: Boolean get() = surfaceHandoff.pending

    /** True while the visible-autoplay policy lets this player play (tests, diagnostics). */
    internal val autoplayGranted: Boolean get() = autoplayGrant

    /** Share of the view inside the window (clipped by its scrolling ancestors); [rect] gets the visible part. */
    internal fun visibleFraction(rect: android.graphics.Rect): Float {
        if (!isAttachedToWindow || !isShown || windowVisibility != VISIBLE || width <= 0 || height <= 0 ||
            covered || suspended || hiddenRelease || idleSurface || source.isEmpty()
        ) {
            return 0f
        }
        if (!getGlobalVisibleRect(rect)) return 0f
        return (rect.width().toFloat() * rect.height()) / (width.toFloat() * height)
    }

    /** The policy's decision: playback granted (prepare and play) or withdrawn (pause, release later). */
    internal fun grantAutoplay(granted: Boolean) {
        if (autoplayFraction == 0f || granted == autoplayGrant) return
        autoplayGrant = granted
        playback.visibleGate(granted)
        removeCallbacks(autoplayRelease)
        if (granted) {
            setThumbnail(thumbnailRequest)
            syncProgressPolling()
            prepareIfIdle()
        } else {
            postDelayed(autoplayRelease, AUTOPLAY_RELEASE_MS)
        }
        syncPlayback()
    }

    internal fun installAutoplayObservers() {
        val observers = autoplayObservers ?: PamVisibleAutoplay.Observers().also { autoplayObservers = it }
        removeAutoplayObservers()
        val tree = viewTreeObserver
        tree.addOnScrollChangedListener(observers)
        tree.addOnGlobalLayoutListener(observers)
        observers.observer = tree
    }

    internal fun removeAutoplayObservers() {
        val observers = autoplayObservers ?: return
        val tree = observers.observer?.takeIf { it.isAlive } ?: viewTreeObserver.takeIf { it.isAlive }
        tree?.removeOnScrollChangedListener(observers)
        tree?.removeOnGlobalLayoutListener(observers)
        observers.observer = null
    }

    /** Prepares the source when nothing holds it back and no player exists yet. */
    private fun prepareIfIdle() {
        if (!isAttachedToWindow || source.isEmpty() || preparedPlayer != null || exo != null || creatingPlayer ||
            covered || suspended || hiddenRelease || idleSurface
        ) {
            return
        }
        ensureVideoAttached()
        syncProgressPolling()
        val current = source
        source = ""
        setSource(current)
    }

    /** Frees a player whose grant was withdrawn; its position resumes the next grant. */
    private fun releaseForAutoplay() {
        if (preparedPlayer == null && exo == null && !creatingPlayer) return
        rememberAutoplayPosition()
        releaseDecoder()
        setThumbnail(thumbnailRequest)
    }

    private fun rememberAutoplayPosition() {
        if (autoplayFraction == 0f || !prepared || source.isEmpty()) return
        val total = duration
        val position = currentPosition
        // Stopped at its end: the next grant starts over.
        autoplayPositions.put(source, if (total > 0 && position >= total - 250) 0.0 else position / 1_000.0)
    }

    fun setKeepAliveWhenCovered(value: Boolean) {
        if (keepAliveWhenCovered == value) return
        keepAliveWhenCovered = value
        syncVisibility()
    }

    fun setControls(value: Boolean) {
        controls = value
        mediaController = if (value) {
            (mediaController ?: MediaController(context)).also {
                it.setAnchorView(this)
                it.setMediaPlayer(this)
                it.isEnabled = prepared
            }
        } else {
            mediaController?.hide()
            null
        }
    }

    fun setLoop(value: Boolean) {
        looping = value
        exo?.setLooping(value)
        command { it.isLooping = value }
    }

    fun setMuted(value: Boolean) {
        muted = value
        val actual = audioLevel()
        exo?.setVolume(actual)
        command { it.setVolume(actual, actual) }
        syncAudioFocus()
    }

    fun setVolume(value: Float) {
        volume = value.coerceIn(0f, 1f)
        val actual = audioLevel()
        exo?.setVolume(actual)
        command { it.setVolume(actual, actual) }
        syncAudioFocus()
    }
    fun seek(seconds: Double) {
        currentTime = seconds.coerceAtLeast(0.0)
        if (pendingRestore && !suspended && !covered) {
            // A seek on a suspended paused player draws that frame on demand.
            resumeSource = source
            resumeAtSeconds = currentTime
            restoreOnDemand()
            return
        }
        if (prepared) seekTo((currentTime * 1_000).toInt())
    }
    fun setPlaybackRate(value: Float) {
        rate = value.coerceIn(0.25f, 4f)
        syncPlayback()
    }

    override val sharedFit: Int?
        get() = when (resizeMode) {
            1 -> PamSharedFit.COVER
            2 -> PamSharedFit.CONTAIN
            3 -> PamSharedFit.FILL
            else -> null
        }

    /** A frame is on the surface: the poster went away after the first one. */
    private val frameShown: Boolean
        get() = prepared && video.isAvailable && video.visibility == VISIBLE &&
            poster.visibility != VISIBLE && videoWidthPx > 0 && videoHeightPx > 0

    override val hasSharedContent: Boolean
        get() = frameShown || (poster.visibility == VISIBLE && poster.hasSharedContent)

    /**
     * The frame on screen (a bounded copy of the surface, so a closing
     * viewer keeps its current frame) or else the poster.
     */
    override fun sharedContent(): PamSharedContent? {
        if (frameShown && video.width > 0 && video.height > 0) {
            val scale = minOf(1f, SHARED_FRAME_MAX_PX / maxOf(video.width, video.height))
            val frame = runCatching {
                video.getBitmap(
                    (video.width * scale).toInt().coerceAtLeast(1),
                    (video.height * scale).toInt().coerceAtLeast(1),
                )
            }.getOrNull()
            if (frame != null) {
                return PamSharedContent(
                    android.graphics.drawable.BitmapDrawable(resources, frame),
                    videoWidthPx,
                    videoHeightPx,
                    owned = frame,
                )
            }
        }
        return if (poster.visibility == VISIBLE) poster.sharedContent() else null
    }

    /**
     * The poster slot shows the picture that flew in until the real poster
     * decodes (the loader replaces it) or the first frame hides the poster:
     * a video opened from a thumbnail never shows a black frame.
     */
    override fun adoptSharedPlaceholder(content: PamSharedContent): Boolean {
        if (hasSharedContent) return false
        poster.setImageDrawable(content.drawable)
        poster.visibility = VISIBLE
        return true
    }

    fun setResizeMode(value: Int) {
        resizeMode = value.coerceIn(1, 5)
        poster.scaleType = when (resizeMode) {
            2 -> android.widget.ImageView.ScaleType.FIT_CENTER
            3 -> android.widget.ImageView.ScaleType.FIT_XY
            4, 5 -> android.widget.ImageView.ScaleType.CENTER
            else -> android.widget.ImageView.ScaleType.CENTER_CROP
        }
        video.post(::applyVideoTransform)
    }

    fun onHostPause() {
        playback.hostActive(false)
        syncPlayback()
    }

    fun onHostResume() {
        playback.hostActive(true)
        if (suspended) {
            suspended = false
            if (idleSurface) {
                if (!covered) ensureVideoAttached()
            } else if (playback.wantsPlay) {
                // Only the player with play intent comes back now.
                restoreOnDemand()
            }
        }
        syncVisibility()
    }

    /** App in background: frees the decoder unless `keepAliveWhenCovered`. */
    fun onHostBackground() {
        if (keepAliveWhenCovered || suspended) return
        suspended = true
        if (source.isEmpty()) return
        if (idleSurface) {
            // The retained empty surface goes too: its GPU buffers are freed in background.
            if (video.parent === this) removeViewInLayout(video)
        } else if (!covered) {
            releaseDecoder()
        }
        pendingRestore = true
    }

    private fun restoreOnDemand() {
        if (!pendingRestore || suspended || covered || hiddenRelease || idleSurface || source.isEmpty()) return
        restoreAfterCover()
    }

    /** A track id from onTracks, or "" for the source's default audio. */
    fun setAudioTrack(value: String) {
        if (audioTrack == value) return
        audioTrack = value
        exo?.selectTracks(audioTrack, textTrack)
    }

    /** A text track id from onTracks, or "" for no subtitles. */
    fun setTextTrack(value: String) {
        if (textTrack == value) return
        textTrack = value
        if (value.isEmpty()) showCaptions("")
        exo?.selectTracks(audioTrack, textTrack)
    }

    private fun showCaptions(text: String) {
        val shown = text.isNotEmpty() && textTrack.isNotEmpty()
        if (shown) captions.text = text
        captions.visibility = if (shown) VISIBLE else GONE
    }

    fun setIdleSurface(value: Boolean) {
        if (idleSurface == value) return
        idleSurface = value
        if (value) {
            stopProgressPolling()
            // An idle cell starts over when it plays again (no resume point).
            resumeSource = ""
            resumeAtSeconds = 0.0
            nextSourceGeneration()
            releasePlayer()
            pendingRestore = false
            return
        }
        if (covered || suspended || hiddenRelease) {
            // Prepared when the route is visible / the app is active again.
            if (suspended && source.isNotEmpty()) pendingRestore = true
            return
        }
        restoreAfterCover()
    }

    /** True while the view keeps only its empty surface (tests, diagnostics). */
    internal val holdsIdleSurface: Boolean get() = idleSurface && preparedPlayer == null && exo == null && !creatingPlayer

    /** The TextureView kept by an idle view (tests, diagnostics). */
    internal val surfaceView: View get() = video

    /** True while background suspension holds this player released (tests, diagnostics). */
    internal val releasedForBackground: Boolean get() = suspended

    /** True while a released paused player waits for play or seek (tests, diagnostics). */
    internal val awaitingRestore: Boolean get() = pendingRestore

    /**
     * The source whose player failed: the failed player is released (poster
     * shown) and the source prepares again when the view is attached or shown
     * again, or after a backoff while it stays on screen ([recoverPlayback]).
     * A rate-limited feed video recovers instead of staying black until rebound.
     */
    private var failedSource: String? = null
    private var playbackRecoveries = 0
    private val recoverPlayback = Runnable { recoverFailedPlayback(force = false) }

    private fun playerFailed(transient: Boolean) {
        releasePlayer()
        failedSource = source.takeIf(String::isNotEmpty)
        removeCallbacks(recoverPlayback)
        if (transient && playbackRecoveries < MAX_PLAYBACK_RECOVERIES) {
            postDelayed(recoverPlayback, mediaBackoffMs(playbackRecoveries + 2, kotlin.random.Random.nextDouble()))
        }
    }

    private fun playbackRecovered() {
        failedSource = null
        playbackRecoveries = 0
        removeCallbacks(recoverPlayback)
    }

    /** Prepares a failed source again; [force] when the view just came back (attached or shown). */
    private fun recoverFailedPlayback(force: Boolean) {
        val failed = failedSource ?: return
        if (failed != source || exo != null || preparedPlayer != null || creatingPlayer) return
        if (!isAttachedToWindow || !isShown || windowVisibility != VISIBLE) return
        if (covered || suspended || hiddenRelease || idleSurface) return
        if (force) {
            playbackRecoveries = 0
        } else {
            if (!onScreen()) return
            playbackRecoveries++
        }
        removeCallbacks(recoverPlayback)
        val current = source
        source = ""
        setSource(current)
    }

    private fun syncVisibility() {
        val shown = isShown && windowVisibility == VISIBLE
        if (shown && failedSource != null) post { recoverFailedPlayback(force = true) }
        playback.visibility(isAttachedToWindow, shown)
        syncCoverage()
        syncHiddenRelease(shown)
        syncPlayback()
    }

    /**
     * A player hidden without being covered (an inactive tab kept attached,
     * a GONE subtree, the app window hidden) kept its MediaCodec, surface and
     * worker busy: after [HIDDEN_RELEASE_MS] it is released like a covered
     * route and comes back at the same position when shown again.
     */
    private var hiddenRelease = false
    private val releaseHidden = Runnable {
        if (isAttachedToWindow && !covered && !keepAliveWhenCovered && !(isShown && windowVisibility == VISIBLE)) {
            hiddenRelease = true
            releaseDecoder()
        }
    }

    private fun syncHiddenRelease(shown: Boolean) {
        if (!isAttachedToWindow || keepAliveWhenCovered || shown) {
            removeCallbacks(releaseHidden)
            if (hiddenRelease && isAttachedToWindow && shown) {
                hiddenRelease = false
                if (!covered && !suspended && !idleSurface) restoreAfterCover()
            }
            return
        }
        if (!hiddenRelease) {
            removeCallbacks(releaseHidden)
            postDelayed(releaseHidden, HIDDEN_RELEASE_MS)
        }
    }

    /** A route about to show (a push laid out first) is not covering: the player prepares while it lays out. */
    override fun onRouteCoverageChanged() {
        if (isAttachedToWindow) syncVisibility()
    }

    private fun syncCoverage() {
        val nowCovered = isAttachedToWindow && !keepAliveWhenCovered &&
            PamRouteCoverage.isCovered(this, revealing = true)
        if (nowCovered == covered) return
        covered = nowCovered
        if (nowCovered) releaseDecoder() else if (!suspended && !hiddenRelease && !idleSurface) restoreAfterCover() else if (!suspended && idleSurface) ensureVideoAttached()
    }

    /** Frees the decoder, player and video surface (covered route, background), keeping its position. */
    private fun releaseDecoder() {
        stopProgressPolling()
        if (source.isNotEmpty() && prepared) {
            resumeSource = source
            resumeAtSeconds = currentPosition / 1_000.0
        }
        nextSourceGeneration()
        releasePlayer()
        // Detaching the TextureView destroys its SurfaceTexture (GPU buffers).
        if (video.parent === this) removeViewInLayout(video)
        requestLayout()
    }

    private fun restoreAfterCover() {
        pendingRestore = false
        ensureVideoAttached()
        syncProgressPolling()
        if (source.isNotEmpty() && preparedPlayer == null && exo == null && !creatingPlayer) {
            val current = source
            source = ""
            setSource(current)
        }
    }

    private fun ensureVideoAttached() {
        // Visible autoplay: the video surface exists only while playback is granted.
        if (autoplayFraction > 0f && !autoplayGrant) return
        if (video.parent == null) {
            addView(
                video,
                0,
                LayoutParams(LayoutParams.MATCH_PARENT, LayoutParams.MATCH_PARENT).apply {
                    gravity = android.view.Gravity.CENTER
                },
            )
        }
    }

    /** True while the covered-route policy holds this player released (tests, diagnostics). */
    internal val releasedForCover: Boolean get() = covered

    private fun startPositionSeconds(): Double = when {
        resumeSource.isNotEmpty() && resumeSource == source -> resumeAtSeconds
        // A recycled view playing a source again resumes where it stopped (React Native feed rule).
        autoplayFraction > 0f -> autoplayPositions.get(source) ?: currentTime
        else -> currentTime
    }

    private fun bindingTargets(): List<View> {
        val ref = getTag(dev.pam.nativeapp.R.id.pam_native_ref) as? String ?: return emptyList()
        val all = boundViews?.invoke() ?: return emptyList()
        if (all.isEmpty()) return emptyList()
        return all.filter {
            it.getTag(dev.pam.nativeapp.R.id.pam_media_clock) == ref ||
                it.getTag(dev.pam.nativeapp.R.id.pam_media_progress) == ref
        }
    }

    /** `mediaClock` texts and `mediaProgress` fills follow the player natively. */
    private fun updateBindings(targets: List<View>, position: Double, duration: Double, animate: Boolean) {
        if (targets.isEmpty()) return
        val ref = getTag(dev.pam.nativeapp.R.id.pam_native_ref) as? String ?: return
        for (target in targets) {
            if (target.getTag(dev.pam.nativeapp.R.id.pam_media_clock) == ref && target is TextView) {
                val format = target.getTag(dev.pam.nativeapp.R.id.pam_media_clock_format) as? Int
                    ?: PamMediaClock.ELAPSED
                val text = PamMediaClock.format(format, position, duration)
                if (!target.text.contentEquals(text)) target.text = text
            }
            if (target.getTag(dev.pam.nativeapp.R.id.pam_media_progress) == ref) {
                val fraction = PamMediaClock.fraction(position, duration)
                target.pivotX = if (target.layoutDirection == LAYOUT_DIRECTION_RTL) target.width.toFloat() else 0f
                if (animate && fraction >= target.scaleX && fraction - target.scaleX < 0.25f) {
                    // Linear to the next sample: smooth without a per-frame callback here.
                    target.animate().scaleX(fraction).setDuration(250).setInterpolator(linear).start()
                } else {
                    target.animate().cancel()
                    target.scaleX = fraction
                }
            }
        }
    }

    /** Applies the position at once (ready, seek, end) instead of waiting for a tick. */
    private fun refreshBindings(position: Double, duration: Double) {
        updateBindings(bindingTargets(), position, duration, animate = false)
    }

    private fun syncViewLifecycle() {
        // Route fragments attach their view before RESUMED. Observe the later
        // transition independently of Activity callbacks and playback intent.
        playback.ownerActive(viewLifecycle?.currentState?.isAtLeast(Lifecycle.State.RESUMED) != false)
        syncVisibility()
    }

    private fun syncPlayback() {
        syncPlayingEffects()
        if (!prepared) return
        val exoPlayer = exo
        if (exoPlayer != null) {
            if (playback.mayPlay) exoPlayer.play(rate) else exoPlayer.pause()
            return
        }
        command(::applyPlayback)
    }

    /**
     * What a playing video holds beyond its decoder: the screen stays on
     * while it plays (loops, a viewer) and, with sound, the audio focus, so
     * it does not play over other apps and pauses when they take the audio.
     * A paused, muted, finished, hidden or released player holds neither.
     */
    private fun syncPlayingEffects() {
        val active = prepared && isAttachedToWindow
        if (active && playback.wantsFocus && audioLevel() > 0f) {
            if (!audioFocus.requested) playback.focusGate(audioFocus.acquire())
        } else {
            audioFocus.abandon()
            playback.focusGate(true)
        }
        val screenOn = active && playback.mayPlay
        if (keepScreenOn != screenOn) keepScreenOn = screenOn
        syncProgressPolling()
    }

    /** Muting releases the focus, unmuting a playing player asks for it. */
    private fun syncAudioFocus() {
        val before = playback.mayPlay
        syncPlayingEffects()
        if (playback.mayPlay != before) syncPlayback()
    }

    /** True while this player holds the audio focus (tests, diagnostics). */
    internal val holdsAudioFocus: Boolean get() = audioFocus.requested

    /** The only start path, evaluated on the worker immediately before playback. */
    private fun applyPlayback(player: MediaPlayer) {
        if (!prepared || preparedPlayer !== player) return
        if (playback.mayPlay) {
            // PlaybackParams itself can start Android MediaPlayer. Set it only
            // inside this same foreground/visibility gate, including warm players.
            applyRate(player, rate)
            if (!player.isPlaying) player.start()
        } else if (player.isPlaying) {
            player.pause()
        }
    }

    /**
     * MediaPlayer construction, data source, surface, prepare and release
     * are binder round-trips to mediaserver: on the S10 a feed settle that
     * swapped the playing video blocked the UI thread ~95 ms inside one
     * mount. They run on [mediaExecutor] (a thread without a Looper, so the
     * player's callbacks still arrive on the main thread); [playerGeneration]
     * drops a player whose source changed while it was being created.
     */
    private fun prepareMedia(uri: Uri) {
        // setSource already released the old item. Only a resolution that
        // finds another player installed needs to release anything again.
        if (holdsPlayer) releasePlayer()
        pamForwardBuffer(forwardBufferSeconds, startBufferMs)?.let { buffer ->
            val provider = pamBufferedPlaybackProvider()
            if (provider != null) {
                prepareExo(uri, buffer, provider)
                return
            }
        }
        creatingPlayer = true
        onLoadStart?.invoke()
        // A buffered player being released, or a MediaPlayer given up while
        // it was being created, may still hold the surface; releasePlayer()
        // drops a creation still waiting here.
        surfaceHandoff.whenFree(buffered = false) { preparePlatform(uri) }
    }

    private fun preparePlatform(uri: Uri) {
        val generation = playerGeneration
        val surface = videoSurface
        val appContext = context.applicationContext
        val creation = PlatformCreation()
        platformCreation = creation
        creatingPlayer = true
        val createPlayer = newPlatformPlayer
        mediaExecutor.execute {
            // Everything that can throw stays inside runCatching: an exception
            // escaping this task would end the app, and the hand-off below
            // would never run (the next players would wait for it forever).
            var created: MediaPlayer? = null
            val failure = runCatching {
                val player = createPlayer()
                created = player
                installListeners(player, generation)
                player.setSurface(surface)
                if (mediaDataSourceUsesNetworkString(uri.scheme)) {
                    player.setDataSource(uri.toString())
                } else {
                    player.setDataSource(appContext, uri)
                }
                player.prepareAsync()
            }.exceptionOrNull()
            val player = created
            main.post {
                if (generation != playerGeneration) {
                    if (player != null) discard(player, creation.released) else creation.released?.invoke()
                    return@post
                }
                creatingPlayer = false
                platformCreation = null
                if (failure != null || player == null) {
                    if (player != null) discard(player, surfaceHandoff.platformReleasing())
                    onError?.invoke(failure?.message ?: "Media source could not be prepared.")
                    poster.visibility = VISIBLE
                    return@post
                }
                preparedPlayer = player
                if (videoSurface !== surface) runCatching { player.setSurface(videoSurface) }
            }
        }
    }

    private fun prepareExo(uri: Uri, buffer: PamForwardBuffer, provider: PamBufferedPlaybackProvider) {
        onLoadStart?.invoke()
        val generation = playerGeneration
        val player = runCatching {
            provider.create(mediaContext(context), uri, buffer, PamCoreMediaLoadPolicy, exoListener(generation))
        }.getOrElse {
            onError?.invoke(it.message ?: "Media source could not be prepared.")
            poster.visibility = VISIBLE
            return
        }
        exo = player
        // It loads and buffers at once; it connects to the surface once the
        // previous player (of either kind) let go of it.
        surfaceHandoff.whenFree(buffered = true) { player.setSurface(videoSurface) }
        if (audioTrack.isNotEmpty() || textTrack.isNotEmpty()) player.selectTracks(audioTrack, textTrack)
    }

    private fun exoListener(generation: Long) = object : PamBufferedPlayback.Listener {
        private fun current(): PamBufferedPlayback? = exo.takeIf { generation == playerGeneration }

        override fun onPrepared(width: Int, height: Int, durationMs: Long) {
            val player = current() ?: return
            prepared = true
            playbackRecovered()
            videoWidthPx = width
            videoHeightPx = height
            player.setLooping(looping)
            player.setVolume(audioLevel())
            val startAt = startPositionSeconds()
            if (startAt > 0) player.seekTo((startAt * 1_000).toLong())
            syncPlayback()
            refreshBindings(startAt, durationMs / 1_000.0)
            mediaController?.isEnabled = true
            applyVideoTransform()
            // Ready is announced after the first frame: when that frame was
            // latched already, the poster goes now, not on a next frame (a
            // paused player draws none; a playing one only after play()).
            // A resume (seek above) waits for the frame at its position.
            if (frameBeforeReady && startAt <= 0) {
                frameRendered = true
                poster.visibility = GONE
            }
            onReady?.invoke()
            onReadyDetails?.invoke(width, height, durationMs / 1_000.0)
        }

        override fun onVideoSize(width: Int, height: Int) {
            current() ?: return
            videoWidthPx = width
            videoHeightPx = height
            applyVideoTransform()
        }

        override fun onBuffering(buffering: Boolean) {
            current() ?: return
            onBuffering?.invoke(buffering)
        }

        override fun onCompletion() {
            val player = current() ?: return
            if (!looping) refreshBindings(player.durationMs / 1_000.0, player.durationMs / 1_000.0)
            playback.completed(looping)
            onEnd?.invoke()
            syncPlayback()
        }

        override fun onTracks(tracks: List<PamMediaTrack>) {
            current() ?: return
            onTracks?.invoke(tracks)
        }

        override fun onCues(text: String) {
            current() ?: return
            showCaptions(text)
        }

        override fun onError(message: String, transient: Boolean) {
            current() ?: return
            prepared = false
            showPoster()
            mediaController?.isEnabled = false
            onError?.invoke(message)
            if (generation == playerGeneration) playerFailed(transient)
        }
    }

    private fun seekPrepared(player: MediaPlayer, seconds: Double) {
        val positionMs = (seconds.coerceAtLeast(0.0) * 1_000).toLong()
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            player.seekTo(positionMs, MediaPlayer.SEEK_CLOSEST)
        } else {
            player.seekTo(positionMs.coerceAtMost(Int.MAX_VALUE.toLong()).toInt())
        }
    }

    private fun installListeners(player: MediaPlayer, generation: Long) {
        player.setOnPreparedListener {
            if (generation != playerGeneration) return@setOnPreparedListener
            // Prepared before the creation hand-off ran: adopt it now.
            if (preparedPlayer == null) preparedPlayer = it
            if (preparedPlayer !== it) return@setOnPreparedListener
            prepared = true
            videoWidthPx = it.videoWidth
            videoHeightPx = it.videoHeight
            val loop = looping
            val level = audioLevel()
            val startAt = startPositionSeconds()
            refreshBindings(startAt, it.duration.coerceAtLeast(0) / 1_000.0)
            syncPlayingEffects()
            mediaExecutor.execute {
                if (generation != playerGeneration || preparedPlayer !== it) return@execute
                runCatching {
                    it.isLooping = loop
                    it.setVolume(level, level)
                    if (startAt > 0 || !playback.mayPlay) {
                        // A paused player (autoPlay=false) draws the frame at
                        // currentTime, like expo-video: MediaPlayer renders
                        // nothing on its surface until it starts or seeks.
                        seekPrepared(it, startAt)
                    }
                    applyPlayback(it)
                }
            }
            mediaController?.isEnabled = true
            applyVideoTransform()
            onReady?.invoke()
            onReadyDetails?.invoke(it.videoWidth, it.videoHeight, it.duration.coerceAtLeast(0) / 1_000.0)
        }
        player.setOnVideoSizeChangedListener { _, width, height ->
            if (generation == playerGeneration && width > 0 && height > 0) {
                videoWidthPx = width
                videoHeightPx = height
                applyVideoTransform()
            }
        }
        player.setOnInfoListener { _, what, _ ->
            if (generation == playerGeneration) {
                when (what) {
                    MediaPlayer.MEDIA_INFO_BUFFERING_START -> onBuffering?.invoke(true)
                    MediaPlayer.MEDIA_INFO_BUFFERING_END -> onBuffering?.invoke(false)
                }
            }
            false
        }
        player.setOnCompletionListener {
            if (generation != playerGeneration) return@setOnCompletionListener
            if (!looping) {
                val end = it.duration.coerceAtLeast(0) / 1_000.0
                refreshBindings(end, end)
            }
            playback.completed(looping)
            onEnd?.invoke()
            syncPlayback()
        }
        player.setOnBufferingUpdateListener { _, percentage ->
            if (generation == playerGeneration) bufferedPercentage = percentage.coerceIn(0, 100)
        }
        player.setOnErrorListener { _, what, extra ->
            if (generation == playerGeneration) {
                prepared = false
                showPoster()
                mediaController?.isEnabled = false
                onError?.invoke("Media playback failed ($what/$extra)")
                // MediaPlayer reports no HTTP status: I/O and timeouts are worth another try.
                if (generation == playerGeneration) {
                    playerFailed(
                        extra == MediaPlayer.MEDIA_ERROR_IO ||
                            extra == MediaPlayer.MEDIA_ERROR_TIMED_OUT ||
                            what == MediaPlayer.MEDIA_ERROR_SERVER_DIED,
                    )
                }
            }
            true
        }
    }

    private fun releasePlayer() {
        prepared = false
        // An idle surface keeps its last texture. Keep its contain/cover
        // geometry too, otherwise the next layout stretches that texture
        // behind the poster while a sheet covers the player.
        if (!idleSurface) {
            videoWidthPx = 0
            videoHeightPx = 0
        }
        creatingPlayer = false
        surfaceHandoff.cancel()
        // A MediaPlayer still being created connects to the surface before it
        // is discarded, and its discard is queued only once the creation is
        // back here: every next player, a MediaPlayer too, waits for it.
        platformCreation?.released = surfaceHandoff.creationReleasing()
        platformCreation = null
        frameBeforeReady = false
        frameRendered = false
        playerGeneration++
        stopProgressPolling()
        bufferedPercentage = 0
        mediaController?.isEnabled = false
        preparedPlayer?.let { discard(it, surfaceHandoff.platformReleasing()) }
        preparedPlayer = null
        exo?.let { it.release(surfaceHandoff.bufferedReleasing()) }
        exo = null
        showCaptions("")
        syncPlayingEffects()
        showPoster()
    }

    /**
     * Stops and frees a player off the UI thread (release() waits for
     * mediaserver), then runs [released] on the main thread.
     */
    private fun discard(player: MediaPlayer, released: (() -> Unit)?) {
        mediaExecutor.execute {
            runCatching { player.setSurface(null) }
            runCatching { player.reset() }
            runCatching { player.release() }
            if (released != null) main.post(released)
        }
    }

    private fun audioLevel(): Float = if (muted) 0f else volume

    override fun onLayout(changed: Boolean, left: Int, top: Int, right: Int, bottom: Int) {
        super.onLayout(changed, left, top, right, bottom)
        applyVideoTransform()
    }

    override fun onSizeChanged(w: Int, h: Int, oldw: Int, oldh: Int) {
        super.onSizeChanged(w, h, oldw, oldh)
        if (h != oldh) layoutCaptions(h)
    }

    private fun layoutCaptions(height: Int) {
        val size = height * 0.045f
        captions.setTextSize(android.util.TypedValue.COMPLEX_UNIT_PX, size)
        val pad = (size * 0.35f).toInt()
        captions.setPadding(pad * 2, pad / 2, pad * 2, pad / 2)
        (captions.layoutParams as LayoutParams).bottomMargin = (height * 0.07f).toInt()
    }

    private fun applyVideoTransform() {
        // Until the player reports the video size, the poster (a frame of the
        // same video) gives its shape: the first frames, often drawn before
        // the size arrives, were stretched over the whole box for a frame or
        // two, covering what shows around a contained video (a blurred
        // backdrop blinked at every autoplay).
        val (shapeWidth, shapeHeight) = videoShape(
            videoWidthPx,
            videoHeightPx,
            poster.drawable?.intrinsicWidth ?: 0,
            poster.drawable?.intrinsicHeight ?: 0,
        )
        val (scaleX, scaleY) = resolveVideoScale(resizeMode, width, height, shapeWidth, shapeHeight)
        // Visible autoplay: no frame shows before its shape is known (the
        // application's own poster under the player stays in view).
        val shaped = autoplayFraction == 0f || (shapeWidth > 0 && shapeHeight > 0)
        val alpha = if (shaped) 1f else 0f
        if (video.alpha != alpha) video.alpha = alpha
        video.pivotX = video.width / 2f
        video.pivotY = video.height / 2f
        video.scaleX = scaleX
        video.scaleY = scaleY
    }

    override fun onSurfaceTextureAvailable(texture: SurfaceTexture, width: Int, height: Int) {
        val previous = videoSurface
        val surface = Surface(texture)
        videoSurface = surface
        val player = exo
        if (player != null) {
            player.setSurface(surface)
            // The old surface goes once the player switched to the new one.
            if (previous != null) player.afterPending { previous.release() }
        } else {
            previous?.release()
        }
        command { it.setSurface(surface) }
    }

    override fun onSurfaceTextureSizeChanged(
        texture: SurfaceTexture,
        width: Int,
        height: Int,
    ) {
        applyVideoTransform()
    }

    /**
     * `setSurface(null)` waits for mediaserver to stop rendering into it (41
     * ms of a settle frame on the S10): it runs off the UI thread, and the
     * surface and its texture are released once the player let go of them.
     */
    override fun onSurfaceTextureDestroyed(texture: SurfaceTexture): Boolean {
        val surface = videoSurface
        videoSurface = null
        exo?.let {
            // Released once the player let go of it (a codec still starting
            // must not see its queue abandoned).
            it.detachSurface {
                surface?.release()
                texture.release()
            }
            return false
        }
        val player = preparedPlayer ?: run {
            surface?.release()
            return true
        }
        mediaExecutor.execute {
            runCatching { player.setSurface(null) }
            main.post {
                surface?.release()
                texture.release()
            }
        }
        return false
    }

    override fun onSurfaceTextureUpdated(texture: SurfaceTexture) {
        if (videoWidthPx <= 0 || videoHeightPx <= 0) applyVideoTransform()
        if (prepared) {
            frameRendered = true
            poster.visibility = GONE
        } else if (!prepared && exo != null) {
            frameBeforeReady = true
        }
    }

    private fun showPoster() {
        // Only failed/released players call this; their frame is no longer
        // authoritative. Thumbnail renewal alone does not invalidate it.
        frameRendered = false
        if (autoplayFraction > 0f && !autoplayGrant) return
        if (poster.drawable == null && thumbnailRequest != null) {
            setThumbnail(thumbnailRequest)
            return
        }
        if (poster.drawable != null || poster.onImageSizeChanged != null) {
            poster.visibility = VISIBLE
        }
    }

    override fun onTouchEvent(event: MotionEvent): Boolean {
        if (event.actionMasked == MotionEvent.ACTION_UP) performClick()
        return true
    }

    override fun performClick(): Boolean {
        super.performClick()
        if (controls) mediaController?.show()
        return true
    }

    override fun start() {
        playback.request(true)
        restoreOnDemand()
        syncPlayback()
    }

    override fun pause() {
        playback.request(false)
        syncPlayback()
    }

    override fun getDuration(): Int = when {
        !prepared -> 0
        exo != null -> exo?.durationMs?.coerceAtMost(Int.MAX_VALUE.toLong())?.toInt() ?: 0
        else -> preparedPlayer?.duration?.coerceAtLeast(0) ?: 0
    }

    override fun getCurrentPosition(): Int = when {
        !prepared -> 0
        exo != null -> exo?.positionMs?.coerceAtMost(Int.MAX_VALUE.toLong())?.toInt() ?: 0
        else -> preparedPlayer?.currentPosition?.coerceAtLeast(0) ?: 0
    }

    override fun seekTo(position: Int) {
        currentTime = position.coerceAtLeast(0) / 1_000.0
        if (prepared) refreshBindings(currentTime, duration / 1_000.0)
        if (prepared) {
            val target = position.coerceAtLeast(0)
            exo?.let {
                it.seekTo(target.toLong())
                return
            }
            command { it.seekTo(target) }
        }
    }

    /**
     * Where the clip is, for a remount: the playing position, or where the
     * player resumes when it prepares (a decoder freed in the background or
     * under a covering route keeps its position there).
     */
    internal val remountPositionMs: Int
        get() = if (prepared) currentPosition else (startPositionSeconds() * 1_000).toInt()

    /** Whether it means to play (autoPlay or a native play request), whatever the visibility gate decides. */
    internal val playIntent: Boolean get() = playback.wantsPlay

    override fun isPlaying(): Boolean =
        prepared && (exo?.isPlaying ?: (preparedPlayer?.isPlaying == true))

    override fun getBufferPercentage(): Int = exo?.bufferedPercentage ?: bufferedPercentage

    override fun canPause(): Boolean = true

    override fun canSeekBackward(): Boolean = true

    override fun canSeekForward(): Boolean = true

    override fun getAudioSessionId(): Int = exo?.audioSessionId ?: preparedPlayer?.audioSessionId ?: 0

    override fun onAttachedToWindow() {
        super.onAttachedToWindow()
        if (failedSource == source) playbackRecoveries = 0
        ensureVideoAttached()
        viewLifecycle = (findViewTreeLifecycleOwner() ?: context as? LifecycleOwner)?.lifecycle
        viewLifecycle?.addObserver(viewLifecycleObserver)
        syncViewLifecycle()
        syncProgressPolling()
        if (autoplayFraction > 0f) PamVisibleAutoplay.join(this)
        if (source.isNotEmpty() && preparedPlayer == null && exo == null && !creatingPlayer && !covered && !suspended && !hiddenRelease && !idleSurface) {
            val current = source
            source = ""
            setSource(current)
        }
    }

    override fun onWindowVisibilityChanged(visibility: Int) {
        super.onWindowVisibilityChanged(visibility)
        syncVisibility()
        if (autoplayFraction > 0f) PamVisibleAutoplay.schedule()
    }

    override fun onVisibilityChanged(changedView: View, visibility: Int) {
        super.onVisibilityChanged(changedView, visibility)
        syncVisibility()
        if (autoplayFraction > 0f) PamVisibleAutoplay.schedule()
    }

    private val screenRect = android.graphics.Rect()
    private var screenWatcher: android.view.ViewTreeObserver.OnPreDrawListener? = null

    /**
     * Inside a scrolling (not paged) virtual list: only there a bound row can
     * sit ahead of the viewport. Pagers prepare their next page on purpose.
     */
    private fun inScrollingList(): Boolean {
        var parent = parent
        while (parent != null) {
            if (parent is PamRecyclerList) return !parent.pagingEnabled
            parent = parent.parent
        }
        return false
    }

    private fun listFlinging(): Boolean {
        var parent = parent
        while (parent != null) {
            if (parent is PamRecyclerList) {
                return parent.scrollState == androidx.recyclerview.widget.RecyclerView.SCROLL_STATE_SETTLING
            }
            parent = parent.parent
        }
        return false
    }

    /** On screen: attached, shown and at least partly inside the window. */
    private fun onScreen(): Boolean =
        isAttachedToWindow && isShown && width > 0 && height > 0 && getGlobalVisibleRect(screenRect)

    /**
     * True when the source must wait until this view shows on screen: then a
     * pre-draw watcher prepares it (posted after that frame) once it does.
     */
    private fun awaitScreen(): Boolean {
        // Not attached yet (a row being bound): onAttachedToWindow sets the
        // source again and decides with the real ancestry.
        if (!isAttachedToWindow && !keepAliveWhenCovered) return true
        if (keepAliveWhenCovered || !inScrollingList() || (onScreen() && !listFlinging())) {
            stopScreenWatcher()
            return false
        }
        if (screenWatcher == null) {
            val watcher = android.view.ViewTreeObserver.OnPreDrawListener {
                // Not while the list flings past it: a player created and torn
                // down within a second churns codecs and their threads.
                if (onScreen() && !listFlinging()) {
                    stopScreenWatcher()
                    post {
                        if (source.isNotEmpty() && exo == null && preparedPlayer == null && !creatingPlayer) {
                            val current = source
                            source = ""
                            setSource(current)
                        }
                    }
                }
                true
            }
            screenWatcher = watcher
            viewTreeObserver.addOnPreDrawListener(watcher)
        }
        return true
    }

    private fun stopScreenWatcher() {
        val watcher = screenWatcher ?: return
        screenWatcher = null
        if (viewTreeObserver.isAlive) viewTreeObserver.removeOnPreDrawListener(watcher)
    }

    override fun onDetachedFromWindow() {
        stopScreenWatcher()
        if (autoplayFraction > 0f) {
            rememberAutoplayPosition()
            PamVisibleAutoplay.leave(this)
            removeCallbacks(autoplayRelease)
            autoplayGrant = false
            playback.visibleGate(false)
            setThumbnail(thumbnailRequest)
        }
        playback.visibility(false, false)
        covered = false
        hiddenRelease = false
        removeCallbacks(releaseHidden)
        viewLifecycle?.removeObserver(viewLifecycleObserver)
        viewLifecycle = null
        stopProgressPolling()
        nextSourceGeneration()
        val surface = videoSurface
        videoSurface = null
        val player = exo
        if (player != null) {
            // The surface outlives the player's release (serialized on the
            // player's thread): a codec mid-start never sees it abandoned.
            exo = null
            val released = surfaceHandoff.bufferedReleasing()
            player.release {
                surface?.release()
                released()
            }
        } else {
            surface?.release()
        }
        releasePlayer()
        pendingRestore = false
        suspended = false
        super.onDetachedFromWindow()
    }

    internal companion object {
        /** Longest side of the frame copy a shared-element flight draws. */
        const val SHARED_FRAME_MAX_PX = 1280f
        /** Set by the renderer between Activity stop and resume (main thread). */
        @JvmStatic
        var appInBackground = false

        /** A withdrawn autoplay grant keeps the paused player this long (scrolling back resumes at once). */
        const val AUTOPLAY_RELEASE_MS = 1_500L

        /** Last positions of visible-autoplay sources (bounded; main thread). */
        val autoplayPositions = object : LinkedHashMap<String, Double>(32, 0.75f, true) {
            override fun removeEldestEntry(eldest: MutableMap.MutableEntry<String, Double>?): Boolean = size > 64
        }
    }
}

/**
 * `setPlaybackParams` with a non-zero speed starts a prepared or paused
 * MediaPlayer: a paused (warm, autoPlay=false) player must stay paused.
 */
private fun applyRate(player: MediaPlayer, rate: Float) {
    if (rate == 1f && player.playbackParams.speed == 1f) return
    val wasPlaying = player.isPlaying
    player.playbackParams = player.playbackParams.setSpeed(rate)
    if (!wasPlaying && player.isPlaying) player.pause()
}

private val linear = LinearInterpolator()

/** Player setup/teardown thread (no Looper: callbacks stay on the main thread). */
private val mediaExecutor = java.util.concurrent.ThreadPoolExecutor(
    1,
    1,
    10L,
    java.util.concurrent.TimeUnit.SECONDS,
    java.util.concurrent.LinkedBlockingQueue(),
) { runnable ->
    Thread(runnable, "PamMediaPlayer").apply { isDaemon = true }
}.apply {
    // Nothing playing: the worker thread ends 10 s after its last command.
    allowCoreThreadTimeOut(true)
}

/** A hidden (not covered) player keeps its decoder this long before it is released. */
private const val HIDDEN_RELEASE_MS = 5_000L
/** Backed-off re-prepares of a transiently failed player that stays on screen (shown again resets it). */
private const val MAX_PLAYBACK_RECOVERIES = 4

internal fun mediaDataSourceUsesNetworkString(scheme: String?): Boolean =
    scheme.equals("http", ignoreCase = true) ||
        scheme.equals("https", ignoreCase = true)
