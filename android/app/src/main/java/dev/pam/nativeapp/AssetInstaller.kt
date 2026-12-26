package dev.pam.nativeapp

import android.content.Context
import android.content.res.AssetManager
import java.io.File
import java.io.InputStream
import java.security.MessageDigest
import java.util.concurrent.Executors
import java.util.concurrent.Future

internal class AssetInstaller(
    private val filesDirectory: File,
    /** Opens an APK asset by its path under `assets/` (streaming access). */
    private val openAsset: (String) -> InputStream,
    /** Lists an APK asset directory (empty for a file or a missing path). */
    private val listAssets: (String) -> Array<out String>,
    /** Runs [launch]'s sealing (fsync and completion marker) off the caller's thread. */
    private val sealer: (Runnable) -> Unit = { work ->
        Thread({
            runCatching { android.os.Process.setThreadPriority(android.os.Process.THREAD_PRIORITY_BACKGROUND) }
            work.run()
        }, "pam-release-seal").apply {
            isDaemon = true
            start()
        }
    },
) {
    constructor(context: Context) : this(
        context.filesDir,
        { path -> context.assets.open(path, AssetManager.ACCESS_STREAMING) },
        { path -> context.assets.list(path).orEmpty() },
    )

    constructor(context: Context, sealer: (Runnable) -> Unit) : this(
        context.filesDir,
        { path -> context.assets.open(path, AssetManager.ACCESS_STREAMING) },
        { path -> context.assets.list(path).orEmpty() },
        sealer,
    )

    /** An extracted release ready to run, and its sealing (done once a later launch may reuse it). */
    class Installation(val entry: File, val sealed: Future<*>)

    /** Installs the embedded bundle and returns once the release is sealed (durable and marked complete). */
    fun install(): File {
        val installation = launch()
        try {
            installation.sealed.get()
        } catch (error: java.util.concurrent.ExecutionException) {
            throw error.cause ?: error
        }
        return installation.entry
    }

    /**
     * Installs the embedded bundle and returns as soon as PHP can run it
     * (board #798). An extraction is renamed to its release right after the
     * last file is verified and written; the fsync of every file and
     * directory and the completion marker (written last) follow on the
     * sealing thread, off the first launch's path to its first frame. The
     * release is reused on a later launch only once that marker is there: a
     * process killed before the seal finished leaves a release without one,
     * which the next launch discards and extracts again, exactly as an
     * extraction killed halfway.
     */
    fun launch(): Installation {
        val version = PamTrace.section(PamTrace.BUNDLE_MANIFEST) { embeddedReleaseName(openAsset) }
        val release = File(filesDirectory, "pam/releases/$version")
        val entry = File(release, "index.php")
        // Reuse only a release whose completion marker lists every file at its
        // size: a process killed during the first extraction can leave
        // index.php beside zero-byte or missing sources (the rename reached
        // the disk, their data did not), and that tree would fail on every
        // launch until the app was reinstalled.
        if (PamTrace.section(PamTrace.BUNDLE_REUSE) { ReleaseIntegrity.isComplete(release, version) }) {
            prepareDeferredAssets(release)
            scheduleReleaseCleanup(release)
            return Installation(entry, java.util.concurrent.CompletableFuture.completedFuture(Unit))
        }
        // Android may purge cacheDir while a large Composer tree is being
        // copied, producing a valid entry path whose nested templates vanish
        // before PHP starts. Installation is transactional application state,
        // not disposable cache, so stage beside the content-addressed releases.
        val staging = installationStagingDirectory(filesDirectory, version)
        staging.deleteRecursively()
        check(staging.mkdirs()) { "Cannot create Pam Native staging directory" }
        var deferred = emptyList<PackedBundleFile>()
        // The files a pack extraction wrote, each verified against the index:
        // what the seal fsyncs and the marker lists (null: list the tree).
        var written: List<Pair<String, Long>>? = null
        val pack = runCatching { openAsset(BUNDLE_PACK) }.getOrNull()
        if (pack != null) {
            // One packed asset: a single sequential stream (no per-file
            // AssetManager open/lock), files written and verified in parallel.
            written = pack.use { input ->
                installPackedBundle(input, staging, installThreads(), deferAssets = { deferred = it }) { path ->
                    openAsset("$ASSET_ROOT/$path")
                }
            }
        } else {
            val listing = runCatching {
                openAsset(BUNDLE_LISTING).bufferedReader().use { it.readLines() }
            }.getOrNull()
            if (listing != null) {
                // Build-time listing (1.14 bundles): no AssetManager.list() walk,
                // files copied in parallel and each verified against its SHA-256.
                installListedBundle(parseBundleListing(listing), staging, installThreads()) { path ->
                    openAsset("$ASSET_ROOT/$path")
                }
            } else {
                copyDirectory(ASSET_ROOT, staging)
                verifyManifest(staging, version)
            }
        }
        // The id the completion marker will carry, readable before it is
        // written: the OPcache stamp of this first launch keys on it.
        val installation = ReleaseIntegrity.stageInstallationId(staging)
        val sealed = written?.plus(ReleaseIntegrity.STAGED_ID to installation.length.toLong())
        val releases = checkNotNull(release.parentFile)
        PamTrace.section(PamTrace.BUNDLE_ACTIVATE) {
            releases.mkdirs()
            if (release.exists()) {
                check(release.deleteRecursively()) {
                    "Cannot remove an incomplete Pam Native application bundle"
                }
            }
            check(staging.renameTo(release)) { "Cannot activate Pam Native application bundle" }
            require(entry.isFile) { "Pam Native bundle does not contain index.php" }
        }
        val seal = java.util.concurrent.FutureTask {
            try {
                // Writers do not fsync: one wide batch lets the filesystem merge the flushes.
                // A pack's extraction already knows its files (board #898):
                // listing the tree again cost 160-240 ms of I/O and CPU right
                // after the first frame, and would also list a file that
                // appeared in the release since (the marker covers only what
                // was verified against the index).
                val files = sealed
                    ?: PamTrace.section(PamTrace.BUNDLE_INVENTORY) { ReleaseIntegrity.inventory(release) }
                PamTrace.section(PamTrace.BUNDLE_SYNC_FILES) { ReleaseIntegrity.syncFiles(release, files) }
                PamTrace.section(PamTrace.BUNDLE_SYNC_DIRECTORIES) {
                    ReleaseIntegrity.syncDirectories(release, files)
                    ReleaseIntegrity.syncDirectory(releases)
                }
                // Last: only a fully durable tree is ever marked complete.
                PamTrace.section(PamTrace.BUNDLE_SEAL) { ReleaseIntegrity.write(release, version, files, installation) }
            } catch (error: Throwable) {
                // No marker: the next launch extracts again. Say why, once per launch.
                runCatching { android.util.Log.w("PamNative", "Cannot seal the application bundle", error) }
                throw error
            }
            if (deferred.isNotEmpty()) enqueueDeferredAssets(release, deferred)
            runCatching { pruneReleases(release) }
        }
        sealer(seal)
        return Installation(entry, seal)
    }

    private fun prepareDeferredAssets(release: File) {
        if (File(release, ".assets-ready").isFile) return
        val pack = runCatching { openAsset(BUNDLE_PACK) }.getOrNull() ?: return
        val files = pack.use { readPackedBundleIndex(java.io.DataInputStream(it)).plain }
            .filter { isDeferredBundleAsset(it.path) }
        if (files.isNotEmpty()) enqueueDeferredAssets(release, files)
    }

    private fun enqueueDeferredAssets(release: File, files: List<PackedBundleFile>) {
        DeferredBundleAssets.enqueue {
            files.forEach { file ->
                if (Thread.currentThread().isInterrupted) throw InterruptedException()
                installPlainBundleFile(release, file) { openAsset("$ASSET_ROOT/$it") }
            }
            // Each asset was fsynced before its rename; the flag follows its directories.
            ReleaseIntegrity.syncDirectories(release, files.map { it.path to it.size.toLong() })
            val ready = File(release, ".assets-ready")
            java.io.FileOutputStream(ready).use { output ->
                output.write('1'.code)
                output.fd.sync()
            }
            ReleaseIntegrity.syncDirectory(release)
        }
    }

    /**
     * Release extraction is content-addressed, so upgrades never need to
     * overwrite a running bundle. Cleanup happens off the startup path and
     * retains one previous valid release for diagnostics or rollback.
     */
    private fun scheduleReleaseCleanup(activeRelease: File) {
        Thread(
            {
                runCatching { pruneReleases(activeRelease) }
            },
            "pam-release-cleanup",
        ).apply {
            isDaemon = true
            start()
        }
    }

    private fun pruneReleases(activeRelease: File) {
        val releasesDirectory = activeRelease.parentFile ?: return
        staleReleaseDirectories(
            releasesDirectory = releasesDirectory,
            activeRelease = activeRelease,
            retainedInactiveReleases = RETAINED_INACTIVE_RELEASES,
        ).forEach { obsolete ->
            obsolete.deleteRecursively()
        }
    }

    private fun copyDirectory(assetPath: String, destination: File) {
        val children = listAssets(assetPath)
        if (children.isEmpty()) {
            destination.parentFile?.mkdirs()
            val temporary = File(destination.parentFile, "${destination.name}.tmp")
            openAsset(assetPath).use { input ->
                temporary.outputStream().use { output -> input.copyTo(output) }
            }
            check(temporary.renameTo(destination)) { "Cannot install ${destination.name}" }
            return
        }
        check(destination.mkdirs() || destination.isDirectory) {
            "Cannot create ${destination.path}"
        }
        children.forEach { name ->
            require(name.matches(Regex("[A-Za-z0-9._-]{1,255}")) && name != "..") {
                "Unsafe Pam Native asset path"
            }
            copyDirectory("$assetPath/$name", File(destination, name))
        }
    }

    private fun verifyManifest(directory: File, expected: String) {
        // The CLI hashes in path-component order, so
        // check that first; plain string order is kept for older bundles.
        // Matching the producer avoids a second full hash on every install.
        val cli = manifestDigest(directory, legacyComponentOrder = true)
        if (cli == expected) return
        val plain = manifestDigest(directory, legacyComponentOrder = false)
        require(plain == expected) { "Pam Native application bundle failed integrity verification" }
    }

    private fun manifestDigest(directory: File, legacyComponentOrder: Boolean): String {
        val digest = MessageDigest.getInstance("SHA-256")
        // The Gradle build adds the third-party notices asset (ADR 0043)
        // after the CLI hashed the bundle, and the CLI refuses an app file of
        // that name, so it is never part of the digest.
        val notices = File(directory, NOTICES_ASSET)
        val files = files(directory)
            .filter { it.name != "manifest.sha256" && it != notices }
            .let { candidates ->
                if (legacyComponentOrder) {
                    candidates.sortedWith { left, right ->
                        comparePathComponents(
                            left.relativeTo(directory).invariantSeparatorsPath,
                            right.relativeTo(directory).invariantSeparatorsPath,
                        )
                    }
                } else {
                    candidates.sortedBy { it.relativeTo(directory).invariantSeparatorsPath }
                }
            }
        files.forEach { file ->
            val relative = file.relativeTo(directory).invariantSeparatorsPath
            digest.update(relative.toByteArray())
            digest.update(0)
            file.inputStream().use { input ->
                val buffer = ByteArray(8_192)
                while (true) {
                    val read = input.read(buffer)
                    if (read < 0) break
                    digest.update(buffer, 0, read)
                }
            }
        }
        return hexDigest(digest.digest())
    }

    private fun comparePathComponents(left: String, right: String): Int {
        val leftParts = left.split('/')
        val rightParts = right.split('/')
        val common = minOf(leftParts.size, rightParts.size)
        for (index in 0 until common) {
            val comparison = leftParts[index].compareTo(rightParts[index])
            if (comparison != 0) return comparison
        }
        return leftParts.size.compareTo(rightParts.size)
    }

    private fun files(root: File): List<File> =
        root.walkTopDown()
            .filter { it.isFile }
            .toList()

    private companion object {
        const val ASSET_ROOT = "pam"
        const val BUNDLE_LISTING = "pam-files.txt"
        const val BUNDLE_PACK = "pam-bundle.pnb"
        const val NOTICES_ASSET = "NOTICES"

        fun installThreads(): Int = Runtime.getRuntime().availableProcessors().coerceIn(2, 4)
        const val RETAINED_INACTIVE_RELEASES = 1
    }
}

