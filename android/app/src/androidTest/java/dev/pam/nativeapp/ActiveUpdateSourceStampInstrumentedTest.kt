package dev.pam.nativeapp

import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import org.json.JSONObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import java.io.ByteArrayOutputStream
import java.io.File
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.security.MessageDigest

/**
 * Board #875: a launch with an OTA update active reuses the verified slot
 * without hashing `active.bundle` while the bundle's stat matches the slot's
 * [OtaSourceStamp]; any other state hashes it as before, so a bundle that no
 * longer matches `active.json` is still quarantined.
 */
@RunWith(AndroidJUnit4::class)
class ActiveUpdateSourceStampInstrumentedTest {
    private val context = InstrumentationRegistry.getInstrumentation().targetContext
    private val updates = File(context.filesDir, "pam/updates")
    private val ota = File(context.filesDir, "pam/ota-releases")
    private val embedded = File(context.filesDir, "pam-stamp-test/releases/${"e".repeat(64)}/index.php")

    @Before
    fun setUp() {
        clean()
        assertTrue(updates.mkdirs())
        File(updates, "active.base").writeText(embedded.parentFile!!.name)
    }

    @After
    fun tearDown() = clean()

    private fun clean() {
        updates.deleteRecursively()
        ota.deleteRecursively()
        File(context.filesDir, "pam-stamp-test").deleteRecursively()
    }

    private fun resolve() = ActiveUpdateInstaller(context).resolve(embedded)

    private fun release(name: String): ByteArray = pna1(
        linkedMapOf(
            "index.php" to "<?php require __DIR__.'/src/App.php';".toByteArray(),
            "src/App.php" to "<?php final class App { const NAME = '$name'; }".toByteArray(),
        ),
    )

    /** Writes [bundle] as `active.bundle` (a new inode) and its digest as `active.json`. */
    private fun activate(bundle: ByteArray): String {
        write(File(updates, "active.bundle"), bundle)
        File(updates, "active.json").writeText(manifest(sha256Hex(bundle)))
        return sha256Hex(bundle)
    }

    private fun write(target: File, bytes: ByteArray, modifiedMillis: Long? = null) {
        val temporary = File(target.parentFile, "${target.name}.incoming")
        temporary.writeBytes(bytes)
        if (modifiedMillis != null) assertTrue(temporary.setLastModified(modifiedMillis))
        assertTrue(temporary.renameTo(target))
    }

    private fun manifest(digest: String) = JSONObject().put("version", 1).put("bundleSha256", digest).toString()

    private fun slot(digest: String) = File(ota, digest)

    private fun assertQuarantined() {
        assertFalse(File(updates, "active.bundle").exists())
        assertTrue(File(updates, "failed.bundle").isFile)
        assertTrue(File(updates, "failed.json").isFile)
    }

    @Test
    fun aVerifiedLaunchStampsTheSlotWithTheBundleItHashed() {
        val digest = activate(release("a"))

        assertEquals(File(slot(digest), "index.php"), resolve())

        val stamp = OtaSourceStamp.read(slot(digest))
        assertNotNull(stamp)
        assertEquals(OtaSourceStamp.of(File(updates, "active.bundle")), stamp)
        assertEquals(File(updates, "active.bundle").length(), stamp!!.size)
        assertEquals(File(slot(digest), "index.php"), resolve())
    }

    /**
     * Shows the hash is skipped: a bundle whose stat was stamped by hand
     * (here, over other bytes) runs its slot. Only a writer inside the app's
     * sandbox can do that, and it could edit the extracted PHP as well.
     */
    @Test
    fun aMatchingStampSkipsTheHash() {
        val digest = activate(release("a"))
        resolve()
        write(File(updates, "active.bundle"), release("b"))
        OtaSourceStamp.write(slot(digest), OtaSourceStamp.of(File(updates, "active.bundle"))!!)

        assertEquals(File(slot(digest), "index.php"), resolve())
        assertTrue(File(updates, "active.bundle").isFile)
    }

    /** `UpdateSlotManager::rollback()` without `previous.json`: the bundle is the previous one, the manifest is not. */
    @Test
    fun aRollbackWithoutPreviousMetadataIsStillQuarantined() {
        write(File(updates, "previous.bundle"), release("previous"))
        activate(release("reverted"))
        resolve()

        assertTrue(File(updates, "active.bundle").renameTo(File(updates, "failed.bundle")))
        assertTrue(File(updates, "previous.bundle").renameTo(File(updates, "active.bundle")))

        assertEquals(embedded, resolve())
        assertQuarantined()
    }

    /** `UpdateSlotManager::activate()` killed after the bundle rename, before the manifest rename. */
    @Test
    fun anActivationInterruptedBetweenTheRenamesIsStillQuarantined() {
        activate(release("old"))
        resolve()

        write(File(updates, "candidate.bundle"), release("new"))
        assertTrue(File(updates, "active.bundle").renameTo(File(updates, "previous.bundle")))
        assertTrue(File(updates, "candidate.bundle").renameTo(File(updates, "active.bundle")))

        assertEquals(embedded, resolve())
        assertQuarantined()
    }

