package dev.pam.nativeapp

import android.os.Build
import android.system.Os
import android.system.OsConstants
import android.system.StructStat
import java.io.File

/**
 * `ota-releases/<sha>/.source`: the `lstat` of the `active.bundle` whose
 * SHA-256 matched `active.json` when that release was extracted or last
 * verified (board #875). While `active.bundle` keeps the same device, inode,
 * size, modification and change time, a launch reuses the verified slot
 * instead of hashing the whole bundle again.
 *
 * `UpdateSlotManager` swaps `active.bundle` and `active.json` in separate
 * renames, so a rollback without `previous.json` or a process killed between
 * them leaves a bundle that does not match the manifest. Every rename puts
 * another inode at `active.bundle` (and a rename changes the file's ctime,
 * which `utimensat` cannot set back), so the stamp no longer matches, the
 * launch hashes the bundle and quarantines it as before.
 *
 * Out of scope, like [ReleaseIntegrity.isComplete]: whoever writes in the
 * app's sandbox can rewrite the bundle in place and restore its times, but
 * can as well edit the extracted PHP, which no launch reads back. The stamp
 * guards against stale and accidentally corrupted state, not local tampering.
 *
 * Format, one line: `pam-ota-source 1 <dev> <ino> <size> <mtime ns> <ctime ns>`.
 * Anything else, or a missing or unreadable file, means "hash the bundle".
 */
internal data class OtaSourceStamp(
    val device: Long,
    val inode: Long,
    val size: Long,
    val modifiedNanos: Long,
    val changedNanos: Long,
) {
    fun encode(): String = "$HEADER $device $inode $size $modifiedNanos $changedNanos\n"

    companion object {
        const val FILE = ".source"
        private const val HEADER = "pam-ota-source 1"
        private const val MAX_BYTES = 256
        private const val NANOS_PER_SECOND = 1_000_000_000L
        private val FORMAT = Regex("""pam-ota-source 1 (-?\d{1,19}) (-?\d{1,19}) (\d{1,19}) (-?\d{1,19}) (-?\d{1,19})\n""")

        fun parse(text: String): OtaSourceStamp? {
            val fields = FORMAT.matchEntire(text)?.groupValues?.drop(1) ?: return null
            val values = fields.map { it.toLongOrNull() ?: return null }
            return OtaSourceStamp(values[0], values[1], values[2], values[3], values[4])
        }

        /** The stamp of a regular file at [file] (not followed if a symlink), or null. */
        fun of(file: File): OtaSourceStamp? {
            val stat = try {
                Os.lstat(file.path)
            } catch (_: Exception) {
                return null
            }
            if (!OsConstants.S_ISREG(stat.st_mode)) return null
            return of(stat)
        }

        private fun of(stat: StructStat): OtaSourceStamp =
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O_MR1) {
                OtaSourceStamp(
                    stat.st_dev, stat.st_ino, stat.st_size,
                    stat.st_mtim.tv_sec * NANOS_PER_SECOND + stat.st_mtim.tv_nsec,
                    stat.st_ctim.tv_sec * NANOS_PER_SECOND + stat.st_ctim.tv_nsec,
                )
            } else {
                // API 26 has whole seconds only: device, inode and size still
                // tell a renamed bundle apart.
                OtaSourceStamp(
                    stat.st_dev, stat.st_ino, stat.st_size,
                    stat.st_mtime * NANOS_PER_SECOND, stat.st_ctime * NANOS_PER_SECOND,
                )
            }

        /** The stamp recorded in [slot], or null when absent, too long or malformed. */
        fun read(slot: File): OtaSourceStamp? {
            val bytes = try {
                File(slot, FILE).inputStream().use { input ->
                    val buffer = ByteArray(MAX_BYTES + 1)
                    var count = 0
                    while (count < buffer.size) {
                        val read = input.read(buffer, count, buffer.size - count)
                        if (read < 0) break
                        count += read
                    }
                    if (count > MAX_BYTES) return null
                    buffer.copyOf(count)
                }
            } catch (_: Exception) {
                return null
            }
            return parse(bytes.toString(Charsets.UTF_8))
        }

        /** Records [stamp] in [slot] atomically (temporary file, then rename). */
        fun write(slot: File, stamp: OtaSourceStamp) {
            val temporary = File(slot, "$FILE.tmp")
            temporary.writeText(stamp.encode(), Charsets.UTF_8)
            if (!temporary.renameTo(File(slot, FILE))) {
                temporary.delete()
                error("Cannot record the OTA source stamp")
            }
        }

        fun delete(slot: File) {
            File(slot, FILE).delete()
        }
    }
}