/** One bundle file of the build-time listing: path, byte size, SHA-256. */
internal data class BundleFile(val path: String, val size: Long, val sha256: String)

/** Parses `<sha256> <size> <relative path>` lines written by the CLI. */
internal fun parseBundleListing(lines: List<String>): List<BundleFile> =
    lines.filter { it.isNotBlank() }.map { line ->
        val parts = line.split(' ', limit = 3)
        require(parts.size == 3) { "Invalid Pam Native bundle listing" }
        val (sha256, size, path) = parts
        require(sha256.matches(Regex("[a-f0-9]{64}"))) { "Invalid Pam Native bundle listing" }
        val bytes = size.toLongOrNull()
        require(bytes != null && bytes >= 0) { "Invalid Pam Native bundle listing" }
        require(
            path.split('/').all { segment ->
                segment.matches(Regex("[A-Za-z0-9._-]{1,255}")) && segment != "." && segment != ".."
            },
        ) { "Unsafe Pam Native asset path" }
        BundleFile(path, bytes, sha256)
    }

/**
 * Copies every listed file into [destination] with [threads] workers and
 * verifies each copy's size and SHA-256 while it streams.
 */
internal fun installListedBundle(
    files: List<BundleFile>,
    destination: File,
    threads: Int,
    open: (String) -> InputStream,
) {
    files.mapNotNull { File(destination, it.path).parentFile }.toSet().forEach { directory ->
        check(directory.mkdirs() || directory.isDirectory) { "Cannot create ${directory.path}" }
    }
    val pool = Executors.newFixedThreadPool(threads.coerceAtLeast(1))
    try {
        val tasks: List<Future<*>> = files.map { file ->
            pool.submit {
                val digest = MessageDigest.getInstance("SHA-256")
                var copied = 0L
                open(file.path).use { input ->
                    File(destination, file.path).outputStream().use { output ->
                        val buffer = ByteArray(64 * 1024)
                        while (true) {
                            val read = input.read(buffer)
                            if (read < 0) break
                            digest.update(buffer, 0, read)
                            output.write(buffer, 0, read)
                            copied += read
                        }
                    }
                }
                require(copied == file.size && MessageDigest.isEqual(digest.digest(), decodeSha256(file.sha256))) {
                    "Pam Native application bundle failed integrity verification"
                }
            }
        }
        tasks.forEach { task ->
            try {
                task.get()
            } catch (error: java.util.concurrent.ExecutionException) {
                throw error.cause ?: error
            }
        }
    } finally {
        pool.shutdownNow()
    }
}