    @Test
    fun anotherBundleWithTheSameSizeAndModificationTimeIsHashed() {
        val modified = 1_766_000_000_000L
        val bundle = release("a")
        write(File(updates, "active.bundle"), bundle, modified)
        File(updates, "active.json").writeText(manifest(sha256Hex(bundle)))
        resolve()

        val other = release("b")
        assertEquals(bundle.size, other.size)
        write(File(updates, "active.bundle"), other, modified)
        assertEquals(modified, File(updates, "active.bundle").lastModified())

        assertEquals(embedded, resolve())
        assertQuarantined()
    }

    @Test
    fun aCorruptStampHashesAgainAndRunsAGoodBundle() {
        val digest = activate(release("a"))
        resolve()
        val expected = OtaSourceStamp.read(slot(digest))
        for (corrupt in listOf("", "pam-ota-source 1 1 2", "garbage\n", "x".repeat(4096))) {
            File(slot(digest), OtaSourceStamp.FILE).writeText(corrupt)

            assertEquals(File(slot(digest), "index.php"), resolve())
            assertTrue(File(updates, "active.bundle").isFile)
            assertEquals(expected, OtaSourceStamp.read(slot(digest)))
        }
    }

    @Test
    fun aSlotExtractedAgainLosesTheOldStampFirst() {
        val digest = activate(release("a"))
        resolve()
        // Truncated by a killed process: the marker no longer matches.
        File(slot(digest), "src/App.php").writeBytes(ByteArray(0))
        File(slot(digest), OtaSourceStamp.FILE).writeText("pam-ota-source 1 0 0 1 0 0\n")

        assertEquals(File(slot(digest), "index.php"), resolve())
        assertTrue(File(slot(digest), "src/App.php").length() > 0)
        assertEquals(OtaSourceStamp.of(File(updates, "active.bundle")), OtaSourceStamp.read(slot(digest)))
    }

    /**
     * Board #886: the launch passes callbacks for the embedded release's
     * name (read from the APK manifest) and for the embedded entry (waits for
     * the install). A valid slot never calls the second one; every fallback
     * does, and gets the embedded entry back. Without an update the name is
     * not read at all.
     */
    private var embeddedWaits = 0
    private var nameReads = 0

    private fun resolveWithoutWaiting(): File =
        ActiveUpdateInstaller(context).resolve(
            embeddedRelease = {
                nameReads++
                embedded.parentFile!!.name
            },
            embeddedEntry = {
                embeddedWaits++
                embedded
            },
        )

    @Test
    fun aValidSlotRunsWithoutWaitingForTheEmbeddedInstall() {
        val digest = activate(release("a"))

        // First launch hashes the bundle, the next ones go through the stamp.
        assertEquals(File(slot(digest), "index.php"), resolveWithoutWaiting())
        assertEquals(File(slot(digest), "index.php"), resolveWithoutWaiting())
        assertEquals(0, embeddedWaits)
    }

    @Test
    fun aBundleThatFailsItsDigestWaitsForTheEmbeddedEntry() {
        write(File(updates, "active.bundle"), release("a"))
        File(updates, "active.json").writeText(manifest(sha256Hex(release("other"))))

        assertEquals(embedded, resolveWithoutWaiting())
        assertEquals(1, embeddedWaits)
        assertQuarantined()
    }

    @Test
    fun aSlotOverAnotherEmbeddedReleaseWaitsForTheEmbeddedEntry() {
        val digest = activate(release("a"))
        resolveWithoutWaiting()
        File(updates, "active.base").writeText("f".repeat(64))

        assertEquals(embedded, resolveWithoutWaiting())
        assertEquals(1, embeddedWaits)
        assertFalse(slot(digest).exists())
        assertFalse(File(updates, "active.bundle").exists())
    }

    @Test
    fun noActiveUpdateWaitsForTheEmbeddedEntry() {
        assertEquals(embedded, resolveWithoutWaiting())
        assertEquals(1, embeddedWaits)
        assertEquals(0, nameReads)
    }

    private fun pna1(files: Map<String, ByteArray>): ByteArray = ByteArrayOutputStream().apply {
        write("PNA1".toByteArray())
        write(le32(files.size))
        files.forEach { (path, bytes) ->
            write(ByteBuffer.allocate(2).order(ByteOrder.LITTLE_ENDIAN).putShort(path.length.toShort()).array())
            write(path.toByteArray())
            write(le32(bytes.size))
            write(bytes)
        }
    }.toByteArray()

    private fun le32(value: Int) = ByteBuffer.allocate(4).order(ByteOrder.LITTLE_ENDIAN).putInt(value).array()

    private fun sha256Hex(bytes: ByteArray) =
        MessageDigest.getInstance("SHA-256").digest(bytes).joinToString("") { "%02x".format(it) }
}
