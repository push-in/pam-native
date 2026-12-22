package dev.pam.nativeapp.render

import android.content.Context
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.os.Build
import android.view.MotionEvent
import android.view.View
import android.view.ViewGroup
import android.view.WindowInsets
import android.view.WindowInsetsAnimation
import android.view.inputmethod.InputMethodManager
import android.widget.FrameLayout

internal fun shouldRegisterTranslatedTouchTarget(
    isInput: Boolean,
    isPressable: Boolean,
    includePressables: Boolean,
): Boolean = isInput || (includePressables && isPressable)

internal fun isPamViewDrawnAbove(
    candidateZ: Float,
    candidateIndex: Int,
    branchZ: Float,
    branchIndex: Int,
): Boolean = candidateZ > branchZ ||
    (candidateZ == branchZ && candidateIndex > branchIndex)

internal fun isEligibleTranslatedTouchOccluder(
    isScrollContainer: Boolean,
    containsInteractiveTarget: Boolean,
): Boolean = !isScrollContainer && containsInteractiveTarget

private const val IME_RECONCILE_DELAY_MS = 350L

/**
 * The IME inset for one animation frame. A frame never reports "hidden"
 * before the animation ends (the end reconciles), so a closing keyboard
 * reaches 0 only once and blur/visibility observers fire once.
 */
/** See [PamRootHost.publishedImeInset]: hidden at once when closing, previous value while opening. */
/**
 * The display cutout alone (notch, punch hole), in pixels, without the system
 * bars: what immersive content (bars hidden) still has to avoid. Zero when the
 * window is not laid out into the cutout area.
 */
internal fun displayCutoutInsets(view: View): androidx.core.graphics.Insets =
    androidx.core.view.ViewCompat.getRootWindowInsets(view)
        ?.getInsets(androidx.core.view.WindowInsetsCompat.Type.displayCutout())
        ?: androidx.core.graphics.Insets.NONE

/** WindowMetrics cutout fields (dp) shared by the dimensions event and the boot metrics. */
internal fun cutoutMetrics(cutout: androidx.core.graphics.Insets, density: Float): Map<String, Double> = mapOf(
    "cutoutTop" to (cutout.top / density).toDouble(),
    "cutoutRight" to (cutout.right / density).toDouble(),
    "cutoutBottom" to (cutout.bottom / density).toDouble(),
    "cutoutLeft" to (cutout.left / density).toDouble(),
)

/**
 * Whether the user closed the keyboard: the IME went from visible to hidden.
 * Its inset alone does not say so: a floating IME (Gboard "Floating") and a
 * fullscreen one (extract mode, common in phone landscape) are visible with no
 * inset, because they reserve no area of the window.
 */
internal fun imeClosed(wasVisible: Boolean, visible: Boolean): Boolean = wasVisible && !visible

/**
 * Whether a hidden IME is the configuration change's own hide, kept from
 * blurring the focused input: only while the focus [hold] lasts and while the
 * keyboard had not [settled] before it hid (see [ImeHoldSettle]). A settled
 * keyboard's hide is the user (Back, a scroll that dismisses the keyboard, a
 * submit) or the app closing it.
 */
internal fun imeHideAbsorbedByHold(hold: Boolean, settled: Boolean): Boolean = hold && !settled

/**
 * How long the keyboard must stay up, under a configuration hold, before its
 * next hide counts as a close. The restarted IME can show and hide more than
 * once: after a font scale remount on Android 11 it read visible for 281 ms,
 * hid, came back for 45 ms and hid again before it stayed up
 * (push-in/pam-team#909, ime-timings-font-scale-api30).
 */
internal const val IME_SETTLED_UNDER_HOLD_MS = 500L

/** Logcat tag of the hold's keyboard decisions: the renderer's auto-focus log, read together in CI. */
private const val IME_HOLD_LOG = "PamAutoFocus"

