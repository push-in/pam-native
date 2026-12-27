package dev.pam.nativeapp.render

import android.content.Intent
import android.util.Log
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.PamTestActivity
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

/**
 * The keyboard tests explain a timeout with [PamImeRequester.timeoutDiagnostics];
 * if the logcat part silently came back empty or "logcat failed", the next
 * API 36 timeout would again say nothing about the IME (board #1027).
 */
@RunWith(AndroidJUnit4::class)
class PamImeRequesterInstrumentedTest {
    @Test
    fun timeoutDiagnosticsCarryTheRecentImeLogcat() {
        val marker = "diagnostics-marker-${System.nanoTime()}"
        Log.i("PamAutoFocus", marker)
        Log.i("PamUnrelated", "$marker-unrelated")
        val report = PamImeRequester.timeoutDiagnostics(logcatWindowMs = 10_000)
        assertTrue(report, report.contains("input_method: "))
        assertTrue(report, report.contains("window: "))
        assertFalse(report, report.contains("dumpsys failed"))
        assertFalse(report, report.contains("logcat failed"))
        assertTrue("the IME logcat keeps the PamAutoFocus line: $report", report.contains(marker))
        assertFalse("only IME lines: $report", report.contains("$marker-unrelated"))
    }

    /**
     * The window part names the focused window and the app's own windows:
     * without them a timeout cannot tell whether a leftover window of the
     * previous case held the IME (board #1027).
     */
    @Test
    fun windowImeDumpNamesTheFocusAndTheAppWindows() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val app = instrumentation.targetContext.packageName
        val activity = instrumentation.startActivitySync(
            Intent(instrumentation.targetContext, PamTestActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        )
        try {
            instrumentation.waitForIdleSync()
            val dump = PamImeRequester.windowImeDump()
            assertTrue("focus line: $dump", dump.contains("mCurrentFocus"))
            assertTrue("an app window header: $dump", Regex("Window #\\d+ Window\\{[^}]*$app").containsMatchIn(dump))
            assertTrue("its visibility: $dump", dump.contains("mViewVisibility"))
            assertTrue("its type: $dump", dump.contains("mAttrs=") && dump.contains(" ty="))
        } finally {
            instrumentation.runOnMainSync { activity.finish() }
        }
    }
}
