package dev.pam.nativeapp

import java.io.File
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * Release builds log only the error class, phase and fingerprint of an
 * uncaught error: its message may carry a token or a URL with its query
 * string, and logcat ends up in bug reports and crash SDKs (board #111).
 */
class RuntimeErrorReportLogTest {
    private val secret = "access_token=SECRET"

    private fun payload(): String = "PAMERR1\n" + JSONObject()
        .put("version", 2)
        .put("type", "Pam\\Native\\Http\\HttpError")
        .put("message", "HTTP 401 from GET https://api.example.test/me?$secret.")
        .put("file", "/data/user/0/app/files/pam/releases/r1/src/Login.php")
        .put("line", 12)
        .put("phase", "event")
        .put("fatal", false)
        .put("frames", org.json.JSONArray().put(JSONObject().put("file", "/x/src/Login.php").put("line", 12).put("call", "Login->submit('$secret')").put("kind", "app")))
        .put("snippet", JSONObject().put("file", "src/Login.php").put("line", 12).put("start", 12).put("lines", org.json.JSONArray().put("\$token = '$secret';")))
        .put("fingerprint", "fp-401")
        .toString()

    @Test
    fun releaseLogLineCarriesOnlyTheClassPhaseAndFingerprint() {
        val report = RuntimeErrorReport.parse(payload())
        val line = report.logText(debugBuild = false)
        assertEquals("Pam\\Native\\Http\\HttpError (Event handler error) fingerprint=fp-401", line)
        assertFalse(line.contains("SECRET"))
    }

    @Test
    fun releaseLogLineOfANativeReportLeavesTheTextOut() {
        val report = RuntimeErrorReport.parse("Pam Native rejected an invalid render frame. $secret")
        val line = report.logText(debugBuild = false)
        assertTrue(line.startsWith("NativeRuntimeError (Native runtime error, fatal) fingerprint=native:"))
        assertFalse(line.contains("SECRET"))
    }

    /** The bridge reports PHP fatal errors without a fingerprint: the fallback is a hash, never the text. */
    @Test
    fun releaseLogLineOfAReportWithoutAFingerprintLeavesTheMessageOut() {
        val report = RuntimeErrorReport.parse(
            "PAMERR1\n" + JSONObject()
                .put("type", "PHP Fatal error")
                .put("message", "Uncaught RuntimeException: $secret")
                .put("file", "src/Login.php")
                .put("line", 12)
                .put("phase", "terminated")
                .put("fatal", true)
                .put("frames", org.json.JSONArray()),
        )
        assertEquals("PHP Fatal error (Uncaught error, fatal) fingerprint=-21727882", report.logText(debugBuild = false))
    }

    @Test
    fun debugLogLineKeepsTheWholeReportUpTo4000Characters() {
        val report = RuntimeErrorReport.parse(payload())
        assertEquals(report.copyText(), report.logText(debugBuild = true))
        assertTrue(report.logText(debugBuild = true).contains("SECRET"))
        val long = RuntimeErrorReport.native("x".repeat(9_000))
        assertEquals(4_000, long.logText(debugBuild = true).length)
    }

    @Test
    fun hostAndBridgeLogTheReportThroughTheReleaseGate() {
        val activity = File("src/main/java/dev/pam/nativeapp/PamActivity.kt").readText()
        assertTrue(activity.contains("Log.e(ERROR_TAG, report.logText(BuildConfig.DEBUG))"))
        assertFalse(
            "no report text reaches logcat outside logText()",
            Regex("""Log\.[ewivd]\([^\n]*copyText\(\)""").containsMatchIn(activity),
        )
        val bridge = File("src/main/cpp/pam_android_bridge.cpp").readText()
        val reportError = bridge.substringAfter("void report_error(RuntimeState* state, const std::string& message) {")
            .substringBefore("AttachedEnvironment attached")
        assertTrue(
            "report_error() logs the raw payload only in debug builds",
            Regex("""#ifndef NDEBUG\s+log_error\(message\);\s+#endif""").containsMatchIn(reportError),
        )
    }
}
