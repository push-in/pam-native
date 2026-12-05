package dev.pam.nativeapp.protocol

import java.nio.ByteBuffer
import java.nio.ByteOrder
import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Test

class PamProtocolTest {
    @Test
    fun protocolEnumsRemainSequentialAndAppendOnly() {
        assertEquals((1..31).toList(), NodeKind.entries.map(NodeKind::value))
        assertEquals((1..80).toList() + listOf(1001, 1002), EventKind.entries.map(EventKind::value))
        assertEquals((1..543).toList() + (1001..1041).toList(), PropKey.entries.map(PropKey::value))
        assertEquals(543, PAM_CORE_PROPERTY_LIMIT)
        assertEquals(80, PAM_CORE_EVENT_LIMIT)
        assertEquals(1001, PAM_EXTENSION_BASE)
        assertEquals(
            (1..19).toList(),
            dev.pam.nativeapp.modules.NativeOperation.entries.map { it.value },
        )
    }

    @Test
    fun extensionPropertyDecodesFromTheOrdinaryU16Field() {
        // Update(id 7, key 1001, set, bool true): the engine encoder's bytes.
        val mutations = BatchDecoder.decode(
            ByteBuffer.wrap("504e4231010001000000030700000000000000e903010401".hexBytes()),
        )
        assertEquals(PropKey.LIST_FOLLOW_END_ON_RESIZE, (mutations.single() as Mutation.Update).key)
        assertThrows(Exception::class.java) {
            BatchDecoder.decode(
                ByteBuffer.wrap("504e4231010001000000030700000000000000e8fd010401".hexBytes()),
            )
        }
    }

    @Test
    fun rustGoldenSetRootBatchDecodesOnAndroid() {
        val mutations = BatchDecoder.decode(
            ByteBuffer.wrap(
                "504e4231010001000000060100000000000000".hexBytes(),
            ),
        )

        assertEquals(listOf(Mutation.SetRoot(1)), mutations)
    }

    @Test
    fun rustGoldenLayoutWithNegativeOriginDecodesOnAndroid() {
        // `position: absolute; top: -200px; left: -34px` child of the root.
        val mutations = BatchDecoder.decode(
            ByteBuffer.wrap(
                "504e4231010001000000050200000000000000000008c2000048c30000c34300004843"
                    .hexBytes(),
            ),
        )

        assertEquals(
            listOf(Mutation.Layout(2, Frame(x = -34f, y = -200f, width = 390f, height = 200f))),
            mutations,
        )
    }

    @Test
    fun layoutOriginsAcceptAnyFiniteValueAndSizesMustBeNonNegative() {
        assertEquals(
            Frame(-0.5f, -1e6f, 0f, 0f),
            (BatchDecoder.decode(layoutBatch(-0.5f, -1e6f, 0f, 0f)).single() as Mutation.Layout).frame,
        )
        listOf(
            layoutBatch(Float.NaN, 0f, 1f, 1f),
            layoutBatch(0f, Float.NEGATIVE_INFINITY, 1f, 1f),
            layoutBatch(0f, 0f, -1f, 1f),
            layoutBatch(0f, 0f, 1f, -0.01f),
            layoutBatch(0f, 0f, Float.POSITIVE_INFINITY, 1f),
            layoutBatch(0f, 0f, 1f, Float.NaN),
        ).forEach { batch ->
            assertThrows(ProtocolException::class.java) { BatchDecoder.decode(batch) }
        }
    }

    @Test
    fun decoderRejectsVersionMismatchAndTrailingBytes() {
        val golden = "504e4231010001000000060100000000000000".hexBytes()
        val wrongVersion = golden.copyOf().also { it[4] = 2 }
        val trailing = golden + byteArrayOf(0)

        assertThrows(IllegalStateException::class.java) {
            BatchDecoder.decode(ByteBuffer.wrap(wrongVersion))
        }
        assertThrows(IllegalStateException::class.java) {
            BatchDecoder.decode(ByteBuffer.wrap(trailing))
        }
    }

