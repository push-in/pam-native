package dev.pam.nativeapp.render

import android.os.Build
import android.os.ParcelFileDescriptor
import android.util.Log
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Test
import org.junit.runner.RunWith

/**
 * TEMPORARY probe for board #1027 (draft PR only, never merged): repeats the
 * three API 36 keyboard tests so one CI job samples each several times.
 * A failing case carries its IME logcat in the message: the CI flaky retry
 * replaces the per-test logcat files of the failed attempt.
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
        val resets = mutableListOf<String>()
        repeat(REPEATS) { rep ->
            for ((name, run) in cases) {
                Log.i(TAG, "start $name rep=${rep + 1}")
                val since = System.currentTimeMillis()
                val error = runCatching(run).exceptionOrNull()
                Log.i(TAG, "end $name rep=${rep + 1} ${error?.let { "FAILED $it" } ?: "ok"}")
                if (error != null) failures += "$name rep=${rep + 1}: $error\nwindow: ${PamImeRequester.windowImeDump()}\n${imeLogcat(since)}"
                val autoFocus = imeLogcat(since).lines().filter { it.contains("PamAutoFocus") }
                if (autoFocus.any { it.contains("resetting the insets request") }) {
                    resets += "$name rep=${rep + 1} ${if (error == null) "ok" else "FAILED"}:\n" +
                        autoFocus.takeLast(RESET_LINES).joinToString("\n")
                }
            }
        }
        assertTrue("${failures.size} of ${REPEATS * cases.size}:\n${failures.joinToString("\n")}", failures.isEmpty())
        // Probe only: surface the reset path of the fix in the Gradle output even when every case passed.
        assertTrue("PROBE INFO: 0 failures, reset fired ${resets.size}x:\n${resets.joinToString("\n")}", resets.isEmpty())
    }

    /** The IME-related logcat lines since [sinceMs], last [MAX_LINES] only. */
    private fun imeLogcat(sinceMs: Long): String = runCatching {
        val since = "%d.%03d".format(sinceMs / 1000, sinceMs % 1000)
        val dump = InstrumentationRegistry.getInstrumentation().uiAutomation
            .executeShellCommand("logcat -d -v threadtime -T $since")
            .use { ParcelFileDescriptor.AutoCloseInputStream(it).bufferedReader().readText() }
        dump.lineSequence().filter { IME_LINES.containsMatchIn(it) }.toList()
            .takeLast(MAX_LINES).joinToString("\n", prefix = "--- logcat since $since\n")
    }.getOrElse { "logcat failed: $it" }

    private companion object {
        const val TAG = "PamImeProbe"
        const val REPEATS = 15
        const val MAX_LINES = 150
        const val RESET_LINES = 12
        val IME_LINES = Regex(
            "PamAutoFocus|PamImeProbe|ImeTracker|InputMethodManager|InputMethodService|" +
                "InsetsController|ImeInsetsSource|InsetsSourceConsumer|ImeFocusController|" +
                "WindowManager.*(?i:ime)|DialogFragment|Pam(Sheet|Modal)",
        )
    }
}
