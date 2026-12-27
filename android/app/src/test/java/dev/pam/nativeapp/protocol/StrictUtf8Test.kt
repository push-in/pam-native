package dev.pam.nativeapp.protocol

import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.nio.charset.CharacterCodingException
import java.nio.charset.CodingErrorAction
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

class StrictUtf8Test {
    /** The decoder StrictUtf8 replaced: the JDK's, reporting every malformed input. */
    private fun reference(bytes: ByteArray): String? =
        try {
            Charsets.UTF_8.newDecoder()
                .onMalformedInput(CodingErrorAction.REPORT)
                .onUnmappableCharacter(CodingErrorAction.REPORT)
                .decode(ByteBuffer.wrap(bytes))
                .toString()
        } catch (_: CharacterCodingException) {
            null
        }

    private fun assertSameAsReference(bytes: ByteArray) {
        val expected = reference(bytes)
        assertEquals(bytes.joinToString(" ") { "%02x".format(it) }, expected, StrictUtf8.decode(bytes))
        assertEquals(expected != null, StrictUtf8.isValid(bytes))
    }

    @Test
    fun everySequenceOfUpToThreeBytesMatchesTheStrictJdkDecoder() {
        val one = ByteArray(1)
        val two = ByteArray(2)
        val three = ByteArray(3)
        for (first in 0..0xff) {
            one[0] = first.toByte()
            assertSameAsReference(one)
            two[0] = first.toByte()
            three[0] = first.toByte()
            for (second in 0..0xff) {
                two[1] = second.toByte()
                assertSameAsReference(two)
                three[1] = second.toByte()
                for (third in 0..0xff) {
                    three[2] = third.toByte()
                    // Only the boundaries of each continuation range matter
                    // past the first two bytes, plus ASCII: keeps it ~1 s.
                    if (third !in CONTINUATION_EDGES) continue
                    assertSameAsReference(three)
                }
            }
        }
    }

    @Test
    fun fourByteSequencesMatchTheStrictJdkDecoderAtEveryRangeEdge() {
        val four = ByteArray(4)
        for (first in 0xf0..0xff) {
            for (second in 0..0xff) {
                for (third in CONTINUATION_EDGES) {
                    for (fourth in CONTINUATION_EDGES) {
                        four[0] = first.toByte()
                        four[1] = second.toByte()
                        four[2] = third.toByte()
                        four[3] = fourth.toByte()
                        assertSameAsReference(four)
                    }
                }
            }
        }
    }

    @Test
    fun knownSequencesAreAcceptedOrRejected() {
        assertEquals("é😀€", StrictUtf8.decode("é😀€".toByteArray()))
        assertEquals("", StrictUtf8.decode(ByteArray(0)))
        // Overlong NUL, surrogate U+D800, U+110000, truncated euro sign, lone continuation.
        listOf("c080", "eda080", "f4908080", "e282", "80").forEach { hex ->
            assertNull(hex, StrictUtf8.decode(hex.hexBytes()))
        }
        // U+FFFF and U+10FFFF are noncharacters, still valid UTF-8.
        assertEquals("￿", StrictUtf8.decode("efbfbf".hexBytes()))
        assertEquals("􏿿", StrictUtf8.decode("f48fbfbf".hexBytes()))
    }

    @Test
    fun rangesUseAbsolutePositionsAndNeverReadPastTheEnd() {
        val bytes = "xx".toByteArray() + "é".toByteArray() + byteArrayOf(0xe2.toByte())
        assertEquals("é", StrictUtf8.decode(bytes, 2, 4))
        // The truncated euro sign right after the range is not part of it.
        assertTrue(StrictUtf8.isValid(bytes, 0, 4))
        assertFalse(StrictUtf8.isValid(bytes, 0, 5))
        // A range that splits a sequence is invalid.
        assertFalse(StrictUtf8.isValid(bytes, 0, 3))

        val heap = ByteBuffer.wrap(bytes)
        val readOnly = heap.asReadOnlyBuffer()
        val direct = ByteBuffer.allocateDirect(bytes.size).put(bytes).also { it.flip() }
        listOf(heap, readOnly, direct).forEach { buffer ->
            assertEquals("é", StrictUtf8.decode(buffer, 2, 4))
            assertNull(StrictUtf8.decode(buffer, 2, 5))
            // Absolute reads: the buffer's own position does not move.
            assertEquals(0, buffer.position())
        }
        val offsetArray = ByteBuffer.wrap(byteArrayOf(0x41) + bytes, 1, bytes.size).slice()
        assertEquals("é", StrictUtf8.decode(offsetArray, 2, 4))
    }

