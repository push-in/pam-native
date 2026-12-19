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
 * IME did not answer.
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

        private fun shell(command: String): String =
            InstrumentationRegistry.getInstrumentation().uiAutomation.executeShellCommand(command).use { descriptor ->
                ParcelFileDescriptor.AutoCloseInputStream(descriptor).bufferedReader().readText()
            }
    }
}