internal fun staleReleaseDirectories(
    releasesDirectory: File,
    activeRelease: File,
    retainedInactiveReleases: Int,
): List<File> {
    require(retainedInactiveReleases >= 0)
    val activeCanonical = activeRelease.canonicalFile

    return releasesDirectory.listFiles()
        .orEmpty()
        .asSequence()
        .filter { candidate ->
            candidate.isDirectory &&
                candidate.name.matches(Regex("[a-f0-9]{64}")) &&
                candidate.canonicalFile != activeCanonical
        }
        .sortedByDescending(File::lastModified)
        .drop(retainedInactiveReleases)
        .toList()
}

/**
 * The embedded release name (`releases/<name>`): the first line of the bundle
 * manifest (`pam/manifest.sha256`), a SHA-256. Reading it extracts nothing.
 */
internal fun embeddedReleaseName(openAsset: (String) -> InputStream): String {
    val version = openAsset("pam/manifest.sha256").bufferedReader().use {
        it.readLine()?.trim().orEmpty()
    }
    require(version.matches(Regex("[a-f0-9]{64}"))) { "Invalid Pam Native asset manifest" }
    return version
}

internal fun installationStagingDirectory(filesDirectory: File, version: String): File {
    require(version.matches(Regex("[a-f0-9]{64}")))
    return File(filesDirectory, "pam/staging/pam-install-$version")
}

