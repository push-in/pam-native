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
    /** Wakes the screen and dismisses the keyguard; true once both hold. */
    fun wakeAndUnlock(instrumentation: Instrumentation, timeoutMs: Long = 5_000): Boolean {
        shell(instrumentation, "input keyevent KEYCODE_WAKEUP")
        shell(instrumentation, "wm dismiss-keyguard")
        val until = SystemClock.uptimeMillis() + timeoutMs
        while (SystemClock.uptimeMillis() < until) {
            if (awakeAndUnlocked(instrumentation)) return true
            SystemClock.sleep(50)
        }
        return awakeAndUnlocked(instrumentation)
    }

    /** The screen, the device state and the Activity, for a failure message. */
    fun describe(instrumentation: Instrumentation, activity: Activity?): String {
        val context = instrumentation.targetContext
        val interactive = context.getSystemService(PowerManager::class.java).isInteractive
        val locked = context.getSystemService(KeyguardManager::class.java).isKeyguardLocked
        val deviceState = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            Regex("""identifier=\d+(?:, name='[A-Z_]+')?""")
                .find(shell(instrumentation, "cmd device_state print-state"))?.value ?: "unknown"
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
