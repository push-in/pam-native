package dev.pam.nativeapp

import android.widget.FrameLayout
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.render.PamRenderer
import org.json.JSONObject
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
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val context = instrumentation.targetContext
        val directory = File(context.cacheDir, "pam-opcache-test").apply {
            deleteRecursively()
            mkdirs()
        }
        val entry = File(directory, "entry.php").apply { writeText(ENTRY) }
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
            val status = JSONObject(report.removePrefix(PREFIX))
            assertTrue("opcache_get_status() is not an array: $report", status.getBoolean("status"))
            assertTrue("OPcache is off: $report", status.getBoolean("enabled"))
            assertTrue("the entry script is not cached: $report", status.getBoolean("cached"))
            assertFalse("the OPcache JIT is on: $report", status.getBoolean("jit"))
            val fileCache = File(context.filesDir, "pam/state/opcache")
            assertTrue(
                "entry.php is not in the file cache under $fileCache: ${fileCache.walkTopDown().toList()}",
                fileCache.walkTopDown().any { it.isFile && it.name == "entry.php.bin" },
            )
        } finally {
            instrumentation.runOnMainSync { runCatching { runtime.close() } }
            directory.deleteRecursively()
        }
    }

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
    }
}