/**
 * Tells a restarting IME's own hides from a close while a configuration hold
 * lasts (push-in/pam-team#909). The keyboard settles once it has been up for
 * [settledMs] in a row, counted from when it showed or from the start of the
 * hold if it was already up (a resize or a rotation may never hide it, and a
 * new change may restart it again). Times are uptime milliseconds.
 *
 * A docked keyboard (one that reserves an area of the window) is up only with
 * its height: the IME may read visible with no inset while it restarts, its
 * window not laid out yet, and the user cannot close a keyboard they do not
 * see. After a tablet display change on an API 36 emulator, the Gboard took
 * its own density change 0.4 to 0.6 s after the app and hid then, 514 ms
 * after it read visible with no height: counted from that, the hide read as
 * the user's close and blurred the input (push-in/pam-team#993). A floating or
 * fullscreen IME (visible with no inset outside a hold) is up while visible.
 *
 * Its height is what the keyboard covers above the system bars: an IME window
 * not laid out yet can still read visible with an inset of just the navigation
 * bar. After a tablet display change on an API 30 emulator, the restarting
 * Gboard read visible with 96 px (the bar) at +973, +1665 and +1870 ms, came
 * back with 770 px at +2231 and hid once more at +2389: counted from the
 * 96 px, that hide read as the user's close, blurred the input and left it
 * without a keyboard (push-in/pam-team#1016, pam-native#404).
 */
internal class ImeHoldSettle(private val settledMs: Long = IME_SETTLED_UNDER_HOLD_MS) {
    private var upSince = -1L
    private var visible = false
    /** The keyboard's height above the system bars ([imeHeightAboveBars]). */
    private var height = 0

    /** The keyboard last showed docked: with a height, outside a hold or within one. */
    private var docked = false

    private val up: Boolean
        get() = visible && (height > 0 || !docked)

    /**
     * A hold started or was renewed (another change, another remount), or the
     * IME started serving the held input again (a new input connection, as
     * for the editor a remount rebuilt): the restart begins now.
     */
    fun holdStarted(now: Long) {
        upSince = if (up) now else -1L
    }

    /**
     * The IME's dispatched state at [now]: [visible], with an [inset] of the
     * window bottom that includes the system [bars] at the bottom, while a
     * configuration hold is [holding] or not. Returns whether a hide came
     * after the keyboard had settled (a close).
     */
    fun changed(now: Long, visible: Boolean, inset: Int, holding: Boolean, bars: Int = 0): Boolean {
        val closedAfterSettling = this.visible && !visible && settled(now)
        val wasUp = up
        // A visible keyboard with no inset is floating only outside a hold:
        // within one, it may be the docked keyboard restarting.
        if (inset > 0) docked = true else if (visible && !holding) docked = false
        this.visible = visible
        this.height = imeHeightAboveBars(inset, bars)
        if (!up) upSince = -1L else if (!wasUp) upSince = now
        return closedAfterSettling
    }

    /** Whether the keyboard, still up, has settled by [now]. */
    fun settled(now: Long): Boolean = upSince >= 0L && now - upSince >= settledMs

    /** Milliseconds until the keyboard settles: 0 once it has, -1 while it is not up. */
    fun msUntilSettled(now: Long): Long = if (upSince < 0L) -1L else (settledMs - (now - upSince)).coerceAtLeast(0L)
}

/** The part of an IME [inset] above the system [bars] at the window bottom: the keyboard's own height. */
internal fun imeHeightAboveBars(inset: Int, bars: Int): Int = (inset - bars.coerceAtLeast(0)).coerceAtLeast(0)

/**
 * How much longer a configuration hold that reached its end must last, in
 * milliseconds (0: it ends now). A hold that ends while the restarted IME is
 * still coming back would take the restart's last hide for a close and blur
 * the input: on a slow Android 11 emulator the Gboard restarted four more
 * times after a tablet remount and only stayed up 1.8 s after it, so it settled
 * 0.4 s after the 2 s hold (push-in/pam-team#909, CI run 50617153203). While
 * the input still [wantsKeyboard], the hold waits for the keyboard to settle
 * ([msUntilSettled], -1 while it is down: checked again in [recheckMs]), never
 * past [deadline]. Times are uptime milliseconds.
 */
internal fun configurationHoldExtensionMs(
    wantsKeyboard: Boolean,
    msUntilSettled: Long,
    now: Long,
    deadline: Long,
    recheckMs: Long = IME_SETTLED_UNDER_HOLD_MS,
): Long {
    if (!wantsKeyboard || now >= deadline || msUntilSettled == 0L) return 0L
    val wait = if (msUntilSettled < 0L) recheckMs else msUntilSettled
    return wait.coerceAtMost(deadline - now)
}

internal fun publishedImeDuringAnimation(target: Int, previous: Int): Int = if (target <= 0) 0 else previous

internal fun imeAnimationFrameInset(frameInset: Int, current: Int): Int =
    if (frameInset <= 0 && current > 0) 1 else frameInset.coerceAtLeast(0)