private const val PACK_MAGIC = "PNB1"
private const val MAX_PACK_INDEX_BYTES = 8 * 1024 * 1024
private const val MAX_PACK_FILES = 100_000
private const val MAX_PACK_FILE_BYTES = 256 * 1024 * 1024
private const val MAX_PACK_CHUNK_BYTES = 256 * 1024 * 1024
private const val MAX_PACK_BYTES_IN_FLIGHT = 16 * 1024 * 1024
private const val INFLATE_STEP_BYTES = 128 * 1024

/** One file of a packed bundle index (`<sha256> <size> <p|a> <path>`). */
internal class PackedBundleFile(
    val path: String,
    val size: Int,
    val sha256: ByteArray,
    /** In a deflated pack chunk; otherwise a plain APK asset `pam/<path>`. */
    val packed: Boolean,
)

/** An independently raw-deflated run of packed files (`c <compressed> <size>`). */
internal class PackedBundleChunk(
    val compressedSize: Int,
    val size: Int,
    val files: List<PackedBundleFile>,
)

internal class PackedBundleIndex(
    val plain: List<PackedBundleFile>,
    val chunks: List<PackedBundleChunk>,
)

/**
 * `PNB1` packed bundle: magic, little-endian u32 index length, UTF-8 index,
 * then the raw-deflate chunks in index order. Index lines:
 * `<sha256> <size> a <path>` (plain APK asset: images, fonts, CSS, files
 * host code may also read straight from the APK), `c <compressed> <size>`
 * (starts a chunk) and `<sha256> <size> p <path>` (next file of that chunk).
 */