    @Test
    fun aRangeOutsideTheBufferIsRejectedInsteadOfReadAsEmpty() {
        val bytes = "abc".toByteArray()
        val heap = ByteBuffer.wrap(bytes)
        val direct = ByteBuffer.allocateDirect(bytes.size).put(bytes).also { it.flip() }
        listOf(heap, direct).forEach { buffer ->
            // Reversed: before, the loop never ran and the range passed as valid.
            assertThrows(IllegalArgumentException::class.java) { StrictUtf8.isValid(buffer, 2, 1) }
            assertThrows(IllegalArgumentException::class.java) { StrictUtf8.decode(buffer, 2, 1) }
            assertThrows(IllegalArgumentException::class.java) { StrictUtf8.isValid(buffer, -1, 2) }
            assertThrows(IllegalArgumentException::class.java) { StrictUtf8.isValid(buffer, 0, 4) }
            // Empty ranges, at either end, are valid and decode to "".
            assertTrue(StrictUtf8.isValid(buffer, 0, 0))
            assertEquals("", StrictUtf8.decode(buffer, 3, 3))
        }
        // The limit, not the capacity, ends the buffer.
        val limited = ByteBuffer.wrap(bytes).apply { limit(2) }
        assertThrows(IllegalArgumentException::class.java) { StrictUtf8.isValid(limited, 0, 3) }
        assertThrows(IllegalArgumentException::class.java) { StrictUtf8.isValid(bytes, 3, 2) }
        assertThrows(IllegalArgumentException::class.java) { StrictUtf8.decode(bytes, 1, 0) }
    }

    @Test
    fun packedListsDecodeTheSameStringsAndStillRejectMalformedItems() {
        val items = (1..10_000).map { "Virtualized native row #$it" } + listOf("", "é😀", "\u0000")
        val encoded = items.map(String::toByteArray)
        val list = ByteBuffer.allocate(Int.SIZE_BYTES + encoded.sumOf { Int.SIZE_BYTES + it.size })
            .order(ByteOrder.LITTLE_ENDIAN)
            .apply {
                putInt(items.size)
                encoded.forEach { putInt(it.size); put(it) }
                flip()
            }
        val decoded = PackedStringList.decode(list.asReadOnlyBuffer().order(ByteOrder.LITTLE_ENDIAN))
        assertEquals(items.size, decoded.size)
        assertEquals(items, (0 until decoded.size).map(decoded::get))

        // A malformed item anywhere fails the whole list, as before.
        val broken = list.array().copyOf()
        // The last byte of row #10000, before the 3 extra items.
        broken[broken.size - encoded.takeLast(3).sumOf { Int.SIZE_BYTES + it.size } - 1] = 0xc0.toByte()
        assertThrows(ProtocolException::class.java) {
            PackedStringList.decode(ByteBuffer.wrap(broken).order(ByteOrder.LITTLE_ENDIAN))
        }
    }

    @Test
    fun wireMapKeepsRejectingMalformedText() {
        val value = byteArrayOf(0xed.toByte(), 0xa0.toByte(), 0x80.toByte())
        val wire = ByteBuffer.allocate(2 + 2 + 1 + 1 + 4 + value.size).order(ByteOrder.LITTLE_ENDIAN).apply {
            putShort(1.toShort())
            putShort(1.toShort())
            put('a'.code.toByte())
            put(1.toByte())
            putInt(value.size)
            put(value)
        }.array()
        val error = assertThrows(IllegalArgumentException::class.java) { WireMap.decode(wire) }
        assertEquals("Native module value is not valid UTF-8", error.message)
        val text = "ok é".toByteArray()
        val valid = ByteBuffer.allocate(2 + 2 + 1 + 1 + 4 + text.size).order(ByteOrder.LITTLE_ENDIAN).apply {
            putShort(1.toShort())
            putShort(1.toShort())
            put('a'.code.toByte())
            put(1.toByte())
            putInt(text.size)
            put(text)
        }.array()
        assertEquals(WireValue.Text("ok é"), WireMap.decode(valid)["a"])
        assertArrayEquals(text, (WireMap.decode(valid)["a"] as WireValue.Text).value.toByteArray())
    }

    private fun String.hexBytes(): ByteArray = chunked(2).map { it.toInt(16).toByte() }.toByteArray()

    private companion object {
        val CONTINUATION_EDGES = intArrayOf(0x00, 0x41, 0x7f, 0x80, 0x81, 0x8f, 0x90, 0x9f, 0xa0, 0xbf, 0xc0, 0xff)
    }
}