internal class PamRootHost(context: Context) : FrameLayout(context) {
    internal val keyboardProgressSource by lazy(LazyThreadSafetyMode.NONE) { PamKeyboardProgressSource(this) }
    internal val legacyImeInsets by lazy(LazyThreadSafetyMode.NONE) { PamLegacyImeInsets(this) }
    private val statusBarSurfacePaint = Paint()
    private val observers = LinkedHashSet<(MotionEvent) -> Unit>()
    private val translatedTouchContainers = LinkedHashMap<View, Boolean>()
    private val translatedTouchTargets = LinkedHashSet<View>()
    private var translatedTouchTarget: View? = null
    var stableSafeAreaInsets: SafeAreaInsets = SafeAreaInsets(0, 0, 0, 0)
        private set
    private var stableInsetsSize: Pair<Int, Int>? = null
    var consumesBottomSystemInset: Boolean = false
        private set
    var consumedBottomSystemInset: Int = 0
        private set
    var onStableInsetsChanged: (() -> Unit)? = null

    /** Visible IME height in pixels from the window bottom (0 when hidden). */
    var imeBottomInset: Int = 0
        private set

    /**
     * Whether the IME is up for this window (Android 11+), with or without
     * [imeBottomInset]: a floating or fullscreen IME is visible with no inset.
     * Closing the keyboard is this turning false, not the inset reaching 0.
     */
    var imeVisible: Boolean = false
        private set

    /** Called synchronously while insets are dispatched, before layout. */
    var onImeInsetChanged: ((Int) -> Unit)? = null
    internal var onKeyboardWindowVisibility: ((Boolean) -> Unit)? = null

