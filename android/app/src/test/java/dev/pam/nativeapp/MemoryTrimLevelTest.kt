package dev.pam.nativeapp

import android.content.ComponentCallbacks2
import dev.pam.nativeapp.PamActivity.Companion.MEMORY_PRESSURE_CRITICAL
import dev.pam.nativeapp.PamActivity.Companion.MEMORY_PRESSURE_MODERATE
import dev.pam.nativeapp.PamActivity.Companion.memoryPressureForTrimLevel
import dev.pam.nativeapp.PamActivity.Companion.trimLevelCachesProcess
import dev.pam.nativeapp.PamActivity.Companion.trimLevelHidesUi
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

@Suppress("DEPRECATION")
class MemoryTrimLevelTest {
    @Test
    fun goingToBackgroundIsNotCriticalPressure() {
        for (level in listOf(
            ComponentCallbacks2.TRIM_MEMORY_UI_HIDDEN,
            ComponentCallbacks2.TRIM_MEMORY_BACKGROUND,
            ComponentCallbacks2.TRIM_MEMORY_MODERATE,
        )) {
            assertEquals("level $level", MEMORY_PRESSURE_MODERATE, memoryPressureForTrimLevel(level))
        }
    }

    @Test
    fun runningLevelsBelowCriticalOnlyHalveTheCaches() {
        assertEquals(MEMORY_PRESSURE_MODERATE, memoryPressureForTrimLevel(ComponentCallbacks2.TRIM_MEMORY_RUNNING_MODERATE))
        assertEquals(MEMORY_PRESSURE_MODERATE, memoryPressureForTrimLevel(ComponentCallbacks2.TRIM_MEMORY_RUNNING_LOW))
    }

    @Test
    fun runningCriticalAndCompleteEmptyTheCaches() {
        assertEquals(MEMORY_PRESSURE_CRITICAL, memoryPressureForTrimLevel(ComponentCallbacks2.TRIM_MEMORY_RUNNING_CRITICAL))
        assertEquals(MEMORY_PRESSURE_CRITICAL, memoryPressureForTrimLevel(ComponentCallbacks2.TRIM_MEMORY_COMPLETE))
    }

    @Test
    fun onlyHiddenLevelsReleaseOffscreenContent() {
        for (level in listOf(
            ComponentCallbacks2.TRIM_MEMORY_UI_HIDDEN,
            ComponentCallbacks2.TRIM_MEMORY_BACKGROUND,
            ComponentCallbacks2.TRIM_MEMORY_MODERATE,
            ComponentCallbacks2.TRIM_MEMORY_COMPLETE,
        )) {
            assertTrue("level $level", trimLevelHidesUi(level))
        }
        for (level in listOf(
            ComponentCallbacks2.TRIM_MEMORY_RUNNING_MODERATE,
            ComponentCallbacks2.TRIM_MEMORY_RUNNING_LOW,
            ComponentCallbacks2.TRIM_MEMORY_RUNNING_CRITICAL,
        )) {
            assertFalse("level $level", trimLevelHidesUi(level))
        }
    }

    @Test
    fun onlyACachedProcessDropsDecodedPhotos() {
        for (level in listOf(
            ComponentCallbacks2.TRIM_MEMORY_BACKGROUND,
            ComponentCallbacks2.TRIM_MEMORY_MODERATE,
            ComponentCallbacks2.TRIM_MEMORY_COMPLETE,
        )) {
            assertTrue("level $level", trimLevelCachesProcess(level))
        }
        for (level in listOf(
            ComponentCallbacks2.TRIM_MEMORY_RUNNING_MODERATE,
            ComponentCallbacks2.TRIM_MEMORY_RUNNING_LOW,
            ComponentCallbacks2.TRIM_MEMORY_RUNNING_CRITICAL,
            ComponentCallbacks2.TRIM_MEMORY_UI_HIDDEN,
        )) {
            assertFalse("level $level", trimLevelCachesProcess(level))
        }
    }
}
