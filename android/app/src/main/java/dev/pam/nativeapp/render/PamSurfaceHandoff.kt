package dev.pam.nativeapp.render

/**
 * Hands a media view's video surface from a player being released to the
 * next one. A surface's buffer queue takes one producer at a time: a player
 * that connects while the previous one is still letting go on its own
 * thread gets BAD_VALUE (`setVideoSurfaceTexture failed: -22`) and dies
 * before it prepares, leaving the poster and an error where the video was
 * (board #999).
 *
 * The platform `MediaPlayer`s of a view are created and discarded in order
 * on one executor, so one following a prepared one needs no wait; a
 * buffered player (a plugin's, on its own thread) and a `MediaPlayer` do.
 * So does a `MediaPlayer` following one still being created
 * ([creationReleasing]): that one's discard reaches the executor only once
 * its creation is back on the main thread, after the next player's surface
 * task could already be queued. [whenFree]
 * runs the next player's creation once the releases it must follow are done.
 * Only the last request runs ([cancel] or a newer [whenFree] drops the
 * previous one), so a quick A → B → A swap creates one player.
 *
 * Main thread only. [schedule]/[unschedule] post and remove a delayed task
 * on the main thread (the fallback for a buffered player that never reports
 * its release).
 */
internal class PamSurfaceHandoff(
    private val schedule: (Runnable, Long) -> Unit,
    private val unschedule: (Runnable) -> Unit,
    private val bufferedReleaseTimeoutMs: Long = BUFFERED_RELEASE_TIMEOUT_MS,
) {
    private var platformReleases = 0
    private var bufferedReleases = 0
    private var creationReleases = 0
    private var waiting: (() -> Unit)? = null
    private var waitingBuffered = false

    /** True while a creation waits for a release (tests, diagnostics). */
    val pending: Boolean get() = waiting != null

    /**
     * A prepared `MediaPlayer` that may hold the surface is being released
     * (its discard is already queued on the executor): call the result once
     * it is.
     */
    fun platformReleasing(): () -> Unit {
        platformReleases++
        return once {
            platformReleases--
            runIfFree()
        }
    }

    /**
     * A `MediaPlayer` still being created was given up: it connects to the
     * surface on the executor and is discarded only after that, so every
     * next player, a `MediaPlayer` too, waits for the result to be called.
     */
    fun creationReleasing(): () -> Unit {
        creationReleases++
        return once {
            creationReleases--
            runIfFree()
        }
    }

    /**
     * A buffered player that may hold the surface is being released: call
     * the result once it is. A player that never reports it frees the surface
     * after [bufferedReleaseTimeoutMs], so one broken plugin cannot keep the
     * view from ever playing again.
     */
    fun bufferedReleasing(): () -> Unit {
        bufferedReleases++
        lateinit var timeout: Runnable
        val finish = once {
            unschedule(timeout)
            bufferedReleases--
            runIfFree()
        }
        timeout = Runnable { finish() }
        schedule(timeout, bufferedReleaseTimeoutMs)
        return finish
    }

    /**
     * Runs [create] now when no release it must follow is pending, else once
     * they are done. [buffered]: the next player is a buffered one (it waits
     * for every release); a `MediaPlayer` waits only for buffered ones.
     * Replaces a creation still waiting.
     */
    fun whenFree(buffered: Boolean, create: () -> Unit) {
        waiting = null
        if (free(buffered)) {
            create()
            return
        }
        waiting = create
        waitingBuffered = buffered
    }

    /** Drops the creation still waiting, if any (a new source, a release). */
    fun cancel() {
        waiting = null
    }

    private fun free(buffered: Boolean): Boolean =
        bufferedReleases == 0 && creationReleases == 0 && (!buffered || platformReleases == 0)

    private fun once(release: () -> Unit): () -> Unit {
        var done = false
        return {
            if (!done) {
                done = true
                release()
            }
        }
    }

    private fun runIfFree() {
        val create = waiting ?: return
        if (!free(waitingBuffered)) return
        waiting = null
        create()
    }

    companion object {
        /** A buffered player's release takes milliseconds; this only bounds a broken one. */
        const val BUFFERED_RELEASE_TIMEOUT_MS = 2_000L
    }
}