    internal fun publishKeyboardWindowVisibility() {
        val bottom = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            rootWindowInsets?.let(::imeInsetOf) ?: 0
        } else legacyImeInsets.bottom
        onKeyboardWindowVisibility?.invoke(windowFocused() && bottom > 0)
    }
    internal var statusBarSurfaceColor: Int = Color.TRANSPARENT
        private set

    fun setStatusBarSurfaceColor(color: Int) {
        if (statusBarSurfaceColor == color) return
        statusBarSurfaceColor = color
        invalidate()
    }

    override fun dispatchDraw(canvas: Canvas) {
        super.dispatchDraw(canvas)
        val inset = stableSafeAreaInsets.top
        if (inset > 0 && Color.alpha(statusBarSurfaceColor) > 0) {
            statusBarSurfacePaint.color = statusBarSurfaceColor
            canvas.drawRect(0f, 0f, width.toFloat(), inset.toFloat(), statusBarSurfacePaint)
        }
    }

    /** Whether the owning window has input focus (another window may be on top). */
    var windowFocused: () -> Boolean = { hasWindowFocus() }

    override fun onApplyWindowInsets(insets: WindowInsets): WindowInsets {
        val previous = stableSafeAreaInsets
        val previousSize = stableInsetsSize
        stableInsetsSize = width to height
        stableSafeAreaInsets = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            val safe = insets.getInsetsIgnoringVisibility(
                WindowInsets.Type.systemBars() or WindowInsets.Type.displayCutout(),
            )
            consumesBottomSystemInset = false
            consumedBottomSystemInset = 0
            SafeAreaInsets(safe.left, safe.top, safe.right, safe.bottom)
        } else {
            @Suppress("DEPRECATION")
            val safe = SafeAreaInsets(
                insets.systemWindowInsetLeft,
                insets.systemWindowInsetTop,
                insets.systemWindowInsetRight,
                insets.systemWindowInsetBottom,
            )
            consumesBottomSystemInset = false
            consumedBottomSystemInset = 0
            safe
        }
        val sameWindow = previousSize == null || previousSize == stableInsetsSize ||
            previousSize.first == 0 || previousSize.second == 0
        if (!windowFocused() && sameWindow) {
            // A dialog on top must not shrink this window's safe area.
            stableSafeAreaInsets = SafeAreaInsets(
                maxOf(previous.left, stableSafeAreaInsets.left),
                maxOf(previous.top, stableSafeAreaInsets.top),
                maxOf(previous.right, stableSafeAreaInsets.right),
                maxOf(previous.bottom, stableSafeAreaInsets.bottom),
            )
        }
        if (stableSafeAreaInsets != previous) post { onStableInsetsChanged?.invoke() }
        // While the IME animates, the layout follows its frames (below), not
        // the end state Android dispatches before the animation starts.
        if (imeAnimating) {
            imeTarget = imeInsetOf(insets)
            updateImeInset(imeBottomInset)
        } else {
            updateImeInset(imeInsetOf(insets), imeVisibleOf(insets))
        }
        // The end-state insets dispatched before an IME animation can differ
        // from the settled IME (a suggestion strip appearing or not); the
        // root window insets are authoritative once the transition settles.
        removeCallbacks(imeReconciliation)
        postDelayed(imeReconciliation, IME_RECONCILE_DELAY_MS)
        return super.onApplyWindowInsets(insets)
    }

    /**
     * The user closed the keyboard (Back, the IME's own hide key or a system
     * gesture) while a text input kept focus. Blur it, so `on:blur` observers
     * (a chat composer restoring its safe-area padding) see the same state as
     * the screen: a hidden keyboard and no caret. The root host absorbs the
     * focus; otherwise Android would refocus the first focusable input.
     */
    private val imeReconciliation = Runnable { reconcileImeInset() }

    /**
     * IME show/hide animation: the root follows every frame, so content laid
     * out above the keyboard (a chat timeline pinned to its end, a composer)
     * moves with it in one continuous motion instead of jumping to the end
     * state in the first frame. Another callback set on this view (a
     * KeyboardAvoidingView) still receives every call.
     */
    private var imeAnimating = false
    private var imeTarget = 0
    private var delegateInsetsAnimation: WindowInsetsAnimation.Callback? = null
    private val rootInsetsAnimation: WindowInsetsAnimation.Callback? =
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            object : WindowInsetsAnimation.Callback(DISPATCH_MODE_CONTINUE_ON_SUBTREE) {
                override fun onPrepare(animation: WindowInsetsAnimation) {
                    if (animation.typeMask and WindowInsets.Type.ime() != 0) {
                        imeAnimating = true
                        imeTarget = imeBottomInset
                    }
                    delegateInsetsAnimation?.onPrepare(animation)
                }

                override fun onStart(
                    animation: WindowInsetsAnimation,
                    bounds: WindowInsetsAnimation.Bounds,
                ): WindowInsetsAnimation.Bounds =
                    delegateInsetsAnimation?.onStart(animation, bounds) ?: bounds

                override fun onProgress(
                    insets: WindowInsets,
                    runningAnimations: MutableList<WindowInsetsAnimation>,
                ): WindowInsets {
                    if (imeAnimating && runningAnimations.any { it.typeMask and WindowInsets.Type.ime() != 0 }) {
                        updateImeInset(imeAnimationFrameInset(insets.getInsets(WindowInsets.Type.ime()).bottom, imeBottomInset))
                    }
                    return delegateInsetsAnimation?.onProgress(insets, runningAnimations) ?: insets
                }

                override fun onEnd(animation: WindowInsetsAnimation) {
                    if (animation.typeMask and WindowInsets.Type.ime() != 0) {
                        imeAnimating = false
                        rootWindowInsets?.let { updateImeInset(imeInsetOf(it), imeVisibleOf(it)) }
                    }
                    delegateInsetsAnimation?.onEnd(animation)
                }
            }
        } else {
            null
        }

    override fun setWindowInsetsAnimationCallback(callback: WindowInsetsAnimation.Callback?) {
        if (rootInsetsAnimation == null) {
            super.setWindowInsetsAnimationCallback(callback)
            return
        }
        delegateInsetsAnimation = callback
        super.setWindowInsetsAnimationCallback(rootInsetsAnimation)
    }

    init {
        // rootInsetsAnimation exists only on Android 11+; the explicit check
        // keeps Android 8-10 off the API 30 call (lint NewApi).
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R && rootInsetsAnimation != null) {
            super.setWindowInsetsAnimationCallback(rootInsetsAnimation)
        }
        // The root absorbs the focus of a blurred input (below). Back leaves
        // touch mode, and Android 8+ would then paint its default focus
        // highlight (~8% black) over the whole screen until the next touch.
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) defaultFocusHighlightEnabled = false
    }

    private fun imeInsetOf(insets: WindowInsets): Int =
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            visibleImeInset(
                rawInset = insets.getInsets(WindowInsets.Type.ime()).bottom,
                visible = insets.isVisible(WindowInsets.Type.ime()),
            )
        } else {
            0
        }

    private fun imeVisibleOf(insets: WindowInsets): Boolean =
        Build.VERSION.SDK_INT >= Build.VERSION_CODES.R && insets.isVisible(WindowInsets.Type.ime())

    override fun onWindowFocusChanged(hasWindowFocus: Boolean) {
        super.onWindowFocusChanged(hasWindowFocus)
        if (hasWindowFocus) {
            rootWindowInsets?.let { updateImeInset(imeInsetOf(it), imeVisibleOf(it)) }
            // Re-read the real insets that were retained while unfocused.
            requestApplyInsets()
        }
        // The root may retain its layout inset while a dialog owns the IME.
        // Drop only its visibility source, without changing layout or focus.
        publishKeyboardWindowVisibility()
    }

    /** Re-reads the settled IME height (after an insets animation ends). */
    fun reconcileImeInset() {
        if (!isAttachedToWindow) return
        val settled = rootWindowInsets?.let(::imeInsetOf) ?: return
        // Only the height is reconciled: visibility follows the dispatched
        // insets, because the root insets lag behind while the IME animates.
        if ((settled > 0) == (imeBottomInset > 0)) updateImeInset(settled)
    }

    /**
     * Applies the IME [ime] inset and, from dispatched or settled insets (not
     * animation frames, which keep it), its [visible] state.
     */
    private fun updateImeInset(ime: Int, visible: Boolean = imeVisible) {
        val published = if (imeAnimating) {
            publishedImeDuringAnimation(imeTarget, publishedImeInset)
        } else {
            ime
        }
        val insetChanged = ime != imeBottomInset || published != publishedImeInset
        if (!insetChanged && visible == imeVisible) return
        // The IME of another (dialog) window does not cover this window's
        // composer; only hiding is applied while unfocused.
        if ((ime > 0 || (visible && !imeVisible)) && !windowFocused()) return
        val hidden = imeClosed(imeVisible, visible)
        val now = android.os.SystemClock.uptimeMillis()
        // The settle follows dispatched IME states only: an animation's frames
        // keep the old visibility with a partial inset, and a closing
        // keyboard's last frames, under the navigation bar, would read as a
        // keyboard no longer up, so the close that ends the animation would
        // read as the restart's hide (push-in/pam-team#1016).
        val bars = stableSafeAreaInsets.bottom
        val closedAfterSettling = if (imeAnimating) {
            false
        } else {
            if (holdInputFocus) android.util.Log.i(IME_HOLD_LOG, "hold: IME visible=$visible inset=$ime bars=$bars")
            imeSettle.changed(now, visible, ime, holdInputFocus, bars)
        }
        if (hidden) imeHidAfterSettling = closedAfterSettling
        imeBottomInset = ime
        publishedImeInset = published
        imeVisible = visible
        if (ime > 0 || visible) imeHiddenUnderHold = false
        if (insetChanged) onImeInsetChanged?.invoke(ime)
        if (hidden) post(::blurInputAfterImeHidden)
    }

    /**
     * The keyboard inset observers outside layout see (keyboard visibility):
     * a closing keyboard reads hidden from its first frame, an opening one
     * visible once it is up (React Native keyboardWillHide / keyboardDidShow).
     * Layout (the engine viewport) follows every frame through
     * [imeBottomInset]. A screen that swaps its bottom gap on visibility
     * swaps it while the keyboard still covers that gap.
     */
    var publishedImeInset: Int = 0
        private set

    /**
     * Set while a configuration change is applied (a remount, a rotation, a
     * new window size): the IME hides for a moment, which is not the user
     * closing it (see PamRenderer.prepareConfigurationRemount and
     * PamRenderer.holdFocusAcrossConfigurationChange).
     */
    internal var holdInputFocus = false
        set(value) {
            field = value
            // A new hold (another change, or the app remounting the focused
            // input) may restart the IME again: a keyboard already up settles
            // from now.
            if (value) imeSettle.holdStarted(android.os.SystemClock.uptimeMillis())
            if (!value) imeHiddenUnderHold = false
        }

    private val imeSettle = ImeHoldSettle()

    /**
     * The last hide came after the keyboard had settled ([ImeHoldSettle]):
     * under a hold, it is a close and blurs the input (push-in/pam-team#909).
     */
    private var imeHidAfterSettling = false

    /**
     * Under [holdInputFocus], the keyboard is up and has settled: its next
     * hide is a close, not the restart's (tests close it from here).
     */
    internal val imeSettledUnderHold: Boolean
        get() = holdInputFocus && imeVisible && imeSettle.settled(android.os.SystemClock.uptimeMillis())

    /** Milliseconds until the keyboard settles under the hold: 0 once it has, -1 while it is down. */
    internal fun imeMsUntilSettled(now: Long): Long = if (!imeVisible) -1L else imeSettle.msUntilSettled(now)

    /**
     * The IME created an input connection for an editor of this host. Under
     * [holdInputFocus], it is restarting for that editor (the one a remount
     * rebuilt, a rotation's new window): a keyboard that stayed up across the
     * remount settles from now, not from the start of the hold. Otherwise
     * the restart's hide, 0.2 s after the rebuilt editor took the focus on
     * Android 11, read as the user's close (push-in/pam-team#909, CI run
     * 50624815102).
     */
    internal fun imeStartedServingInput() {
        if (!holdInputFocus) return
        imeSettle.holdStarted(android.os.SystemClock.uptimeMillis())
        android.util.Log.i(IME_HOLD_LOG, "hold: IME serves a new connection (visible=$imeVisible)")
    }

    /**
     * The IME hid while [holdInputFocus] held the input: the configuration
     * change closed it, so the input it served wants it back. Cleared when
     * the IME shows again or the hold ends.
     */
    internal var imeHiddenUnderHold = false
        private set

    /** Told when [holdInputFocus] kept a hidden IME from blurring the input (the renderer asks the keyboard back). */
    internal var onImeHiddenUnderHold: (() -> Unit)? = null

    /**
     * Told when the keyboard was closed during [holdInputFocus] after it had
     * settled: the renderer drops the focus and keyboard it saved for the
     * change, so a remount that follows does not reopen them.
     */
    internal var onImeClosedUnderHold: (() -> Unit)? = null

    private var imeBlurredInput: java.lang.ref.WeakReference<View>? = null
    private var imeBlurAt = 0L

    /** The input blurred by a hidden IME within the last [withinMs], if any. */
    internal fun recentImeBlur(withinMs: Long): View? =
        imeBlurredInput?.get()?.takeIf { android.os.SystemClock.uptimeMillis() - imeBlurAt <= withinMs }

    private fun blurInputAfterImeHidden() {
        if (imeVisible || !isAttachedToWindow) return
        if (holdInputFocus) {
            android.util.Log.i(IME_HOLD_LOG, "hold: IME hidden, ${if (imeHidAfterSettling) "closed after settling" else "restart's hide"}")
        }
        if (imeHideAbsorbedByHold(holdInputFocus, imeHidAfterSettling)) {
            imeHiddenUnderHold = true
            onImeHiddenUnderHold?.invoke()
            return
        }
        if (holdInputFocus) onImeClosedUnderHold?.invoke()
        val focused = findFocus() as? android.widget.EditText ?: return
        imeBlurredInput = java.lang.ref.WeakReference(focused)
        imeBlurAt = android.os.SystemClock.uptimeMillis()
        isFocusableInTouchMode = true
        if (!requestFocus()) focused.clearFocus()
        // Only absorb this blur: the root must not keep taking focus (and
        // highlighting) on later touches. Holding the focus it just took is
        // fine; clearing it would make Android refocus the first input.
        isFocusableInTouchMode = false
    }

    fun addPointerObserver(observer: (MotionEvent) -> Unit) {
        observers += observer
    }

    fun removePointerObserver(observer: (MotionEvent) -> Unit) {
        observers -= observer
    }

    fun replaceTranslatedTouchTargets(
        container: View,
        enabled: Boolean,
        includePressables: Boolean = true,
    ) {
        translatedTouchContainers.keys.removeAll { registered ->
            registered === container || isDescendantOf(registered, container) ||
                !registered.isAttachedToWindow
        }
        translatedTouchTargets.removeAll { target ->
            target === container || isDescendantOf(target, container) || !target.isAttachedToWindow
        }
        if (enabled && container is ViewGroup) {
            translatedTouchContainers[container] = includePressables
            collectTranslatedTargets(container, includePressables)
        }
    }

    /** Whether [view] is routed by the translated-target dispatcher (tests). */
    internal fun isTranslatedTouchTarget(view: View): Boolean {
        refreshTranslatedTouchTargets()
        return view in translatedTouchTargets
    }

    override fun dispatchTouchEvent(event: MotionEvent): Boolean {
        if (event.actionMasked == MotionEvent.ACTION_UP) {
            observers.toList().forEach { it(event) }
        }
        // A new gesture never inherits a target whose stream ended without
        // UP/CANCEL reaching this host (e.g. an unhandled DOWN).
        if (event.actionMasked == MotionEvent.ACTION_DOWN) translatedTouchTarget = null
        translatedTouchTarget?.let { target ->
            val handled = dispatchToTranslatedTarget(target, event)
            if (
                event.actionMasked == MotionEvent.ACTION_UP
                || event.actionMasked == MotionEvent.ACTION_CANCEL
            ) {
                translatedTouchTarget = null
            }
            return handled
        }
        if (event.actionMasked == MotionEvent.ACTION_DOWN) {
            refreshTranslatedTouchTargets()
            val target = translatedTouchTargets.toList().asReversed().firstOrNull { child ->
                containsScreenPoint(child, event.rawX, event.rawY) &&
                    !isOccludedByHigherSibling(child, event.rawX, event.rawY)
            }
            if (target != null) {
                val root = translatedDispatchRoot(target, event.rawX, event.rawY)
                var routed = root
                var handled = dispatchToTranslatedTarget(root, event)
                if (!handled && root !== target) {
                    // Android's hit test below the enclosing Pressable did not
                    // reach a consumer: keep the direct route to the target.
                    routed = target
                    handled = dispatchToTranslatedTarget(target, event)
                }
                if (handled) translatedTouchTarget = routed
                return handled
            }
        }
        return super.dispatchTouchEvent(event)
    }

    /**
     * Where a translated gesture enters the view tree: the highest ancestor of
     * [target] whose own hit test still reaches it, or [target] itself. From
     * there Android's own dispatch runs as without a keyboard: every enclosing
     * view sees the stream before its children and intercepts by its usual
     * rules (a GestureDetector pan inside or around the panned container, a
     * horizontal ScrollView, a pager), and the hit test reaches the innermost
     * Pressable. Routing straight to the innermost target, or only through
     * the Pressables inside the panned container, hid the stream from those
     * ancestors (slide to cancel a recording never got gestureUpdate while the
     * IME was up).
     *
     * A ViewGroup hit-tests its children, not itself, so the walk goes up
     * from [target] while the current view contains the pointer: its parent's
     * dispatch then reaches it, even when the parent's own pre-translation
     * bounds (a wrapper around the panned container) do not. It stops below
     * a parent where a sibling drawn above the branch would take the down
     * (the translated route never lets such an overlay steal the touch) and
     * below this host. Inputs keep the direct route (focus and IME handling).
     */
    private fun translatedDispatchRoot(target: View, x: Float, y: Float): View {
        if (target !is PamPressable) return target
        var root: View = target
        while (true) {
            val parent = root.parent as? ViewGroup ?: return target
            if (parent === this) return root
            if (!containsScreenPoint(root, x, y)) return root
            if (hasCapturingSiblingAbove(parent, root, x, y)) return root
            root = parent
        }
    }

    /** Whether a child of [parent] drawn above [branch] would take a down at the screen point. */
    private fun hasCapturingSiblingAbove(parent: ViewGroup, branch: View, x: Float, y: Float): Boolean {
        val branchIndex = parent.indexOfChild(branch)
        for (index in 0 until parent.childCount) {
            val sibling = parent.getChildAt(index)
            if (
                sibling !== branch &&
                isPamViewDrawnAbove(sibling.z, index, branch.z, branchIndex) &&
                capturesTouchAt(sibling, x, y)
            ) {
                return true
            }
        }
        return false
    }

    private fun capturesTouchAt(view: View, x: Float, y: Float): Boolean {
        if (!containsScreenPoint(view, x, y)) return false
        if (
            view is PamPressable || view is PamEditText || view is PamScrollContainer ||
            view is PamRecyclerList || view.isClickable || view.isLongClickable
        ) {
            return true
        }
        if (view !is ViewGroup) return false
        for (index in view.childCount - 1 downTo 0) {
            if (capturesTouchAt(view.getChildAt(index), x, y)) return true
        }
        return false
    }

    private fun refreshTranslatedTouchTargets() {
        translatedTouchTargets.clear()
        translatedTouchContainers.entries.removeAll { (container, _) ->
            !container.isAttachedToWindow
        }
        translatedTouchContainers.forEach { (container, includePressables) ->
            if (container is ViewGroup) collectTranslatedTargets(container, includePressables)
        }
    }

    /**
     * Delivers every event of the gesture (DOWN, MOVE, POINTER_*, UP/CANCEL)
     * to [target] in its own coordinates, so a Pressable runs its whole
     * gesture: pressOut, the long-press timer cancelled on release, press
     * retention. Clicking it on UP instead left the gesture open (press, then
     * the pending longPress) on every device that routes through here.
     * [target] may be the enclosing Pressable chosen by [translatedDispatchRoot].
     */
    private fun dispatchToTranslatedTarget(target: View, event: MotionEvent): Boolean {
        // A detached Pressable already cancelled its gesture (onDetachedFromWindow).
        if (!target.isAttachedToWindow) return false
        val location = IntArray(2)
        target.getLocationOnScreen(location)
        val local = MotionEvent.obtain(event)
        local.setLocation(event.rawX - location[0], event.rawY - location[1])
        val handled = target.dispatchTouchEvent(local)
        local.recycle()
        if (event.actionMasked == MotionEvent.ACTION_UP && target is PamEditText) {
            if (!target.hasFocus()) target.requestFocus()
            target.post {
                (context.getSystemService(Context.INPUT_METHOD_SERVICE) as? InputMethodManager)
                    ?.showSoftInput(target, InputMethodManager.SHOW_IMPLICIT).also { if (android.os.Build.VERSION.SDK_INT >= 30) target.windowInsetsController?.show(android.view.WindowInsets.Type.ime()) }
            }
            return true
        }
        return handled
    }

    private fun collectTranslatedTargets(parent: ViewGroup, includePressables: Boolean) {
        repeat(parent.childCount) { index ->
            val child = parent.getChildAt(index)
            if (
                shouldRegisterTranslatedTouchTarget(
                    isInput = child is PamEditText,
                    isPressable = child is PamPressable,
                    includePressables = includePressables,
                )
            ) {
                translatedTouchTargets += child
            }
            if (child is ViewGroup) collectTranslatedTargets(child, includePressables)
        }
    }

    private fun isDescendantOf(target: View, container: View): Boolean {
        var ancestor = target.parent as? View
        while (ancestor != null) {
            if (ancestor === container) return true
            ancestor = ancestor.parent as? View
        }
        return false
    }

    private fun containsScreenPoint(target: View, x: Float, y: Float): Boolean {
        if (!target.isShown || target.alpha <= 0f) return false
        val location = IntArray(2)
        target.getLocationOnScreen(location)
        return x >= location[0] && x < location[0] + target.width &&
            y >= location[1] && y < location[1] + target.height
    }

    /**
     * Translated IME targets are dispatched before Android's regular ViewGroup hit test because
     * they can extend outside a panned ancestor. They must still respect the visual stacking order:
     * an absolute overlay (for example a camera or media composer) drawn above the input owns the
     * pointer even when the old input rectangle remains underneath it.
     */
    private fun isOccludedByHigherSibling(target: View, x: Float, y: Float): Boolean {
        var branch = target
        var parent = branch.parent as? ViewGroup
        while (parent != null) {
            val branchIndex = parent.indexOfChild(branch)
            repeat(parent.childCount) { index ->
                val sibling = parent.getChildAt(index)
                if (
                    sibling !== branch &&
                    isPamViewDrawnAbove(sibling.z, index, branch.z, branchIndex) &&
                    containsScreenPoint(sibling, x, y) &&
                    isEligibleTranslatedTouchOccluder(
                        isScrollContainer = sibling is PamScrollContainer,
                        containsInteractiveTarget = containsInteractiveTargetAtPoint(sibling, x, y),
                    )
                ) {
                    return true
                }
            }
            branch = parent
            if (branch === this) break
            parent = branch.parent as? ViewGroup
        }
        return false
    }

    private fun containsInteractiveTargetAtPoint(view: View, x: Float, y: Float): Boolean {
        if (!containsScreenPoint(view, x, y)) return false
        if (view is PamPressable || view is PamEditText) return true
        if (view !is ViewGroup) return false
        for (index in view.childCount - 1 downTo 0) {
            if (containsInteractiveTargetAtPoint(view.getChildAt(index), x, y)) return true
        }
        return false
    }

    fun startPredictiveBack(): Boolean = activeNavigationHost()?.startPredictiveBack() == true

    fun updatePredictiveBack(progress: Float) {
        activeNavigationHost()?.updatePredictiveBack(progress)
    }

    fun cancelPredictiveBack() {
        activeNavigationHost()?.cancelPredictiveBack()
    }

    fun commitPredictiveBack() {
        activeNavigationHost()?.commitPredictiveBack()
    }

    /** A runtime frame was committed: a released predictive back that no pop followed settles back. */
    fun resolvePredictiveBack() {
        activeNavigationHost()?.resolvePredictiveBack()
    }

    private fun activeNavigationHost(): PamNavigationHost? = findNavigationHost(this)

    private fun findNavigationHost(parent: ViewGroup): PamNavigationHost? {
        for (index in parent.childCount - 1 downTo 0) {
            val child = parent.getChildAt(index)
            if (child.visibility != View.VISIBLE) continue
            if (child is ViewGroup) {
                findNavigationHost(child)?.let { return it }
            }
            if (child is PamNavigationHost && child.isShown) return child
        }
        return null
    }
}
