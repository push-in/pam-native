package dev.pam.nativeapp.render

import android.util.Log
import androidx.test.ext.junit.runners.AndroidJUnit4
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
        assertFalse(report, report.contains("logcat failed"))
        assertTrue("the IME logcat keeps the PamAutoFocus line: $report", report.contains(marker))
        assertFalse("only IME lines: $report", report.contains("$marker-unrelated"))
    }
}
