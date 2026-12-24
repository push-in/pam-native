package dev.pam.nativeapp.render

import android.os.Build
import android.os.ParcelFileDescriptor
import android.os.SystemClock
import android.view.WindowInsets
import android.view.inputmethod.InputMethodManager
import android.widget.EditText
import androidx.test.platform.app.InstrumentationRegistry

/**
 * Shows the real IME for [input] from a polling loop and explains why when
 * it never shows.
 *
 * A cold or restarting IME on a loaded CI emulator drops show requests, so
 * an unanswered request is made again every [askEveryMs]. A request only
 * reaches the IME while the input's window has focus: a System UI dialog or
 * shade that takes it (a starved runner) is closed before asking again.
 * When the IME still never shows, [diagnostics] and [inputMethodDump] say
 * whether the window lost focus, the input was not the served view or the
 * IME did not answer, and [windowImeDump] which window holds the IME.
 */
internal class PamImeRequester(
    private val input: EditText,
    private val askEveryMs: Long = 3_000,
) {
    private val imm = input.context.getSystemService(InputMethodManager::class.java)
    private var askedAt = 0L

    var asks = 0
        private set

    /** Requests made while the window had no focus (each one closed the system dialogs first). */
    var unfocusedAsks = 0
        private set

    /** Main thread: asks for the IME now. */
    fun ask() {
        asks++
        askedAt = SystemClock.uptimeMillis()
        if (!input.hasWindowFocus()) {
            unfocusedAsks++
            closeSystemDialogs()
        }
        input.requestFocus()
        imm.showSoftInput(input, InputMethodManager.SHOW_IMPLICIT)
        if (Build.VERSION.SDK_INT >= 30) input.windowInsetsController?.show(WindowInsets.Type.ime())
    }

    /** Main thread, from a polling loop: asks again when the IME has not [shown] for [askEveryMs]. */
    fun askAgainUnless(shown: Boolean) {
        if (shown || SystemClock.uptimeMillis() - askedAt < askEveryMs) return
        ask()
    }

    /** Main thread: the input side of the IME connection, for a failure message. */
    fun diagnostics(): String =
        "asks=$asks unfocusedAsks=$unfocusedAsks windowFocus=${input.hasWindowFocus()} " +
            "inputFocused=${input.isFocused} servedInput=${imm.isActive(input)} acceptingText=${imm.isAcceptingText}"

    private fun closeSystemDialogs() {
        // Off the main thread: the shell answers through a pipe.
        Thread { shell("am broadcast -a android.intent.action.CLOSE_SYSTEM_DIALOGS") }
            .apply { isDaemon = true }
            .start()
    }

    companion object {
        private val DUMP_KEYS = Regex(
            "mCurMethodId|mCurId|mCurFocusedWindow|mCurClient|mInputShown|mImeWindowVis|" +
                "mShowRequested|mIsInteractive|mSystemReady|mBoundToMethod|mHaveConnection|" +
                "isShowRequested|mCurrentDisplay|InputMethodManagerService|ImeTracker",
        )

        /**
         * Instrumentation thread: the lines of `dumpsys input_method` that
         * tell whether the IME is bound, which window it serves and whether
         * a show was requested or refused (bounded for a failure message).
         */
        fun inputMethodDump(maxLines: Int = 40): String = runCatching {
            shell("dumpsys input_method").lineSequence()
                .map(String::trim)
                .filter { DUMP_KEYS.containsMatchIn(it) }
                .distinct()
                .take(maxLines)
                .joinToString(" | ")
        }.getOrElse { "dumpsys failed: $it" }

        /**
         * Instrumentation thread: what a timed-out keyboard wait reports, the
         * [inputMethodDump] and the IME logcat of the last [logcatWindowMs].
         * The logcat goes in the failure message because the CI flaky retry
         * replaces the per-test logcat files of the failed attempt (#1027).
         */
        fun timeoutDiagnostics(logcatWindowMs: Long = 30_000): String =
            "input_method: ${inputMethodDump()}\nwindow: ${windowImeDump()}\n" +
                imeLogcat(System.currentTimeMillis() - logcatWindowMs)

        /**
         * Instrumentation thread: which windows the window manager gives the
         * IME to (layering, input and control targets, focus) and the app's
         * own windows with their visibility and exit state. `dumpsys
         * input_method` can say the IME is shown for our client while the
         * focused window gets no IME inset: a dialog of the previous case
         * still being removed may hold the control target (#1027). Each app
         * window keeps its own state lines: a Dialog over the activity often
         * has the very same `mViewVisibility`/`isOnScreen` text, and `mAttrs`
         * (type, `ALT_FOCUSABLE_IM`/`NOT_FOCUSABLE` flags) tells which window
         * the IME can sit over.
         */
        fun windowImeDump(maxLines: Int = 60): String = runCatching {
            val app = InstrumentationRegistry.getInstrumentation().targetContext.packageName
            val lines = mutableListOf<String>()
            var inAppWindow = false
            // -a (dumpAll): without it, WindowState.dump omits mViewVisibility on API 26 and 36.
            for (raw in shell("dumpsys window -a").lineSequence()) {
                val line = raw.trim()
                when {
                    WINDOW_HEADER.containsMatchIn(line) -> {
                        inAppWindow = line.contains(app)
                        if (inAppWindow) lines += line
                    }
                    raw.isNotBlank() && !raw.startsWith("    ") -> {
                        inAppWindow = false
                        if (WINDOW_TARGET_KEYS.containsMatchIn(line)) lines += line
                    }
                    inAppWindow && WINDOW_STATE_KEYS.containsMatchIn(line) -> lines += "  $line"
                    WINDOW_TARGET_KEYS.containsMatchIn(line) -> lines += line
                }
            }
            // Dedupe only the global target lines: window state lines repeat per window.
            val seen = mutableSetOf<String>()
            lines.filter { it.startsWith("  ") || seen.add(it) }.take(maxLines).joinToString(" | ")
        }.getOrElse { "dumpsys failed: $it" }

        private val WINDOW_HEADER = Regex("^Window #\\d+ Window\\{")
        private val WINDOW_TARGET_KEYS = Regex(
            "imeLayeringTarget|imeInputTarget|imeControlTarget|mInputMethodTarget|" +
                "mInputMethodInputTarget|mInputMethodWindow|mCurrentFocus|mFocusedApp",
        )
        private val WINDOW_STATE_KEYS =
            // LayoutParams.toString(prefix) puts the flags (fl=) on their own line under mAttrs=.
            Regex("mAttrs=|^fl=|mViewVisibility|mAnimatingExit|mRemoveOnExit|mDestroying|isOnScreen|mHasSurface")

        /** The IME-related logcat lines since [sinceMs] (wall clock), the last [maxLines] only. */
        fun imeLogcat(sinceMs: Long, maxLines: Int = 120): String = runCatching {
            val since = "%d.%03d".format(sinceMs / 1000, sinceMs % 1000)
            shell("logcat -d -v threadtime -T $since").lineSequence()
                .filter { IME_LINES.containsMatchIn(it) }
                .toList()
                .takeLast(maxLines)
                .joinToString("\n", prefix = "--- IME logcat since $since\n")
        }.getOrElse { "logcat failed: $it" }

        private val IME_LINES = Regex(
            "PamAutoFocus|ImeTracker|InputMethodManager|InputMethodService|InsetsController|" +
                "ImeInsetsSource|InsetsSourceConsumer|ImeFocusController|WindowManager.*(?i:ime)",
        )

        private fun shell(command: String): String =
            InstrumentationRegistry.getInstrumentation().uiAutomation.executeShellCommand(command).use { descriptor ->
                ParcelFileDescriptor.AutoCloseInputStream(descriptor).bufferedReader().readText()
            }
    }
}