    @Test
    fun decoderEnforcesSharedPropertyAndNodeLimits() {
        val acceptedText = BatchDecoder.decode(textBatch(1024 * 1024))
        val text = (acceptedText.single() as Mutation.Create)
            .node.properties.getValue(PropKey.TEXT) as PropValue.Text
        assertEquals(1024 * 1024, text.value.length)
        assertThrows(IllegalStateException::class.java) {
            BatchDecoder.decode(textBatch(1024 * 1024 + 1))
        }

        assertEquals(
            128,
            (BatchDecoder.decode(propertyBatch(128)).single() as Mutation.Create)
                .node.properties.size,
        )
        assertThrows(IllegalStateException::class.java) {
            BatchDecoder.decode(propertyBatch(129))
        }
    }

    @Test
    fun decoderRejectsMalformedUtf8AcrossTextContainers() {
        val invalid = byteArrayOf(0xc3.toByte(), 0x28)
        assertThrows(ProtocolException::class.java) {
            BatchDecoder.decode(textBatch(invalid))
        }

        val list = ByteBuffer.allocate(10).order(ByteOrder.LITTLE_ENDIAN).apply {
            putInt(1)
            putInt(invalid.size)
            put(invalid)
            flip()
        }
        assertThrows(ProtocolException::class.java) { PackedStringList.decode(list) }

        val sections = ByteBuffer.allocate(14).order(ByteOrder.LITTLE_ENDIAN).apply {
            putInt(1)
            putInt(invalid.size)
            put(invalid)
            putInt(0)
            flip()
        }
        assertThrows(ProtocolException::class.java) { PackedSectionList.decode(sections) }

        val wire = ByteBuffer.allocate(12).order(ByteOrder.LITTLE_ENDIAN).apply {
            putShort(1.toShort())
            putShort(1.toShort())
            put('a'.code.toByte())
            put(1.toByte())
            putInt(invalid.size)
            put(invalid)
        }.array()
        assertThrows(IllegalArgumentException::class.java) { WireMap.decode(wire) }
        assertThrows(IllegalArgumentException::class.java) {
            WireMap.encode(mapOf("1invalid" to WireValue.Text("value")))
        }

        val invalidBoolean = ByteBuffer.allocate(10).order(ByteOrder.LITTLE_ENDIAN).apply {
            putShort(1.toShort())
            putShort(4.toShort())
            put("flag".toByteArray())
            put(4.toByte())
            put(2.toByte())
        }.array()
        assertThrows(IllegalStateException::class.java) { WireMap.decode(invalidBoolean) }

        val duplicate = ByteBuffer.allocate(16).order(ByteOrder.LITTLE_ENDIAN).apply {
            putShort(2.toShort())
            repeat(2) { index ->
                putShort(3.toShort())
                put("key".toByteArray())
                put(4.toByte())
                put(index.toByte())
            }
        }.array()
        assertThrows(IllegalArgumentException::class.java) { WireMap.decode(duplicate) }
    }

    @Test
    fun wireProtocolsRejectNonFiniteDecimals() {
        assertThrows(ProtocolException::class.java) {
            BatchDecoder.decode(decimalBatch(Double.NaN))
        }
        assertThrows(IllegalArgumentException::class.java) {
            WireMap.encode(mapOf("value" to WireValue.Decimal(Double.POSITIVE_INFINITY)))
        }

        val wire = ByteBuffer.allocate(18).order(ByteOrder.LITTLE_ENDIAN).apply {
            putShort(1.toShort())
            putShort(5.toShort())
            put("value".toByteArray())
            put(3.toByte())
            putDouble(Double.NEGATIVE_INFINITY)
        }.array()
        assertThrows(IllegalArgumentException::class.java) { WireMap.decode(wire) }
    }

    @Test
    fun wireMapEncodingIsCanonicalAcrossInsertionOrders() {
        val expected = "04000500616c706861010300000050616d0700656e61626c65640401" +
            "0500726174696f03000000000000f83f04007a657461022a00000000000000"
        val first = linkedMapOf(
            "zeta" to WireValue.Integer(42),
            "ratio" to WireValue.Decimal(1.5),
            "enabled" to WireValue.Flag(true),
            "alpha" to WireValue.Text("Pam"),
        )
        val second = linkedMapOf(
            "alpha" to WireValue.Text("Pam"),
            "enabled" to WireValue.Flag(true),
            "ratio" to WireValue.Decimal(1.5),
            "zeta" to WireValue.Integer(42),
        )
        assertEquals(expected, WireMap.encode(first).hex())
        assertEquals(WireMap.encode(first).toList(), WireMap.encode(second).toList())
    }

