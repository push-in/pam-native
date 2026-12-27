package dev.pam.nativeapp

import android.content.ContentProvider
import android.content.ContentValues
import android.content.Context
import android.content.res.AssetManager
import android.database.Cursor
import android.net.Uri
import android.os.SystemClock
import android.util.Log
import java.io.File
import java.util.concurrent.CountDownLatch
import java.util.concurrent.ExecutionException
import java.util.concurrent.FutureTask
import java.util.concurrent.TimeUnit

/**
 * Installs the embedded application bundle once per process, starting as
 * early as the process does (see [PamBundleInstallProvider]): on the first
 * launch after an install or update the extraction overlaps Application and
 * Activity creation instead of starting after them. The release is sealed
 * (fsynced and marked complete) on its own thread after the entry is
 * returned ([AssetInstaller.launch]), once the first frame is drawn: on a
 * device with few cores its fsync of every file slowed the entry script and
 * the first draw by 100-300 ms (#798).
 */
internal object PamBundleBootstrap {
    private var pending: FutureTask<File>? = null

    /** A process that never draws (no Activity, PHP failed to start) still seals, this much later. */
    private val firstFrame = FrameGate(limitMillis = 10_000L)

    @Volatile
    var lastInstallMillis = -1L
        private set

    fun start(context: Context): FutureTask<File> = synchronized(this) {
        pending ?: run {
            val application = context.applicationContext ?: context
            // The opcodes of the last launches, read while the platform binds
            // the application, so PHP does not wait on the disk for each one.
            runCatching {
                OpcachePrefetch.start(OpcacheStamp.cacheDirectory(OpcacheStamp.stateDirectory(application.filesDir)))
            }
            FutureTask {
                val started = SystemClock.elapsedRealtime()
                PamTrace.section(PamTrace.START_BUNDLE_INSTALL) {
                    AssetInstaller(application, ::sealAfterFirstFrame).launch().entry
                }.also {
                    lastInstallMillis = SystemClock.elapsedRealtime() - started
                }
            }.also { task ->
                pending = task
                Thread(
                    {
                        // Gates the first frame on a fresh install: above the
                        // default priority while Application/Activity start.
                        runCatching {
                            android.os.Process.setThreadPriority(android.os.Process.THREAD_PRIORITY_DISPLAY)
                        }
                        StartupPreferences.load(application)
                        task.run()
                    },
                    "pam-asset-install",
                ).start()
            }
        }
    }

    /** The first frame of the process was drawn: the seal held for it may start. */
    fun onFirstFrameDrawn() = firstFrame.open()

    private fun sealAfterFirstFrame(work: Runnable) = firstFrame.after("pam-release-seal", work)

    @Volatile
    private var release: String? = null

    /**
     * The embedded release name, read from the APK's bundle manifest without
     * waiting for the install: all a launch with an active OTA slot needs of
     * the embedded bundle (board #886).
     */
    fun embeddedRelease(context: Context): String = release ?: embeddedReleaseName { path ->
        (context.applicationContext ?: context).assets.open(path, AssetManager.ACCESS_STREAMING)
    }.also { release = it }

    /** The embedded entry (`releases/<version>/index.php`); a failure is retried next call. */
    fun embeddedEntry(context: Context): File {
        val task = start(context)
        return try {
            task.get()
        } catch (error: ExecutionException) {
            synchronized(this) {
                if (pending === task) pending = null
            }
            throw error.cause ?: error
        }
    }
}

/**
 * The SharedPreferences files the main thread reads before the first frame:
 * the appearance mode (`attachBaseContext` below Android 12, then
 * `onCreate`) and the text scale PHP boots with (`launchRuntime`). The first
 * `getSharedPreferences` of a file starts a loader thread and the first read
 * waits for it; on a cold start that thread competes with the bundle
 * install's threads for creation and the main thread slept up to 65 ms on it
 * (#1357). Started from `pam-asset-install` at the start of the process, the
 * files are loaded long before the activity asks.
 */
internal object StartupPreferences {
    val names: List<String> = listOf(PamAppearance.PREFERENCES, PamTextScale.PREFERENCES)

    /** Starts loading [names] and returns at once; a failure is left to the reader. */
    fun load(context: Context) {
        for (name in names) {
            runCatching { context.getSharedPreferences(name, Context.MODE_PRIVATE) }
        }
    }
}

/** Holds background work until [open] (the first drawn frame), [limitMillis] at most. */
internal class FrameGate(private val limitMillis: Long) {
    private val latch = CountDownLatch(1)

    fun open() = latch.countDown()

    /** Runs [work] on a new background-priority thread named [name] once the gate opens or times out. */
    fun after(name: String, work: Runnable): Thread = Thread(
        {
            runCatching { android.os.Process.setThreadPriority(android.os.Process.THREAD_PRIORITY_BACKGROUND) }
            // Interrupted or timed out, the work still runs: only a sealed release is reused.
            runCatching { latch.await(limitMillis, TimeUnit.MILLISECONDS) }
            work.run()
        },
        name,
    ).apply {
        isDaemon = true
        start()
    }
}

/**
 * Starts [PamBundleBootstrap] when the application process starts (content
 * providers are created before `Application.onCreate` and the first Activity).
 */
class PamBundleInstallProvider : ContentProvider() {
    override fun onCreate(): Boolean {
        context?.let { context ->
            runCatching { PamBundleBootstrap.start(context) }.onFailure {
                Log.w("PamNative", "Cannot start the application bundle install", it)
            }
        }
        return true
    }

    override fun query(
        uri: Uri,
        projection: Array<out String>?,
        selection: String?,
        selectionArgs: Array<out String>?,
        sortOrder: String?,
    ): Cursor? = null

    override fun getType(uri: Uri): String? = null

    override fun insert(uri: Uri, values: ContentValues?): Uri? = null

    override fun delete(uri: Uri, selection: String?, selectionArgs: Array<out String>?): Int = 0

    override fun update(
        uri: Uri,
        values: ContentValues?,
        selection: String?,
        selectionArgs: Array<out String>?,
    ): Int = 0
}