internal fun parsePackedBundleIndex(index: String): PackedBundleIndex {
    // Hand-rolled (no Regex/split): this runs once per install on a cold,
    // still-interpreted process, where per-line regex matching cost ~100 ms.
    val plain = ArrayList<PackedBundleFile>()
    val chunks = ArrayList<PackedBundleChunk>()
    val seen = HashSet<String>()
    var chunkFiles: ArrayList<PackedBundleFile>? = null
    var chunkCompressed = 0
    var chunkSize = 0
    var chunkFilled = 0L
    var count = 0
    fun closeChunk() {
        val files = chunkFiles ?: return
        require(files.isNotEmpty() && chunkFilled == chunkSize.toLong()) { "Invalid Pam Native bundle index" }
        chunks += PackedBundleChunk(chunkCompressed, chunkSize, files)
        chunkFiles = null
    }
    fun number(text: String, from: Int, to: Int, maximum: Long): Long {
        require(to > from && to - from <= 12) { "Invalid Pam Native bundle index" }
        var value = 0L
        for (position in from until to) {
            val digit = text[position] - '0'
            require(digit in 0..9) { "Invalid Pam Native bundle index" }
            value = value * 10 + digit
        }
        require(value <= maximum) { "Invalid Pam Native bundle index" }
        return value
    }
    var start = 0
    while (start < index.length) {
        var end = index.indexOf('\n', start)
        if (end < 0) end = index.length
        if (end > start) {
            if (index.startsWith("c ", start)) {
                closeChunk()
                val split = index.indexOf(' ', start + 2)
                require(split in (start + 3) until end) { "Invalid Pam Native bundle index" }
                chunkCompressed = number(index, start + 2, split, MAX_PACK_CHUNK_BYTES.toLong()).toInt()
                chunkSize = number(index, split + 1, end, MAX_PACK_CHUNK_BYTES.toLong()).toInt()
                require(chunkCompressed > 0) { "Invalid Pam Native bundle index" }
                chunkFiles = ArrayList()
                chunkFilled = 0
            } else {
                val shaEnd = start + 64
                require(end > shaEnd + 4 && index[shaEnd] == ' ') { "Invalid Pam Native bundle index" }
                val sizeEnd = index.indexOf(' ', shaEnd + 1)
                require(sizeEnd in (shaEnd + 2) until end - 2) { "Invalid Pam Native bundle index" }
                val size = number(index, shaEnd + 1, sizeEnd, MAX_PACK_FILE_BYTES.toLong()).toInt()
                val kind = index[sizeEnd + 1]
                require((kind == 'p' || kind == 'a') && index[sizeEnd + 2] == ' ') { "Invalid Pam Native bundle index" }
                val path = index.substring(sizeEnd + 3, end)
                require(isSafeBundlePath(path)) { "Unsafe Pam Native asset path" }
                require(seen.add(path)) { "Duplicate Pam Native bundle path" }
                require(++count <= MAX_PACK_FILES) { "Invalid Pam Native bundle index" }
                val file = PackedBundleFile(path, size, decodeSha256(index.substring(start, shaEnd)), kind == 'p')
                if (file.packed) {
                    val files = chunkFiles
                    requireNotNull(files) { "Invalid Pam Native bundle index" }
                    files += file
                    chunkFilled += size
                } else {
                    plain += file
                }
            }
        }
        start = end + 1
    }
    closeChunk()
    require(count > 0) { "Invalid Pam Native bundle index" }
    return PackedBundleIndex(plain, chunks)
}

