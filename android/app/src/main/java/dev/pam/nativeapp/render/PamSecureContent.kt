package dev.pam.nativeapp.render

import android.app.Activity
import android.app.Dialog
import android.os.Build
import android.view.View
import android.view.ViewGroup
import android.view.ViewTreeObserver
import android.view.Window
import android.view.WindowManager
import dev.pam.nativeapp.R
import java.util.Collections
import java.util.WeakHashMap

/**
 * Secure mode (`Route::secure()`, `Screen::secure()`) and the `sensitive`
 * property, as three Android layers:
 *
 * - `FLAG_SECURE` keeps a window out of screenshots, screen recordings,
 *   casting and the recents thumbnail;
 * - `filterTouchesWhenObscured` drops a touch that reached the view through
 *   another app's window drawn over it (tapjacking);
 * - `accessibilityDataSensitive` (API 34+) hides the view and its subtree from
 *   accessibility services that are not accessibility tools
 *   (`isAccessibilityTool`). TalkBack, Switch Access and other tools still
 *   read and operate it.
 *
 * Secure mode applies the window flag to the activity and to every dialog it
 * shows (`Modal`, alerts), and the two view layers to each window's root.
 */
internal object PamSecureContent {
    private val dialogs = WeakHashMap<Activity, MutableSet<Dialog>>()

    /** Turns secure mode on or off for [activity] and the dialogs it shows. */
    fun setSecure(activity: Activity, enabled: Boolean) {
        apply(activity.window, enabled)
        dialogs[activity]?.toList()?.forEach { dialog -> dialog.window?.let { apply(it, enabled) } }
    }

    fun isSecure(activity: Activity): Boolean = isSecure(activity.window)

    fun isSecure(window: Window): Boolean =
        window.attributes.flags and WindowManager.LayoutParams.FLAG_SECURE != 0

    /**
     * A dialog of [activity] follows its secure mode from now until
     * [unfollow]. Call before `show()`, so the first frame already has it.
     */
    fun follow(activity: Activity, dialog: Dialog) {
        dialogs.getOrPut(activity) { Collections.newSetFromMap(WeakHashMap()) }.add(dialog)
        dialog.window?.let { apply(it, isSecure(activity)) }
    }

    fun unfollow(activity: Activity, dialog: Dialog) {
        val owned = dialogs[activity] ?: return
        owned.remove(dialog)
        if (owned.isEmpty()) dialogs.remove(activity)
    }

    /** The `sensitive` property of a node, and the default of password fields. */
    fun setSensitive(view: View, enabled: Boolean) {
        val previous = view.getTag(R.id.pam_sensitive) as? Protection
        if (enabled == (previous != null)) return
        if (enabled) {
            view.setTag(R.id.pam_sensitive, Protection.install(view))
        } else {
            previous?.restore()
            view.setTag(R.id.pam_sensitive, null)
        }
    }

    fun isSensitive(view: View): Boolean = view.getTag(R.id.pam_sensitive) != null

    private fun apply(window: Window, enabled: Boolean) {
        if (enabled) {
            window.addFlags(WindowManager.LayoutParams.FLAG_SECURE)
        } else {
            window.clearFlags(WindowManager.LayoutParams.FLAG_SECURE)
        }
        val root = window.decorView
        val previous = root.getTag(R.id.pam_secure_window) as? Protection
        if (enabled && previous == null) {
            root.setTag(R.id.pam_secure_window, Protection.install(root))
        } else if (!enabled && previous != null) {
            previous.restore()
            root.setTag(R.id.pam_secure_window, null)
        }
    }

    /**
     * The two view layers on one view, and its touch filter from before.
     * PAM sets no accessibility data sensitivity anywhere else, so turning
     * it off returns the view to AUTO (inherit from the parent).
     *
     * On API 34+ a protected view group re-asserts the flag after each layout
     * of its window: Android caches the inherited value per view and
     * recomputes it only for the views attached when the flag changes, so a
     * view resolved outside the subtree (a recycled cell, a remounted screen)
     * and attached later would keep reporting "not sensitive".
     */
    private class Protection private constructor(
        private val view: View,
        private val filteredTouches: Boolean,
    ) : ViewTreeObserver.OnGlobalLayoutListener, View.OnAttachStateChangeListener {
        override fun onGlobalLayout() {
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
                // Setting it again re-resolves the whole attached subtree.
                view.setAccessibilityDataSensitive(View.ACCESSIBILITY_DATA_SENSITIVE_YES)
            }
        }

        override fun onViewAttachedToWindow(v: View) {
            v.viewTreeObserver.addOnGlobalLayoutListener(this)
        }

        override fun onViewDetachedFromWindow(v: View) {
            v.viewTreeObserver.removeOnGlobalLayoutListener(this)
        }

        fun restore() {
            view.filterTouchesWhenObscured = filteredTouches
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
                view.setAccessibilityDataSensitive(View.ACCESSIBILITY_DATA_SENSITIVE_AUTO)
                if (view is ViewGroup) {
                    view.removeOnAttachStateChangeListener(this)
                    if (view.isAttachedToWindow) onViewDetachedFromWindow(view)
                }
            }
        }

        companion object {
            fun install(view: View): Protection {
                val protection = Protection(view, view.filterTouchesWhenObscured)
                view.filterTouchesWhenObscured = true
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE) {
                    view.setAccessibilityDataSensitive(View.ACCESSIBILITY_DATA_SENSITIVE_YES)
                    if (view is ViewGroup) {
                        view.addOnAttachStateChangeListener(protection)
                        if (view.isAttachedToWindow) protection.onViewAttachedToWindow(view)
                    }
                }
                return protection
            }
        }
    }
}
