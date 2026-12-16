package dev.pam.nativeapp

import dev.pam.nativeapp.PamAppearance.MODE_DARK
import dev.pam.nativeapp.PamAppearance.MODE_LIGHT
import dev.pam.nativeapp.PamAppearance.MODE_SYSTEM
import org.junit.Assert.assertEquals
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
}
