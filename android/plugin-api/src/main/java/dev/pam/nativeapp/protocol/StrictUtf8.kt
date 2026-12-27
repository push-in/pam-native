package dev.pam.nativeapp.protocol

import java.nio.ByteBuffer

/**
 * Strict UTF-8 (RFC 3629: no overlong forms, no surrogates, nothing above
 * U+10FFFF, no truncated sequence) for the wire's text values, the same
 * input a `CharsetDecoder` with `CodingErrorAction.REPORT` accepts.
 *
 * It checks the bytes in place. On Android, `Charsets.UTF_8.newDecoder()` is
 * an ICU decoder that opens a native converter per call, freed only when the
 * GC finds the decoder: validating a 10,000-row list item by item allocated
 * ~3 MB on the Java heap plus a native converter per row (board #702).
 */
object StrictUtf8 {
    /**
     * True when bytes [from, to) of [buffer] (absolute positions) are strict UTF-8.
     *
     * @throws IllegalArgumentException when the range is not inside the
     *   buffer (`0 <= from <= to <= limit`); a reversed range is an error,
     *   not an empty one.
     */
    fun isValid(buffer: ByteBuffer, from: Int, to: Int): Boolean {
        require(from in 0..to && to <= buffer.limit()) {
            "Range [$from, $to) is outside the buffer (limit ${buffer.limit()})"
        }
        var index = from
        while (index < to) {
            val lead = buffer.get(index).toInt() and 0xff
            if (lead < 0x80) {
                index++
                continue
            }
            val length = sequenceLength(lead)
            if (length == 0 || to - index < length) return false
            if (!validSecond(lead, buffer.get(index + 1).toInt() and 0xff)) return false
            for (offset in 2 until length) {
                if (buffer.get(index + offset).toInt() and 0xc0 != 0x80) return false
            }
            index += length
        }
        return true
    }

    fun isValid(bytes: ByteArray, from: Int = 0, to: Int = bytes.size): Boolean =
        isValid(ByteBuffer.wrap(bytes), from, to)

    /**
     * Bytes [from, to) of [bytes] as a String, or null when they are not strict UTF-8.
     *
     * @throws IllegalArgumentException when the range is not inside [bytes].
     */
    fun decode(bytes: ByteArray, from: Int = 0, to: Int = bytes.size): String? =
        if (isValid(bytes, from, to)) String(bytes, from, to - from, Charsets.UTF_8) else null

    /**
     * Bytes [from, to) of [buffer] (absolute positions) as a String, or null when invalid.
     *
     * @throws IllegalArgumentException when the range is not inside the buffer.
     */
    fun decode(buffer: ByteBuffer, from: Int, to: Int): String? {
        if (!isValid(buffer, from, to)) return null
        if (buffer.hasArray()) {
            return String(buffer.array(), buffer.arrayOffset() + from, to - from, Charsets.UTF_8)
        }
        val copy = ByteArray(to - from)
        buffer.duplicate().apply { limit(to); position(from) }.get(copy)
        return String(copy, Charsets.UTF_8)
    }

    /** Sequence length for a lead byte, 0 when the byte cannot start one. */
    private fun sequenceLength(lead: Int): Int =
        when (lead) {
            in 0xc2..0xdf -> 2
            in 0xe0..0xef -> 3
            in 0xf0..0xf4 -> 4
            else -> 0
        }

    /** The second byte also rules out overlong forms, surrogates and code points above U+10FFFF. */
    private fun validSecond(lead: Int, second: Int): Boolean =
        when (lead) {
            0xe0 -> second in 0xa0..0xbf
            0xed -> second in 0x80..0x9f
            0xf0 -> second in 0x90..0xbf
            0xf4 -> second in 0x80..0x8f
            else -> second and 0xc0 == 0x80
        }
}
