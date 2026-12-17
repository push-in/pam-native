package dev.pam.nativeapp

import android.widget.FrameLayout
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.render.PamRenderer
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import java.io.File
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit

/**
 * The PHP runtime is built without the OPcache JIT (the host never runs it),
 * but OPcache itself stays the bytecode cache of every app: the app's scripts
 * are cached in memory and written to the file cache under the state
 * directory, which is what lets a cold start skip recompiling the framework.
 */
@RunWith(AndroidJUnit4::class)
class PamRuntimeOpcacheInstrumentedTest {
    @Test
    fun opcacheCachesTheAppScriptsWithoutAJit() {
        val context = InstrumentationRegistry.getInstrumentation().targetContext
        runEntry("pam-opcache-test", ENTRY) { status ->
            assertTrue("opcache_get_status() is not an array: $report", status.getBoolean("status"))
            assertTrue("OPcache is off: $report", status.getBoolean("enabled"))
            assertTrue("the entry script is not cached: $report", status.getBoolean("cached"))
            assertFalse("the OPcache JIT is on: $report", status.getBoolean("jit"))
            val fileCache = File(context.filesDir, "pam/state/opcache")
            assertTrue(
                "entry.php is not in the file cache under $fileCache: ${fileCache.walkTopDown().toList()}",
                fileCache.walkTopDown().any { it.isFile && it.name == "entry.php.bin" },
            )
        }
    }

    /**
     * OPcache's optimizer folds a literal function_exists() or is_callable()
     * call in global code by reading the module of the function it finds.
     * The bridge registered its functions without a module, so an entry
     * script that checked for one crashed the worker (SIGSEGV) while OPcache
     * compiled it, before any of it ran.
     */
    @Test
    fun globalCodeCanCheckForTheBridgeFunctions() {
        runEntry("pam-opcache-function-exists-test", FUNCTION_CHECKS) { checks ->
            for (name in listOf("pam_native_error", "pam_native_commit", "pam_native_trace_begin")) {
                assertTrue("function_exists('$name') is not true: $report", checks.getBoolean("exists:$name"))
                assertTrue("is_callable('$name') is not true: $report", checks.getBoolean("callable:$name"))
            }
            assertFalse("a function the bridge does not have exists: $report", checks.getBoolean("exists:missing"))
            // Registered like PHP registers a SAPI's functions (native/pam_php.c in the PAM runtime).
            assertEquals("the bridge functions' extension: $report", "standard", checks.getString("extension"))
        }
    }

    private fun runEntry(directoryName: String, source: String, check: Report.(JSONObject) -> Unit) {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val context = instrumentation.targetContext
        val directory = File(context.cacheDir, directoryName).apply {
            deleteRecursively()
            mkdirs()
        }
        val entry = File(directory, "entry.php").apply { writeText(source) }
        val reports = mutableListOf<String>()
        val reported = CountDownLatch(1)
        lateinit var runtime: PamRuntime
        instrumentation.runOnMainSync {
            runtime = PamRuntime(
                context,
                PamRenderer(context, FrameLayout(context)) { _, _, _ -> },
                { message ->
                    synchronized(reports) { reports += message }
                    if (message.startsWith(PREFIX)) reported.countDown()
                },
                installModules = false,
            ).also { it.installModules() }
            runtime.start(entry, widthDp = 360f, heightDp = 640f, textScale = 1f, darkAppearance = false)
        }
        try {
            assertTrue("PHP never reported: $reports", reported.await(30, TimeUnit.SECONDS))
            val report = synchronized(reports) { reports.first { it.startsWith(PREFIX) } }
            Report(report).check(JSONObject(report.removePrefix(PREFIX)))
        } finally {
            instrumentation.runOnMainSync { runCatching { runtime.close() } }
            directory.deleteRecursively()
        }
    }

    private class Report(val report: String)

    private companion object {
        const val PREFIX = "PAM_OPCACHE "

        val ENTRY: String = """
            <?php
            namespace Pam\Native\Internal {
                final class Runtime {
                    public static function shutdown(): void {}
                }
            }
            namespace {
                §status = opcache_get_status(false);
                pam_native_error('PAM_OPCACHE '.json_encode([
                    'status' => is_array(§status),
                    'enabled' => is_array(§status) && §status['opcache_enabled'] === true,
                    'cached' => opcache_is_script_cached(__FILE__),
                    // A runtime with the JIT compiled in reports it under
                    // 'jit'; the host keeps it off either way.
                    'jit' => is_array(§status) && (§status['jit']['on'] ?? false) === true,
                ]));
            }
        """.trimIndent().replace('§', '$')

        // Global code, literal names: the calls OPcache's optimizer folds.
        val FUNCTION_CHECKS: String = """
            <?php
            namespace Pam\Native\Internal {
                final class Runtime {
                    public static function shutdown(): void {}
                }
            }
            namespace {
                pam_native_error('PAM_OPCACHE '.json_encode([
                    'exists:pam_native_error' => function_exists('pam_native_error'),
                    'callable:pam_native_error' => is_callable('pam_native_error'),
                    'exists:pam_native_commit' => function_exists('pam_native_commit'),
                    'callable:pam_native_commit' => is_callable('pam_native_commit'),
                    'exists:pam_native_trace_begin' => function_exists('pam_native_trace_begin'),
                    'callable:pam_native_trace_begin' => is_callable('pam_native_trace_begin'),
                    'exists:missing' => function_exists('pam_native_missing_function'),
                    'extension' => (new ReflectionFunction('pam_native_error'))->getExtensionName(),
                ]));
            }
        """.trimIndent()
    }
}