    @Test
    fun wireMapsEnforceTheExactTotalPayloadBoundary() {
        val boundary = "x".repeat(1024 * 1024 - 10)
        assertEquals(1024 * 1024, WireMap.encode(mapOf("a" to WireValue.Text(boundary))).size)
        assertThrows(IllegalArgumentException::class.java) {
            WireMap.encode(mapOf("a" to WireValue.Text(boundary + "x")))
        }

        val oversized = ByteBuffer.allocate(1024 * 1024 + 1).order(ByteOrder.LITTLE_ENDIAN).apply {
            putShort(1.toShort())
            putShort(1.toShort())
            put('a'.code.toByte())
            put(1.toByte())
            putInt(boundary.length + 1)
            put(boundary.toByteArray())
            put('x'.code.toByte())
        }.array()
        assertThrows(IllegalArgumentException::class.java) { WireMap.decode(oversized) }
    }

    @Test
    fun packedCollectionsRejectExcessiveCardinalityBeforeAllocation() {
        val list = ByteBuffer.allocate(4).order(ByteOrder.LITTLE_ENDIAN).apply {
            putInt(100_001)
            flip()
        }
        assertThrows(IllegalArgumentException::class.java) { PackedStringList.decode(list) }

        val sections = ByteBuffer.allocate(4).order(ByteOrder.LITTLE_ENDIAN).apply {
            putInt(10_001)
            flip()
        }
        assertThrows(IllegalArgumentException::class.java) { PackedSectionList.decode(sections) }

        val aggregate = ByteBuffer.allocate(12).order(ByteOrder.LITTLE_ENDIAN).apply {
            putInt(1)
            putInt(0)
            putInt(100_000)
            flip()
        }
        assertThrows(IllegalArgumentException::class.java) { PackedSectionList.decode(aggregate) }
    }

    private fun layoutBatch(x: Float, y: Float, width: Float, height: Float): ByteBuffer =
        ByteBuffer.allocate(35).order(ByteOrder.LITTLE_ENDIAN).apply {
            put("PNB1".toByteArray())
            putShort(1.toShort())
            putInt(1)
            put(5.toByte())
            putLong(2L)
            putFloat(x)
            putFloat(y)
            putFloat(width)
            putFloat(height)
            flip()
        }

    private fun textBatch(length: Int): ByteBuffer =
        textBatch(ByteArray(length) { 'a'.code.toByte() })

    private fun textBatch(payload: ByteArray): ByteBuffer =
        batch(propertyCount = 1, payloadBytes = payload.size).apply {
            putShort(PropKey.TEXT.value.toShort())
            put(1.toByte())
            putInt(payload.size)
            put(payload)
            flip()
        }

    private fun propertyBatch(count: Int): ByteBuffer =
        batch(propertyCount = count, payloadBytes = count * 4).apply {
            repeat(count) { index ->
                putShort((index + 1).toShort())
                put(4.toByte())
                put(1.toByte())
            }
            flip()
        }

    private fun decimalBatch(value: Double): ByteBuffer =
        batch(propertyCount = 1, payloadBytes = 11).apply {
            putShort(PropKey.WIDTH.value.toShort())
            put(3.toByte())
            putDouble(value)
            flip()
        }

    private fun batch(propertyCount: Int, payloadBytes: Int): ByteBuffer =
        ByteBuffer.allocate(48 + payloadBytes)
            .order(ByteOrder.LITTLE_ENDIAN)
            .apply {
                put("PNB1".toByteArray())
                putShort(1.toShort())
                putInt(1)
                put(1.toByte())
                putLong(1L)
                putLong(0L)
                putInt(0)
                put(NodeKind.SCREEN.value.toByte())
                putShort(propertyCount.toShort())
            }

    private fun String.hexBytes(): ByteArray =
        chunked(2)
            .map { byte -> byte.toInt(16).toByte() }
            .toByteArray()

    private fun ByteArray.hex(): String =
        joinToString("") { byte -> "%02x".format(byte.toInt() and 0xff) }
}
