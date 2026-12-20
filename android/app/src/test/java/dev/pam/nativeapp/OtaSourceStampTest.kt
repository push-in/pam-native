package dev.pam.nativeapp

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import java.io.File

class OtaSourceStampTest {
    @get:Rule
    val temporary = TemporaryFolder()

    private val stamp = OtaSourceStamp(
        device = 64_772,
        inode = 1_310_745,
        size = 7_340_032,
        modifiedNanos = 1_766_082_000_123_456_789,
        changedNanos = 1_766_082_001_000_000_001,
    )

    @Test
    fun encodesOneLineThatParsesBack() {
        assertEquals(
            "pam-ota-source 1 64772 1310745 7340032 1766082000123456789 1766082001000000001\n",
            stamp.encode(),
        )
        assertEquals(stamp, OtaSourceStamp.parse(stamp.encode()))
        // Java longs: an inode above 2^63 arrives negative.
        val wide = stamp.copy(inode = -42)
        assertEquals(wide, OtaSourceStamp.parse(wide.encode()))
    }

    @Test
    fun anythingElseIsNoStamp() {
        val line = stamp.encode()
        listOf(
            "",
            line.trimEnd(),
            line + "\n",
            "\n" + line,
            line.replace("pam-ota-source 1", "pam-ota-source 2"),
            line.replace(" 7340032 ", " -7340032 "),
            line.replace(" 7340032 ", " 7340032  "),
            line.replace(" 7340032 ", " 0x700000 "),
            line.replace(" 1310745 ", " 99999999999999999999 "),
            line.replace("\n", "\r\n"),
            line.substringBeforeLast(' ') + "\n",
            line.replaceAfterLast(' ', "1766082001000000001 7\n"),
        ).forEach { assertNull(it, OtaSourceStamp.parse(it)) }
    }

    @Test
    fun writesAtomicallyAndReadsItBack() {
        val slot = temporary.newFolder("slot")
        OtaSourceStamp.write(slot, stamp)

        assertEquals(stamp, OtaSourceStamp.read(slot))
        assertFalse(File(slot, ".source.tmp").exists())
        OtaSourceStamp.delete(slot)
        assertNull(OtaSourceStamp.read(slot))
    }

    @Test
    fun aTruncatedOversizedOrMissingStampReadsAsNone() {
        val slot = temporary.newFolder("slot")
        assertNull(OtaSourceStamp.read(slot))
        assertNull(OtaSourceStamp.read(File(slot, "missing")))
        File(slot, ".source").writeText(stamp.encode().take(30))
        assertNull(OtaSourceStamp.read(slot))
        File(slot, ".source").writeText(stamp.encode() + " ".repeat(300))
        assertNull(OtaSourceStamp.read(slot))
        File(slot, ".source").delete()
        File(slot, ".source").mkdir()
        assertNull(OtaSourceStamp.read(slot))
    }
}
