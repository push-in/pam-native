package dev.pam.nativeapp

import android.content.Context
import org.json.JSONObject
import java.io.File
import java.security.MessageDigest

/** Resolves an already verified PHP OTA slot without granting the host network authority. */
internal class ActiveUpdateInstaller(private val context: Context) {
    /** [resolve] with an embedded release that is already installed. */
    fun resolve(embeddedEntry: File): File = resolve({ embeddedEntry.parentFile?.name.orEmpty() }) { embeddedEntry }

    /**
     * The entry to run: the active OTA slot when it is valid for
     * [embeddedRelease] (the embedded bundle's name, `releases/<name>`, read
     * only when a slot exists), otherwise [embeddedEntry]. A valid slot never
     * calls [embeddedEntry], so
     * a launch with an update active does not wait for the embedded install
     * it does not run (board #886); that install keeps going in the
     * background as the fallback of a later launch.
     */
    fun resolve(embeddedRelease: () -> String, embeddedEntry: () -> File): File {
        val updates = File(context.filesDir, "pam/updates")
        val bundle = File(updates, "active.bundle")
        val metadata = File(updates, "active.json")
        if (!bundle.isFile || !metadata.isFile) return embeddedEntry()
        // An OTA slot patches the APK bundle it was activated over. Once a
        // newer APK ships a different embedded bundle, that bundle wins: the
        // slot is discarded instead of masking the install until `pm clear`.
        val release = embeddedRelease()
        val base = File(updates, BASE_STAMP)
        val recordedBase = if (base.isFile) base.readText(Charsets.UTF_8).trim() else ""
        if (recordedBase.isEmpty()) {
            runCatching { base.writeText(release, Charsets.UTF_8) }
        } else if (recordedBase != release) {
            discardSupersededUpdates(updates)
            return embeddedEntry()
        }

        return runCatching {
            require(bundle.length() in 1..MAX_BUNDLE_BYTES.toLong()) { "OTA bundle size is invalid" }
            val manifest = JSONObject(metadata.readText(Charsets.UTF_8))
            require(manifest.optInt("version") in 1..2) { "OTA manifest version is invalid" }
            val expected = manifest.getString("bundleSha256")
            // The digest names the slot directory: lowercase hex, whole string.
            require(expected.matches(Regex("[a-f0-9]{64}"))) { "OTA bundle digest is invalid" }
            val destination = File(context.filesDir, "pam/ota-releases/$expected")
            val entry = File(destination, "index.php")

            // The bundle verified into this slot is still the one in place
            // (OtaSourceStamp): skip the hash of the whole bundle.
            val source = OtaSourceStamp.of(bundle)
            if (source != null && OtaSourceStamp.read(destination) == source) {
                val complete = PamTrace.section(PamTrace.START_OTA_SLOT) {
                    ReleaseIntegrity.isComplete(destination, expected)
                }
                if (complete) return@runCatching entry
            }

            val actual = PamTrace.section(PamTrace.START_OTA_DIGEST) { sha256(bundle) }
            require(actual == expected) { "OTA bundle integrity check failed" }
            // Same rule as the embedded release: a slot is reused only when its
            // completion marker lists every file at its size; an extraction
            // interrupted by a killed process is redone, never run truncated.
            val complete = PamTrace.section(PamTrace.START_OTA_SLOT) {
                ReleaseIntegrity.isComplete(destination, expected)
            }
            if (!complete) {
                OtaSourceStamp.delete(destination)
                DevBundle.extract(bundle.readBytes(), destination, MAX_BUNDLE_BYTES, durable = expected)
            }
            // Only for the bundle that was hashed: a rename during the hash
            // changes the stat, and the next launch hashes again.
            if (source != null && OtaSourceStamp.of(bundle) == source) {
                runCatching { OtaSourceStamp.write(destination, source) }
            }
            entry
        }.getOrElse {
            quarantine(updates)
            embeddedEntry()
        }
    }

    private fun discardSupersededUpdates(updates: File) {
        updates.listFiles().orEmpty().forEach { it.deleteRecursively() }
        File(context.filesDir, "pam/ota-releases").deleteRecursively()
    }

    private fun quarantine(updates: File) {
        val failed = File(updates, "failed.bundle")
        if (failed.exists()) failed.delete()
        File(updates, "active.bundle").renameTo(failed)
        val failedMetadata = File(updates, "failed.json")
        if (failedMetadata.exists()) failedMetadata.delete()
        File(updates, "active.json").renameTo(failedMetadata)
    }

    private fun sha256(file: File): String {
        val digest = MessageDigest.getInstance("SHA-256")
        file.inputStream().use { input ->
            val buffer = ByteArray(64 * 1024)
            while (true) {
                val count = input.read(buffer)
                if (count < 0) break
                digest.update(buffer, 0, count)
            }
        }
        return digest.digest().joinToString("") { "%02x".format(it) }
    }

    private companion object {
        const val MAX_BUNDLE_BYTES = 256 * 1024 * 1024
        const val BASE_STAMP = "active.base"
    }
}
