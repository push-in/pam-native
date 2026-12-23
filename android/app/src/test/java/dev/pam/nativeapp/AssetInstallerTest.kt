package dev.pam.nativeapp

import dev.pam.nativeapp.modules.normalizedBundledAssetPath
import dev.pam.nativeapp.modules.relativeSandboxPath
import java.nio.file.Files
import kotlin.io.path.createDirectory
import kotlin.io.path.createFile
import kotlin.io.path.setLastModifiedTime
import kotlin.io.path.writeText
import java.nio.file.attribute.FileTime
import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class AssetInstallerTest {
    /** Board #886: the release name comes from the manifest alone, before any extraction. */
    @Test
    fun embeddedReleaseNameIsTheFirstManifestLine() {
        val release = "ab".repeat(32)
        val opened = mutableListOf<String>()
        val name = embeddedReleaseName { path ->
            opened += path
            "$release \nsrc/App.php ${"0".repeat(64)}\n".byteInputStream()
        }
        assertEquals(release, name)
        assertEquals(listOf("pam/manifest.sha256"), opened)
        for (bad in listOf("", "AB".repeat(32), "ab".repeat(31), "../" + "a".repeat(61))) {
            assertThrows(bad, IllegalArgumentException::class.java) { embeddedReleaseName { bad.byteInputStream() } }
        }
    }

    @Test
    fun installsListedBundleInParallelAndVerifiesEveryFile() {
        val source = Files.createTempDirectory("pam-listed-source")
        val destination = Files.createTempDirectory("pam-listed-destination")
        try {
            val contents = mapOf(
                "index.php" to "<?php echo 1;",
                "src/Components/Row.pam.php" to "<?php ?><template><View /></template>",
                "pam-prebuilt/components/abc.json" to "{}",
            )
            val lines = contents.map { (path, text) ->
                val file = source.resolve(path)
                Files.createDirectories(file.parent)
                file.writeText(text)
                val sha = hexDigest(java.security.MessageDigest.getInstance("SHA-256").digest(text.toByteArray()))
                "$sha ${text.toByteArray().size} $path"
            }
            installListedBundle(parseBundleListing(lines), destination.toFile(), 3) { path ->
                source.resolve(path).toFile().inputStream()
            }
            contents.forEach { (path, text) ->
                assertEquals(text, destination.resolve(path).toFile().readText())
            }

            source.resolve("index.php").writeText("<?php echo 2;")
            val tampered = runCatching {
                installListedBundle(parseBundleListing(lines), destination.toFile(), 2) { path ->
                    source.resolve(path).toFile().inputStream()
                }
            }
            assertTrue("A file that differs from its listing must fail", tampered.isFailure)
            listOf("x 1 a", "${"a".repeat(64)} -1 a", "${"a".repeat(64)} 1 ../a", "${"a".repeat(64)} 1 a//b")
                .forEach { line ->
                    assertTrue("Invalid listing must fail: $line", runCatching { parseBundleListing(listOf(line)) }.isFailure)
                }
        } finally {
            source.toFile().deleteRecursively()
            destination.toFile().deleteRecursively()
        }
    }

    @Test
    fun installsPackedBundleAndVerifiesEveryFile() {
        val assets = Files.createTempDirectory("pam-pack-assets")
        val destination = Files.createTempDirectory("pam-pack-destination")
        try {
            val packed = linkedMapOf(
                "index.php" to "<?php echo 1;",
                "pam-prebuilt/components/abc.json" to "{}",
                "src/Components/Row.pam" to "<template><View /></template>",
                "src/Empty.php" to "",
                // Larger than one bounded inflate step (128 KiB).
                "src/Big.php" to (0 until 40_000).joinToString("\n") { "<?php // line $it" },
            )
            val plain = mapOf("assets/logo.svg" to "<svg/>", "manifest.sha256" to "${"a".repeat(64)}\n")
            plain.forEach { (path, text) ->
                val file = assets.resolve(path)
                Files.createDirectories(file.parent)
                file.writeText(text)
            }
            fun sha(text: String) = hexDigest(
                java.security.MessageDigest.getInstance("SHA-256").digest(text.toByteArray()),
            )
            fun deflate(data: ByteArray): ByteArray {
                val deflater = java.util.zip.Deflater(9, true)
                deflater.setInput(data)
                deflater.finish()
                val output = java.io.ByteArrayOutputStream()
                val buffer = ByteArray(1024)
                while (!deflater.finished()) output.write(buffer, 0, deflater.deflate(buffer))
                deflater.end()
                return output.toByteArray()
            }
            // Two chunks: the first two files, then the rest.
            fun pack(entries: Map<String, String>, data: String = entries.values.joinToString(""), trailing: ByteArray = ByteArray(0)): ByteArray {
                val groups = entries.entries.toList().let { listOf(it.take(2), it.drop(2)) }
                var cursor = 0
                val chunks = groups.map { group ->
                    val length = group.sumOf { it.value.toByteArray().size }
                    val raw = data.toByteArray().copyOfRange(cursor, cursor + length).also { cursor += length }
                    group to deflate(raw).let { it to raw.size }
                }
                val index = buildString {
                    plain.forEach { (path, text) -> append("${sha(text)} ${text.toByteArray().size} a $path\n") }
                    chunks.forEach { (group, chunk) ->
                        append("c ${chunk.first.size} ${chunk.second}\n")
                        group.forEach { (path, text) -> append("${sha(text)} ${text.toByteArray().size} p $path\n") }
                    }
                }.toByteArray()
                return java.io.ByteArrayOutputStream().apply {
                    write("PNB1".toByteArray())
                    write(java.nio.ByteBuffer.allocate(4).order(java.nio.ByteOrder.LITTLE_ENDIAN).putInt(index.size).array())
                    write(index)
                    chunks.forEach { write(it.second.first) }
                    write(trailing)
                }.toByteArray()
            }
            val open = { path: String -> assets.resolve(path).toFile().inputStream() }
            val written = installPackedBundle(pack(packed).inputStream(), destination.toFile(), 3, openAsset = open)
            (packed + plain).forEach { (path, text) ->
                assertEquals(text, destination.resolve(path).toFile().readText())
            }
            // What the seal lists instead of walking the tree (board #898): the same files at the same sizes.
            assertEquals(
                ReleaseIntegrity.inventory(destination.toFile()).sortedBy { it.first },
                written.sortedBy { it.first },
            )
            assertEquals("Index order: plain assets, then the chunks", (plain.keys + packed.keys).toList(), written.map { it.first })

            destination.toFile().deleteRecursively()
            var deferred = emptyList<PackedBundleFile>()
            val writtenNow = installPackedBundle(pack(packed).inputStream(), destination.toFile(), 2,
                deferAssets = { deferred = it }, openAsset = { path ->
                    check(!path.startsWith("assets/")) { "Assets must not block PHP readiness" }
                    open(path)
                })
            assertEquals(listOf("assets/logo.svg"), deferred.map { it.path })
            assertTrue(destination.resolve("index.php").toFile().isFile)
            assertTrue(destination.resolve("manifest.sha256").toFile().isFile)
            assertTrue(!destination.resolve("assets/logo.svg").toFile().exists())
            assertEquals(
                "A deferred asset is not among the files written",
                ReleaseIntegrity.inventory(destination.toFile()).sortedBy { it.first },
                writtenNow.sortedBy { it.first },
            )

            val tampered = pack(packed, packed.values.joinToString("").replace("echo 1", "echo 2"))
            assertTrue(
                "Packed contents that differ from the index must fail",
                runCatching { installPackedBundle(tampered.inputStream(), destination.toFile(), 2, openAsset = open) }.isFailure,
            )
            // The last file of the second chunk is wrong: none of that chunk's files is written.
            val fresh = Files.createTempDirectory("pam-pack-tampered")
            try {
                val lastTampered = pack(packed, packed.values.joinToString("").replace("line 39999", "line 39998"))
                assertTrue(
                    "A chunk whose last file differs from the index must fail",
                    runCatching { installPackedBundle(lastTampered.inputStream(), fresh.toFile(), 2, openAsset = open) }.isFailure,
                )
                assertTrue(
                    "No file of a chunk that fails verification is written",
                    !fresh.resolve("src/Components/Row.pam").toFile().exists(),
                )
            } finally {
                fresh.toFile().deleteRecursively()
            }
            val truncated = pack(packed).let { it.copyOf(it.size - 3) }
            assertTrue(
                "A truncated pack must fail",
                runCatching { installPackedBundle(truncated.inputStream(), destination.toFile(), 2, openAsset = open) }.isFailure,
            )
            val trailing = pack(packed, trailing = byteArrayOf(1))
            assertTrue(
                "Trailing bytes must fail",
                runCatching { installPackedBundle(trailing.inputStream(), destination.toFile(), 2, openAsset = open) }.isFailure,
            )
            destination.resolve("assets/logo.svg").toFile().delete()
            assets.resolve("assets/logo.svg").writeText("<svg>changed</svg>")
            assertTrue(
                "A plain asset that differs from the index must fail",
                runCatching { installPackedBundle(pack(packed).inputStream(), destination.toFile(), 2, openAsset = open) }.isFailure,
            )
            val sha = "a".repeat(64)
            listOf(
                "x 1 a a",
                "$sha -1 a a",
                "$sha 1 x a",
                "${"A".repeat(64)} 1 a a",
                "$sha 1 a ../a",
                "$sha 1 a a//b",
                "$sha 1 a a\n$sha 1 a a",
                "$sha 1 p a",
                "c 5 2\n$sha 1 p a",
                "c 0 1\n$sha 1 p a",
                "c 5\n$sha 1 p a",
            ).forEach { index ->
                assertTrue("Invalid index must fail: $index", runCatching { parsePackedBundleIndex(index) }.isFailure)
            }
            val parsed = parsePackedBundleIndex("$sha 3 a x.css\nc 5 3\n$sha 1 p a\n$sha 2 p b/c.php\n")
            assertEquals(listOf("x.css"), parsed.plain.map { it.path })
            assertEquals(listOf(listOf("a", "b/c.php")), parsed.chunks.map { chunk -> chunk.files.map { it.path } })
        } finally {
            assets.toFile().deleteRecursively()
            destination.toFile().deleteRecursively()
        }
    }

    @Test
    fun derivesPathsAgainstCanonicalSandboxRoot() {
        val parent = Files.createTempDirectory("pam-file-root-test")
        try {
            val canonicalRoot = parent.resolve("canonical").createDirectory()
            val alias = parent.resolve("alias")
            Files.createSymbolicLink(alias, canonicalRoot)
            val child = canonicalRoot.resolve("story-responses").createDirectory()
                .resolve("response.webp").createFile()

            assertEquals(
                "story-responses/response.webp",
                relativeSandboxPath(alias.toFile(), child.toFile()),
            )
        } finally {
            parent.toFile().deleteRecursively()
        }
    }

    @Test
    fun validatesBundledAssetPaths() {
        assertEquals("assets/stories/background.webp", normalizedBundledAssetPath(" assets/stories/background.webp "))
        listOf("", "/absolute.png", "../secret", "assets/../secret", "assets//image.png").forEach { path ->
            val result = runCatching { normalizedBundledAssetPath(path) }
            assertTrue("Expected unsafe path to fail: $path", result.isFailure)
        }
    }

    @Test
    fun keepsActiveAndNewestRollbackRelease() {
        val root = Files.createTempDirectory("pam-releases-test")
        try {
            val active = root.resolve("a".repeat(64)).createDirectory()
            val newestRollback = root.resolve("b".repeat(64)).createDirectory()
            val stale = root.resolve("c".repeat(64)).createDirectory()
            root.resolve("not-a-release").createDirectory()
            root.resolve("d".repeat(64)).createFile().writeText("not a directory")
            newestRollback.setLastModifiedTime(FileTime.fromMillis(3_000))
            stale.setLastModifiedTime(FileTime.fromMillis(2_000))
            active.setLastModifiedTime(FileTime.fromMillis(1_000))

            val deletions = staleReleaseDirectories(
                releasesDirectory = root.toFile(),
                activeRelease = active.toFile(),
                retainedInactiveReleases = 1,
            )

            assertEquals(listOf(stale.toFile()), deletions)
            assertTrue(active.toFile().isDirectory)
            assertTrue(newestRollback.toFile().isDirectory)
        } finally {
            root.toFile().deleteRecursively()
        }
    }

    @Test
    fun stagesApplicationBundlesInDurableFilesInsteadOfPurgeableCache() {
        val files = Files.createTempDirectory("pam-files-test")
        try {
            val version = "a".repeat(64)
            val staging = installationStagingDirectory(files.toFile(), version)
            assertEquals(
                files.resolve("pam/staging/pam-install-$version").toFile(),
                staging,
            )
            assertTrue(staging.canonicalPath.startsWith(files.toFile().canonicalPath))
        } finally {
            files.toFile().deleteRecursively()
        }
    }

    @Test
    fun aFirstLaunchRunsBeforeTheReleaseIsSealedAndAnUnsealedOneIsExtractedAgain() {
        val root = Files.createTempDirectory("pam-seal").toFile()
        try {
            val bundle = PackedTestBundle(
                mapOf(
                    "index.php" to "<?php require __DIR__.'/vendor/autoload.php';",
                    "vendor/autoload.php" to "<?php // autoload",
                    "src/App.php" to "<?php final class App {}",
                ),
            )
            val pending = ArrayList<Runnable>()
            val installer = AssetInstaller(root, bundle::open, { emptyArray() }, sealer = { pending += it })

            val first = installer.launch()
            val release = checkNotNull(first.entry.parentFile)
            assertEquals(File(root, "pam/releases/${bundle.version}/index.php"), first.entry)
            assertEquals("<?php // autoload", File(release, "vendor/autoload.php").readText())
            assertEquals(1, pending.size)
            assertFalse("Sealing is left to the sealer", first.sealed.isDone)
            assertFalse("A release is not reused before it is sealed", ReleaseIntegrity.isComplete(release, bundle.version))
            val staged = checkNotNull(ReleaseIntegrity.installationId(release))
            assertTrue("The first launch keys OPcache on the staged id", OpcacheStamp.stamp(first.entry).endsWith("|$staged"))

            // That process died before its seal ran: the next launch extracts again, with a new id.
            val second = installer.launch()
            assertEquals(2, pending.size)
            assertEquals(2, bundle.packOpens)
            val restaged = checkNotNull(ReleaseIntegrity.installationId(release))
            assertNotEquals(staged, restaged)

            pending.last().run()
            assertTrue(second.sealed.isDone)
            assertTrue(ReleaseIntegrity.isComplete(release, bundle.version))
            assertEquals("The marker keeps the id OPcache was keyed on", restaged, ReleaseIntegrity.installationId(release))

            // Sealed: a later launch reuses it and seals nothing.
            val index = File(release, "index.php").lastModified()
            val third = installer.launch()
            assertTrue(third.sealed.isDone)
            assertEquals(2, pending.size)
            assertEquals(restaged, ReleaseIntegrity.installationId(release))
            assertEquals(index, File(release, "index.php").lastModified())
        } finally {
            root.deleteRecursively()
        }
    }

    @Test
    fun installReturnsOnlyOnceTheReleaseIsSealed() {
        val root = Files.createTempDirectory("pam-seal-sync").toFile()
        try {
            val bundle = PackedTestBundle(
                mapOf("index.php" to "<?php echo 1;"),
                plain = mapOf("vendor/composer/installed.json" to "{\"packages\":[]}"),
            )
            val entry = AssetInstaller(root, bundle::open, { emptyArray() }).install()
            val release = checkNotNull(entry.parentFile)

            assertEquals("<?php echo 1;", entry.readText())
            assertEquals("{\"packages\":[]}", File(release, "vendor/composer/installed.json").readText())
            assertTrue(ReleaseIntegrity.isComplete(release, bundle.version))
            // Plain assets are written unsynced: the seal covers them, so its marker must list them.
            File(release, "vendor/composer/installed.json").writeText("")
            assertFalse("The seal lists the plain assets it fsynced", ReleaseIntegrity.isComplete(release, bundle.version))
        } finally {
            root.deleteRecursively()
        }
    }

    @Test
    fun theSealListsThePackIndexAsTheTreeListingWouldWithoutWalkingTheRelease() {
        val root = Files.createTempDirectory("pam-seal-index").toFile()
        try {
            val bundle = PackedTestBundle(
                mapOf(
                    "index.php" to "<?php echo 1;",
                    "src/Empty.php" to "",
                    "vendor/composer/autoload_real.php" to "<?php // real",
                ),
                plain = mapOf(
                    "vendor/composer/installed.json" to "{\"packages\":[]}",
                    "assets/logo.svg" to "<svg/>",
                ),
            )
            val pending = ArrayList<Runnable>()
            val launch = AssetInstaller(root, bundle::open, { emptyArray() }, sealer = { pending += it }).launch()
            val release = checkNotNull(launch.entry.parentFile)
            pending.removeAt(0).run()

            // Without a stray file, the marker lists what listing the tree
            // lists: every file at its size, the staged id included (the
            // order differs: the index's, not the directory walk's).
            val inventory = ReleaseIntegrity.inventory(release)
                .filterNot { it.first.startsWith("assets/") || it.first == ".assets-ready" }
            assertEquals(inventory.map { "${it.second} ${it.first}" }.toSet(), markerEntries(release))
            assertTrue(markerEntries(release).contains("0 src/Empty.php"))
            assertTrue(markerEntries(release).any { it.endsWith(" ${ReleaseIntegrity.STAGED_ID}") })
            assertTrue(ReleaseIntegrity.isComplete(release, bundle.version))
        } finally {
            root.deleteRecursively()
        }
    }

    @Test
    fun aFileThatAppearsInTheReleaseBeforeTheSealIsNotInTheMarker() {
        val root = Files.createTempDirectory("pam-seal-stray").toFile()
        try {
            val bundle = PackedTestBundle(mapOf("index.php" to "<?php echo 1;", "src/App.php" to "<?php final class App {}"))
            val pending = ArrayList<Runnable>()
            val launch = AssetInstaller(root, bundle::open, { emptyArray() }, sealer = { pending += it }).launch()
            val release = checkNotNull(launch.entry.parentFile)
            // Written while the first launch runs and the seal waits for its first frame.
            val stray = File(release, "storage/cache.tmp").apply {
                checkNotNull(parentFile).mkdirs()
                writeText("partial")
            }
            pending.removeAt(0).run()

            assertFalse(
                "Only files verified against the index are sealed",
                markerEntries(release).any { it.endsWith(" storage/cache.tmp") },
            )
            // Intended (see the seal in AssetInstaller.launch): the file never
            // came from the bundle, so it neither keeps the release from being
            // reused nor makes it complete.
            stray.writeText("grown since the seal")
            assertTrue(ReleaseIntegrity.isComplete(release, bundle.version))
            stray.delete()
            assertTrue(ReleaseIntegrity.isComplete(release, bundle.version))
        } finally {
            root.deleteRecursively()
        }
    }

    private fun markerEntries(release: File): Set<String> =
        File(release, ReleaseIntegrity.MARKER).readLines().drop(1).filter { it.isNotEmpty() }.toSet()

    @Test
    fun aFirstLaunchRefusesABundleWithOneCorruptedByteAndActivatesNothing() {
        val root = Files.createTempDirectory("pam-seal-corrupt").toFile()
        try {
            val bundle = PackedTestBundle(
                mapOf("index.php" to "<?php require __DIR__.'/src/App.php';", "src/App.php" to "<?php final class App {}"),
                corrupt = true,
            )
            val pending = ArrayList<Runnable>()
            val launch = runCatching { AssetInstaller(root, bundle::open, { emptyArray() }, sealer = { pending += it }).launch() }

            assertTrue("A chunk that differs from the index is refused", launch.isFailure)
            assertFalse("No release is activated for PHP to read", File(root, "pam/releases/${bundle.version}").exists())
            assertTrue("Nothing is left to seal", pending.isEmpty())
        } finally {
            root.deleteRecursively()
        }
    }

    @Test
    fun anUpdateLaunchesTheNewReleaseWithoutTheOldOnesFiles() {
        val root = Files.createTempDirectory("pam-seal-update").toFile()
        try {
            val pending = ArrayList<Runnable>()
            val old = PackedTestBundle(mapOf("index.php" to "<?php echo 1;", "src/Removed.php" to "<?php // v1 only"))
            val oldEntry = AssetInstaller(root, old::open, { emptyArray() }, sealer = { pending += it }).launch().entry
            pending.removeAt(0).run()

            val new = PackedTestBundle(mapOf("index.php" to "<?php echo 2;", "src/Added.php" to "<?php // v2 only"))
            val launch = AssetInstaller(root, new::open, { emptyArray() }, sealer = { pending += it }).launch()
            val release = checkNotNull(launch.entry.parentFile)

            assertNotEquals(oldEntry.parentFile, release)
            assertEquals("<?php echo 2;", launch.entry.readText())
            assertTrue(File(release, "src/Added.php").isFile)
            assertFalse("No file of the previous version in the new release", File(release, "src/Removed.php").exists())
            assertEquals("The running release is left as it was", "<?php echo 1;", oldEntry.readText())
            pending.single().run()
            assertTrue(ReleaseIntegrity.isComplete(release, new.version))
        } finally {
            root.deleteRecursively()
        }
    }

    /**
     * Board #534: Gradle writes the third-party notices to `pam/NOTICES`
     * after the CLI hashed the bundle. A tree without a pack or a listing
     * (the oldest install path) verifies every file but the manifest, so it
     * must leave that root asset out, and only that one.
     */
    @Test
    fun aPlainTreeBundleInstallsBesideTheGeneratedNoticesAndNothingElseUnhashed() {
        val bundle = mapOf("index.php" to "<?php echo 1;", "src/App.php" to "<?php final class App {}")
        val notices = "THIRD-PARTY NOTICES\n"

        fun install(extra: Map<String, String>): Result<File> {
            val root = Files.createTempDirectory("pam-plain-tree").toFile()
            try {
                val assets = bundle + extra + ("manifest.sha256" to "${cliDigest(bundle)}\n")
                fun children(path: String): Array<String> {
                    val prefix = if (path == "pam") "" else path.removePrefix("pam/") + "/"
                    return assets.keys.filter { it.startsWith(prefix) && it != prefix.removeSuffix("/") }
                        .map { it.removePrefix(prefix).substringBefore('/') }.distinct().toTypedArray()
                }
                val open = { path: String ->
                    assets[path.removePrefix("pam/")]?.byteInputStream() ?: throw java.io.FileNotFoundException(path)
                }
                return runCatching {
                    AssetInstaller(root, open, { path -> if (path.startsWith("pam")) children(path) else emptyArray() })
                        .install()
                }
            } finally {
                root.deleteRecursively()
            }
        }

        assertTrue(install(mapOf("NOTICES" to notices)).isSuccess)
        assertTrue(install(emptyMap()).isSuccess)
        for (unhashed in listOf("src/NOTICES", "src/Extra.php")) {
            val failure = install(mapOf("NOTICES" to notices, unhashed to "x")).exceptionOrNull()
            assertEquals(unhashed, "Pam Native application bundle failed integrity verification", failure?.message)
        }
    }

    /** The CLI's `manifest.sha256` of flat [files]: each path, a NUL and its bytes, in path order. */
    private fun cliDigest(files: Map<String, String>): String {
        val digest = java.security.MessageDigest.getInstance("SHA-256")
        files.keys.sorted().forEach { path ->
            digest.update(path.toByteArray())
            digest.update(0)
            digest.update(files.getValue(path).toByteArray())
        }
        return hexDigest(digest.digest())
    }

    /** A `PNB1` bundle of [files] (plus its `manifest.sha256`) in one chunk, served like the APK assets. */
    private class PackedTestBundle(
        files: Map<String, String>,
        private val plain: Map<String, String> = emptyMap(),
        /** Flips one byte of the chunk after the index digests are taken. */
        corrupt: Boolean = false,
    ) {
        val version: String = hexDigest(sha256(files.keys.sorted().joinToString("\n").toByteArray()))
        var packOpens = 0
            private set
        private val pack: ByteArray

        init {
            val contents = files + ("manifest.sha256" to "$version\n")
            val raw = contents.values.joinToString("").toByteArray()
                .also { if (corrupt) it[it.size / 2] = (it[it.size / 2].toInt() xor 1).toByte() }
            val deflater = java.util.zip.Deflater(java.util.zip.Deflater.DEFAULT_COMPRESSION, true)
            val compressed = java.io.ByteArrayOutputStream().also { output ->
                deflater.setInput(raw)
                deflater.finish()
                val buffer = ByteArray(1024)
                while (!deflater.finished()) output.write(buffer, 0, deflater.deflate(buffer))
                deflater.end()
            }.toByteArray()
            val index = buildString {
                plain.forEach { (path, text) ->
                    append("${hexDigest(sha256(text.toByteArray()))} ${text.toByteArray().size} a $path\n")
                }
                append("c ${compressed.size} ${raw.size}\n")
                contents.forEach { (path, text) ->
                    append("${hexDigest(sha256(text.toByteArray()))} ${text.toByteArray().size} p $path\n")
                }
            }.toByteArray()
            pack = java.io.ByteArrayOutputStream().apply {
                write("PNB1".toByteArray())
                write(java.nio.ByteBuffer.allocate(4).order(java.nio.ByteOrder.LITTLE_ENDIAN).putInt(index.size).array())
                write(index)
                write(compressed)
            }.toByteArray()
        }

        fun open(path: String): java.io.InputStream = when (path) {
            "pam/manifest.sha256" -> "$version\n".byteInputStream()
            "pam-bundle.pnb" -> pack.inputStream().also { packOpens++ }
            else -> plain[path.removePrefix("pam/")]?.byteInputStream() ?: throw java.io.FileNotFoundException(path)
        }

        private fun sha256(bytes: ByteArray) = java.security.MessageDigest.getInstance("SHA-256").digest(bytes)
    }
}