/** Relative `[A-Za-z0-9._-]` segments of 1-255 characters, never `.` or `..`. */
internal fun isSafeBundlePath(path: String): Boolean {
    var segmentStart = 0
    for (position in 0..path.length) {
        if (position == path.length || path[position] == '/') {
            val length = position - segmentStart
            if (length !in 1..255) return false
            if (length <= 2 && path.regionMatches(segmentStart, "..", 0, length)) return false
            segmentStart = position + 1
        } else {
            val character = path[position]
            if (!(character in 'a'..'z' || character in 'A'..'Z' || character in '0'..'9' ||
                    character == '.' || character == '_' || character == '-')
            ) {
                return false
            }
        }
    }
    return true
}

/**
 * Installs a `PNB1` packed bundle into [destination]. The pack stream only
 * supplies compressed chunks (one sequential read, no per-file AssetManager
 * open); [threads] workers inflate them, verify every file's size and
 * SHA-256 against the index and write it. Plain APK assets are copied on
 * their own thread meanwhile, unsynced like the chunks: the caller fsyncs
 * the whole tree before marking it complete. At most [MAX_PACK_BYTES_IN_FLIGHT] chunk bytes
 * are buffered ahead of the workers.
 *
 * Returns the files written, as `(relative path, size)` in index order:
 * the plain assets that were not deferred, then every chunk's files. The
 * caller fsyncs and seals exactly these, without listing [destination].
 */
internal fun installPackedBundle(
    pack: InputStream,
    destination: File,
    threads: Int,
    deferAssets: ((List<PackedBundleFile>) -> Unit)? = null,
    openAsset: (String) -> InputStream,
): List<Pair<String, Long>> {
    val input = java.io.DataInputStream(java.io.BufferedInputStream(pack, 64 * 1024))
    val index = PamTrace.section(PamTrace.BUNDLE_INDEX) { readPackedBundleIndex(input) }
    val deferred = if (deferAssets != null) index.plain.filter { isDeferredBundleAsset(it.path) } else emptyList()
    val plainNow = if (deferred.isEmpty()) index.plain else index.plain.filterNot { isDeferredBundleAsset(it.path) }
    val pool = Executors.newFixedThreadPool(threads.coerceAtLeast(1)) { runnable ->
        Thread({
            // On the first launch's critical path: ahead of default-priority work.
            runCatching { android.os.Process.setThreadPriority(android.os.Process.THREAD_PRIORITY_DISPLAY) }
            runnable.run()
        }, "pam-asset-install-worker").apply { isDaemon = true }
    }
    val budget = java.util.concurrent.Semaphore(MAX_PACK_BYTES_IN_FLIGHT)
    val tasks = ArrayList<Future<*>>(index.chunks.size + 1)
    val plainTask = java.util.concurrent.FutureTask {
        PamTrace.section(PamTrace.BUNDLE_PLAIN) {
            plainNow.forEach { file ->
                check(!Thread.currentThread().isInterrupted) { "Pam Native bundle install was cancelled" }
                installPlainBundleFile(destination, file, sync = false, open = openAsset)
            }
        }
    }
    try {
        Thread(plainTask, "pam-asset-install-plain").apply {
            isDaemon = true
            start()
        }
        tasks += plainTask
        index.chunks.forEach { chunk ->
            val permits = (chunk.compressedSize + chunk.size).coerceAtMost(MAX_PACK_BYTES_IN_FLIGHT)
            PamTrace.section(PamTrace.BUNDLE_BACKPRESSURE) { budget.acquire(permits) }
            // One spare zero byte: raw (nowrap) inflate may need input past the stream end.
            val compressed = try {
                PamTrace.section(PamTrace.BUNDLE_READ) {
                    ByteArray(chunk.compressedSize + 1).also { input.readFully(it, 0, chunk.compressedSize) }
                }
            } catch (error: Throwable) {
                budget.release(permits)
                throw error
            }
            tasks += pool.submit {
                try {
                    installChunk(destination, chunk, compressed)
                } finally {
                    budget.release(permits)
                }
            }
        }
        require(input.read() < 0) { "Pam Native bundle pack contains trailing bytes" }
        PamTrace.section(PamTrace.BUNDLE_DRAIN) {
            tasks.forEach { task ->
                try {
                    task.get()
                } catch (error: java.util.concurrent.ExecutionException) {
                    throw error.cause ?: error
                }
            }
        }
        deferAssets?.invoke(deferred)
    } finally {
        plainTask.cancel(true)
        pool.shutdownNow()
    }
    val written = ArrayList<Pair<String, Long>>(plainNow.size + index.chunks.sumOf { it.files.size })
    plainNow.forEach { written += it.path to it.size.toLong() }
    index.chunks.forEach { chunk -> chunk.files.forEach { written += it.path to it.size.toLong() } }
    return written
}

