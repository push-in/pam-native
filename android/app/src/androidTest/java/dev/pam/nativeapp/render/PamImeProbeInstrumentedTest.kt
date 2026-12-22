package dev.pam.nativeapp.render

import android.os.Build
import android.util.Log
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Test
import org.junit.runner.RunWith

/**
 * TEMPORARY probe for board #1027 (draft PR only, never merged): repeats the
 * three API 36 keyboard tests so one CI job samples each several times.
 */
@RunWith(AndroidJUnit4::class)
class PamImeProbeInstrumentedTest {
    @Test
    fun repeatTheApi36KeyboardTests() {
        assumeTrue(Build.VERSION.SDK_INT >= 36)
        val cases = listOf<Pair<String, () -> Unit>>(
            "sheet#remounted" to { PamSheetKeyboardInstrumentedTest().remountedAutoFocusInputOpensTheKeyboardOnEveryOpen() },
            "dismiss#explicitBack" to { PamKeyboardDismissInstrumentedTest().explicitBackKeepsImeClosedWithRetainedHeightAvoidingInput() },
            "translated#tapAndHold" to {
                PamTranslatedPressableInstrumentedTest().tapAndHoldOnAPannedPressableEachYieldOneCallbackAndReleaseThePress()
            },
        )
        val failures = mutableListOf<String>()
        repeat(REPEATS) { rep ->
            for ((name, run) in cases) {
                Log.i(TAG, "start $name rep=${rep + 1}")
                val error = runCatching(run).exceptionOrNull()
                Log.i(TAG, "end $name rep=${rep + 1} ${error?.let { "FAILED $it" } ?: "ok"}")
                if (error != null) failures += "$name rep=${rep + 1}: $error"
            }
        }
        assertTrue("${failures.size} of ${REPEATS * cases.size}:\n${failures.joinToString("\n")}", failures.isEmpty())
    }

    private companion object {
        const val TAG = "PamImeProbe"
        const val REPEATS = 6
    }
}
