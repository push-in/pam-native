package dev.pam.nativeapp

import android.app.Activity
import android.app.Instrumentation
import android.app.KeyguardManager
import android.os.Build
import android.os.ParcelFileDescriptor
import android.os.PowerManager
import android.os.SystemClock
import androidx.lifecycle.LifecycleOwner

/**
 * Keeps the emulator's screen on and unlocked for the configuration contracts.
 *
 * A fold through `cmd device_state` can leave a foldable emulator asleep or
 * locked on its outer screen. On the pixel_fold job of run 48384106460, every
 * test after the fold then saw no configuration change at all, a locale or a
 * font scale included (push-in/pam-team#140). The job keeps no logcat, so a
 * failure describes the screen in its message.
 *
 * Call from the test thread, never inside `runOnMainSync`.
 */
object DeviceScreen {
    /**
     * How often an unanswered wake or dismiss is sent again. A dismiss that
     * lands while SystemUI is still moving GONE -> LOCKSCREEN after a fold is
     * dropped; on run 50885175726 the only one sent landed mid-transition,
     * 96 ms after the lock was requested, and the Activity stayed stopped
     * behind the lock screen for the rest of the test (push-in/pam-team#996).
     */
    private const val RESEND_MS = 500L

    private var lastNudgeUptime = 0L

    /** Wakes the screen and dismisses the keyguard; true once both hold. */
    fun wakeAndUnlock(instrumentation: Instrumentation, timeoutMs: Long = 5_000): Boolean {
        nudge(instrumentation)
        val until = SystemClock.uptimeMillis() + timeoutMs
        while (SystemClock.uptimeMillis() < until) {
            if (awakeAndUnlocked(instrumentation)) return true
            SystemClock.sleep(50)
            unlockIfNeeded(instrumentation)
        }
        return awakeAndUnlocked(instrumentation)
    }

    /**
     * For a polling loop: when the screen is asleep or locked, sends the wake
     * and the dismiss again, at most every [RESEND_MS]. A keyguard that shows
     * after [wakeAndUnlock] returned (a fold locks the outer screen a few
     * frames later) is dismissed this way. Returns true when awake and unlocked.
     */
    fun unlockIfNeeded(instrumentation: Instrumentation): Boolean {
        if (awakeAndUnlocked(instrumentation)) return true
        if (SystemClock.uptimeMillis() - lastNudgeUptime >= RESEND_MS) nudge(instrumentation)
        return false
    }

    private fun nudge(instrumentation: Instrumentation) {
        lastNudgeUptime = SystemClock.uptimeMillis()
        shell(instrumentation, "input keyevent KEYCODE_WAKEUP")
        shell(instrumentation, "wm dismiss-keyguard")
    }

    /** The screen, the device state and the Activity, for a failure message. */
    fun describe(instrumentation: Instrumentation, activity: Activity?): String {
        val context = instrumentation.targetContext
        val interactive = context.getSystemService(PowerManager::class.java).isInteractive
        val locked = context.getSystemService(KeyguardManager::class.java).isKeyguardLocked
        val deviceState = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            val printed = shell(instrumentation, "cmd device_state print-state")
            Regex("""identifier=\d+(?:, name='[A-Z_]+')?""").find(printed)?.value
                ?: "unknown (print-state: '${printed.trim().take(120)}')"
        } else {
            "none"
        }
        var lifecycle = "none"
        var focus = false
        if (activity != null) {
            instrumentation.runOnMainSync {
                lifecycle = (activity as? LifecycleOwner)?.lifecycle?.currentState?.name ?: "unknown"
                focus = activity.hasWindowFocus()
            }
        }
        return "screen interactive $interactive, keyguard locked $locked, device state $deviceState, " +
            "activity $lifecycle, window focus $focus"
    }

    fun shell(instrumentation: Instrumentation, command: String): String =
        ParcelFileDescriptor.AutoCloseInputStream(instrumentation.uiAutomation.executeShellCommand(command))
            .bufferedReader()
            .use { it.readText() }

    private fun awakeAndUnlocked(instrumentation: Instrumentation): Boolean {
        val context = instrumentation.targetContext
        return context.getSystemService(PowerManager::class.java).isInteractive &&
            !context.getSystemService(KeyguardManager::class.java).isKeyguardLocked
    }
}