internal fun readPackedBundleIndex(input: java.io.DataInputStream): PackedBundleIndex {
    val magic = ByteArray(4).also(input::readFully)
    require(String(magic, Charsets.US_ASCII) == PACK_MAGIC) { "Invalid Pam Native bundle pack" }
    val indexLength = Integer.reverseBytes(input.readInt())
    require(indexLength in 1..MAX_PACK_INDEX_BYTES) { "Invalid Pam Native bundle index" }
    return parsePackedBundleIndex(String(ByteArray(indexLength).also(input::readFully), Charsets.UTF_8))
}

// Native asset://, fonts and Files.copyAsset read these directly from the APK.
// Runtime metadata outside assets/ stays synchronous, including Composer JSON.
internal fun isDeferredBundleAsset(path: String): Boolean = path.startsWith("assets/")

private val RELEASE_NAME = Regex("[a-f0-9]{64}")

/**
 * Stream, verify, then publish atomically; retries never expose a partial
 * file. [sync] fsyncs the file before it is published: an asset added to a
 * live release needs it, a file of a tree fsynced as a whole later does not
 * (one serial fsync per plain asset was 0.5 s of the first launch, #798).
 */
internal fun installPlainBundleFile(
    destination: File,
    file: PackedBundleFile,
    sync: Boolean = true,
    open: (String) -> InputStream,
) {
    val target = File(destination, file.path)
    fun matches(candidate: File): Boolean = candidate.isFile && candidate.length() == file.size.toLong() &&
        candidate.inputStream().use { input ->
            val digest = MessageDigest.getInstance("SHA-256")
            val buffer = ByteArray(64 * 1024)
            while (true) {
                val count = input.read(buffer)
                if (count < 0) break
                digest.update(buffer, 0, count)
            }
            MessageDigest.isEqual(digest.digest(), file.sha256)
        }
    if (matches(target)) return
    val temporary = File(target.parentFile, "${target.name}.installing")
    try {
        // Reuse unchanged assets from the previous release by digest, without
        // reopening/decompressing their APK entries on an application update.
        val previous = destination.parentFile?.listFiles().orEmpty().asSequence()
            .filter { it != destination && it.name.matches(RELEASE_NAME) }
            .map { File(it, file.path) }.firstOrNull(::matches)
        val digest = MessageDigest.getInstance("SHA-256")
        var copied = 0L
        (previous?.inputStream() ?: open(file.path)).use { input ->
            openBundleOutput(temporary).use { output ->
                val buffer = ByteArray(64 * 1024)
                while (true) {
                    if (Thread.currentThread().isInterrupted) throw InterruptedException()
                    val count = input.read(buffer)
                    if (count < 0) break
                    copied += count
                    require(copied <= file.size) { "Pam Native asset exceeds its indexed size" }
                    digest.update(buffer, 0, count)
                    output.write(buffer, 0, count)
                }
                if (sync) output.fd.sync()
            }
        }
        require(copied == file.size.toLong() && MessageDigest.isEqual(digest.digest(), file.sha256)) {
            "Pam Native application bundle failed integrity verification"
        }
        check(temporary.renameTo(target)) { "Cannot activate Pam Native asset" }
    } finally {
        temporary.delete()
    }
}

