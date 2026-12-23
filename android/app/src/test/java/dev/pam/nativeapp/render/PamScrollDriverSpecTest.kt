package dev.pam.nativeapp.render

import java.util.Base64
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class PamScrollDriverSpecTest {
    /** The renderer's decoder is API-level aware (android.util below 26); the JVM has java.util's. */
    private fun parse(text: String) = PamScrollDriverSpec.parse(text) { Base64.getDecoder().decode(it) }

    /** `ScrollDriver::of('feed')` with an opacity fade and a lift, exactly as PHP encodes it. */
    private val php = "feed|y\n" +
        "1|UE5XMQMAAQAIBAAAAAAAAAAAAAAAAAAAXkAAAAAAAADwPwAAAAAAAAAABwIAAAAAAAAAAAAAAAAAAPA/\n" +
        "3|UE5XMQMAAQAIBAAAAAAAAAAAAAAAAAAAXkAAAAAAAAAAAAAAAAAAAETABwIAAAAAAABEwAAAAAAAAAAA"

    @Test
    fun decodesThePhpWireValue() {
        val parsed = parse(php)
        assertNotNull(parsed)
        val spec = parsed!!

        assertEquals("feed", spec.source)
        assertTrue(spec.vertical)
        assertEquals(listOf(PamWorkletTarget.OPACITY, PamWorkletTarget.TRANSLATION_Y), spec.tracks.map { it.first })
        val (fade, lift) = spec.tracks.map { it.second }
        assertEquals(1.0, fade.evaluate(0.0)!!, 1e-9)
        assertEquals(0.5, fade.evaluate(60.0)!!, 1e-9)
        assertEquals(0.0, fade.evaluate(500.0)!!, 1e-9)
        assertEquals(-20.0, lift.evaluate(60.0)!!, 1e-9)
        assertEquals(-40.0, lift.evaluate(500.0)!!, 1e-9)
        assertEquals(0.0, lift.evaluate(-30.0)!!, 1e-9)
    }

    @Test
    fun readsTheHorizontalAxis() {
        val spec = parse(php.replaceFirst("feed|y", "pager.1:a-b_c|x"))
        assertEquals("pager.1:a-b_c", spec?.source)
        assertFalse(spec!!.vertical)
    }

    @Test
    fun refusesMalformedValues() {
        val track = php.lines()[1]
        val program = track.substringAfter('|')
        listOf(
            "",
            "feed|y",
            "feed|z\n$track",
            "|y\n$track",
            "fe ed|y\n$track",
            "${"r".repeat(65)}|y\n$track",
            "feed|y\n$track\n$track",
            "feed|y\n9|$program",
            "feed|y\n1|not base64!",
            "feed|y\n1|${Base64.getEncoder().encodeToString("PNW1".toByteArray())}",
            "feed|y\n1|$program|extra",
            "feed|y\n" + (1..6).joinToString("\n") { "$it|$program" },
        ).forEach { assertNull(it, parse(it)) }
    }

    @Test
    fun acceptsEveryTargetOnce() {
        val program = php.lines()[1].substringAfter('|')
        val spec = parse("feed|y\n" + (1..5).joinToString("\n") { "$it|$program" })
        assertEquals(PamWorkletTarget.entries.toList(), spec?.tracks?.map { it.first })
    }
}
