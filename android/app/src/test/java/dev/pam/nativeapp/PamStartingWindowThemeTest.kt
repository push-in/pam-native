package dev.pam.nativeapp

import dev.pam.nativeapp.PamAppearance.MODE_DARK
import dev.pam.nativeapp.PamAppearance.MODE_LIGHT
import dev.pam.nativeapp.PamAppearance.MODE_SYSTEM
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class PamStartingWindowThemeTest {
    @Test
    fun onlyADarkDefaultLeavesTheManifestThemeWhenTheUserPicksAnotherMode() {
        val modes = listOf(MODE_SYSTEM, MODE_LIGHT, MODE_DARK)
        val follows = modes.associateWith { configured ->
            modes.filter { mode -> PamAppearance.startingWindowFollowsMode(configured, mode) }
        }
        // System and Light defaults keep the DayNight manifest theme, which
        // already follows the per-app night mode.
        assertEquals(emptyList<Int>(), follows[MODE_SYSTEM])
        assertEquals(emptyList<Int>(), follows[MODE_LIGHT])
        // A dark default is dark in every configuration until the user picks
        // Light or System.
        assertEquals(listOf(MODE_SYSTEM, MODE_LIGHT), follows[MODE_DARK])
    }

    @Test
    fun anUnknownStoredValueWritesTheOverrideOnceForADarkDefault() {
        // After `pm clear` the system may still hold a Theme.PamNative override
        // set before the clear; the first launch resets it to the manifest.
        assertTrue(PamAppearance.startingWindowThemeNeedsCall(null, false, MODE_DARK))
        assertTrue(PamAppearance.startingWindowThemeNeedsCall(null, true, MODE_DARK))
        // Other defaults never set an override: no binder call on first launch.
        assertFalse(PamAppearance.startingWindowThemeNeedsCall(null, false, MODE_SYSTEM))
        assertFalse(PamAppearance.startingWindowThemeNeedsCall(null, false, MODE_LIGHT))
    }

    @Test
    fun aKnownStoredValueWritesOnlyAChange() {
        for (configured in listOf(MODE_SYSTEM, MODE_LIGHT, MODE_DARK)) {
            assertFalse(PamAppearance.startingWindowThemeNeedsCall(true, true, configured))
            assertFalse(PamAppearance.startingWindowThemeNeedsCall(false, false, configured))
            assertTrue(PamAppearance.startingWindowThemeNeedsCall(true, false, configured))
            assertTrue(PamAppearance.startingWindowThemeNeedsCall(false, true, configured))
        }
    }
}