private fun installChunk(destination: File, chunk: PackedBundleChunk, compressed: ByteArray) {
    val bytes = PamTrace.section(PamTrace.BUNDLE_INFLATE) { inflateChunk(chunk, compressed) }
    // Every file of the chunk is checked before the first one is written.
    PamTrace.section(PamTrace.BUNDLE_VERIFY) {
        var offset = 0
        chunk.files.forEach { file ->
            verifyBundleFile(file, bytes, offset)
            offset += file.size
        }
    }
    PamTrace.section(PamTrace.BUNDLE_WRITE) {
        var offset = 0
        chunk.files.forEach { file ->
            openBundleOutput(File(destination, file.path)).use { it.write(bytes, offset, file.size) }
            offset += file.size
        }
    }
}

private fun inflateChunk(chunk: PackedBundleChunk, compressed: ByteArray): ByteArray {
    val bytes = ByteArray(chunk.size)
    val inflater = java.util.zip.Inflater(true)
    try {
        inflater.setInput(compressed)
        var filled = 0
        while (filled < bytes.size) {
            // Bounded steps: Inflater pins both arrays (a JNI critical
            // section that blocks the GC) for the whole call, and one call
            // over a multi-MB chunk held it 16 ms on the first launch.
            val count = inflater.inflate(bytes, filled, minOf(INFLATE_STEP_BYTES, bytes.size - filled))
            if (count == 0) {
                require(!inflater.finished() && !inflater.needsInput() && !inflater.needsDictionary()) {
                    "Pam Native bundle pack chunk is truncated"
                }
            }
            filled += count
        }
        require((inflater.finished() || inflater.inflate(ByteArray(1)) == 0 && inflater.finished()) && inflater.remaining <= 1) {
            "Pam Native bundle pack chunk is longer than its index"
        }
    } finally {
        inflater.end()
    }
    return bytes
}

private fun verifyBundleFile(file: PackedBundleFile, bytes: ByteArray, offset: Int) {
    require(offset >= 0 && bytes.size - offset >= file.size) {
        "Pam Native application bundle failed integrity verification"
    }
    val digest = SHA256.get()!!
    digest.update(bytes, offset, file.size)
    require((file.packed || bytes.size == file.size) && MessageDigest.isEqual(digest.digest(), file.sha256)) {
        "Pam Native application bundle failed integrity verification"
    }
}

/** Creates the file; its directory is made on first use (no upfront serial mkdir pass). */
private fun openBundleOutput(target: File): java.io.FileOutputStream =
    try {
        java.io.FileOutputStream(target)
    } catch (missing: java.io.FileNotFoundException) {
        val directory = target.parentFile
        check(directory != null && (directory.mkdirs() || directory.isDirectory)) {
            "Cannot create ${directory?.path}"
        }
        java.io.FileOutputStream(target)
    }

private val SHA256 = ThreadLocal.withInitial { MessageDigest.getInstance("SHA-256") }


internal fun decodeSha256(hex: String): ByteArray {
    require(hex.length == 64) { "Invalid Pam Native bundle digest" }
    fun nibble(character: Char): Int = when (character) {
        in '0'..'9' -> character - '0'
        in 'a'..'f' -> character - 'a' + 10
        else -> throw IllegalArgumentException("Invalid Pam Native bundle digest")
    }
    return ByteArray(32) { index ->
        ((nibble(hex[index * 2]) shl 4) or nibble(hex[index * 2 + 1])).toByte()
    }
}

internal fun hexDigest(bytes: ByteArray): String {
    val digits = "0123456789abcdef"
    val text = CharArray(bytes.size * 2)
    bytes.forEachIndexed { index, byte ->
        val value = byte.toInt() and 0xff
        text[index * 2] = digits[value ushr 4]
        text[index * 2 + 1] = digits[value and 0x0f]
    }
    return String(text)
}
