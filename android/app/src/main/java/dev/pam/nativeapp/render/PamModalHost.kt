package dev.pam.nativeapp.render

import android.annotation.SuppressLint
import android.animation.ValueAnimator
import android.app.Dialog
import android.content.Context
import android.content.ContextWrapper
import android.content.res.Configuration
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.PixelFormat
import android.graphics.drawable.ColorDrawable
import android.graphics.drawable.GradientDrawable
import android.graphics.Outline
import android.graphics.Picture
import android.os.Build
import android.util.AttributeSet
import android.view.Gravity
import android.view.KeyEvent
import android.view.MotionEvent
import android.view.View
import android.view.ViewGroup
import android.view.ViewOutlineProvider
import android.view.VelocityTracker
import android.view.Window
import android.view.WindowInsets
import android.view.WindowManager
import android.view.inputmethod.InputMethodManager
import android.window.OnBackInvokedCallback
import android.window.OnBackInvokedDispatcher
import android.widget.EditText
import android.widget.FrameLayout
import androidx.core.view.WindowCompat
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleEventObserver
import androidx.lifecycle.LifecycleOwner
import dev.pam.nativeapp.R
import dev.pam.nativeapp.PamActivity
import dev.pam.nativeapp.PamAppearance
import java.lang.ref.WeakReference

// The legacy soft-input flags remain necessary for the API 26 compatibility
// floor. API 30+ insets are handled separately by WindowInsetsCompat below;
// this function only configures the window-manager fallback contract.
@Suppress("DEPRECATION")
internal fun modalSoftInputAdjustMode(
    focusKeyboard: Boolean,
    presentation: Int,
    bottomSheetKeyboardBehavior: Int,
    engineAvoidsKeyboard: Boolean = false,
): Int = when {
    // A resize/padding KeyboardAvoidingView in a non-sheet modal is laid out
    // above the IME by the engine (surface keyboard inset). A window resized
    // by adjustResize as well shrank the view natively a second time: the
    // content landed under the keyboard and its frames flip-flopped.
    engineAvoidsKeyboard && presentation != 3 -> WindowManager.LayoutParams.SOFT_INPUT_ADJUST_NOTHING
    focusKeyboard -> WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE
    presentation != 3 -> WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE
    bottomSheetKeyboardBehavior == 2 -> WindowManager.LayoutParams.SOFT_INPUT_ADJUST_PAN
    bottomSheetKeyboardBehavior == 3 -> WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE
    else -> WindowManager.LayoutParams.SOFT_INPUT_ADJUST_NOTHING
}

/** Engine surface policy: Modal/BottomSheet Dialogs fit the system bars unless translucent. */
internal const val SURFACE_POLICY_SYSTEM_WINDOWS = 1

/** Engine surface policy: Modal/BottomSheet Dialogs are always edge-to-edge. */
internal const val SURFACE_POLICY_EDGE_TO_EDGE_WINDOWS = 2

/**
 * How the engine must treat PamModalHost's Dialog windows, so a SafeAreaView
 * inside a modal uses that window's own insets. Up to Android 14 a
 * non-translucent Dialog fits the system bars (it already starts below the
 * status bar and ends above the navigation bar). Android 15+ enforces
 * edge-to-edge for apps targeting SDK 35+, which ignores
 * `setDecorFitsSystemWindows(true)`: every Dialog then extends under the bars.
 */
internal fun modalWindowSurfacePolicy(sdkInt: Int, targetSdk: Int): Int =
    if (sdkInt >= 35 && targetSdk >= 35) {
        SURFACE_POLICY_EDGE_TO_EDGE_WINDOWS
    } else {
        SURFACE_POLICY_SYSTEM_WINDOWS
    }

internal fun modalWindowSurfacePolicy(context: android.content.Context): Int =
    modalWindowSurfacePolicy(Build.VERSION.SDK_INT, context.applicationInfo.targetSdkVersion)

/** Preserve the safe top edge; the unconsumed IME is handled by the sheet's KAV. */
internal fun boundedSheetKeyboardLift(requested: Int, availableHeight: Int, sheetHeight: Int): Int =
    requested.coerceIn(0, (availableHeight - sheetHeight).coerceAtLeast(0))

internal fun interactiveBottomSheetLayout(
    baseHeight: Int,
    keyboardInset: Int,
): Pair<Int, Float> {
    val inset = keyboardInset.coerceAtLeast(0)
    val translation = if (inset == 0) 0f else -inset.toFloat()
    return baseHeight.coerceAtLeast(1) to translation
}

/**
 * Settled interactive sheet over the IME (@gorhom `interactive`): its bottom
 * rests on the keyboard top and, when the snap height no longer fits under
 * the safe top edge, it rises to that edge and shrinks, so its footer stays
 * above the keyboard instead of behind it.
 */
internal fun interactiveSheetKeyboardLayout(
    baseHeight: Int,
    availableHeight: Int,
    keyboardLift: Int,
): Pair<Int, Float> {
    val lift = keyboardLift.coerceIn(0, availableHeight.coerceAtLeast(0))
    val base = baseHeight.coerceAtLeast(1)
    if (lift == 0) return base to 0f
    return base.coerceAtMost(availableHeight - lift).coerceAtLeast(1) to -lift.toFloat()
}

/**
 * How far an interactive sheet resting at [contentBottom] (window
 * coordinates) must rise so its bottom edge sits on the IME top of a window
 * [windowHeight] tall whose bottom [imeInset] pixels are covered.
 */
internal fun sheetKeyboardLift(contentBottom: Int, windowHeight: Int, imeInset: Int): Int {
    if (imeInset <= 0) return 0
    return (contentBottom - (windowHeight - imeInset)).coerceAtLeast(0)
}

/** Intermediate IME frames remain valid while visibility already names the closing target. */
internal fun animatedKeyboardInset(raw: Int, visible: Boolean, animating: Boolean): Int =
    if (visible || animating) raw.coerceAtLeast(0) else 0

/** IME pixels the content must avoid after the native sheet's own lift. */
internal fun modalSurfaceKeyboardInset(
    imeInset: Int,
    presentation: Int,
    interactiveSheet: Boolean,
    sheetLift: Int,
    containedSheet: Boolean = false,
): Int = when {
    imeInset <= 0 -> 0
    presentation != 3 -> imeInset
    // A contained sheet never moves: its content avoids the whole IME.
    containedSheet -> imeInset
    interactiveSheet -> (imeInset - sheetLift.coerceAtLeast(0)).coerceAtLeast(0)
    else -> 0
}

internal fun blocksModalDismissal(dismissible: Boolean): Boolean = !dismissible

/**
 * Height a bottom sheet's percentage snap points resolve against
 * (@gorhom/bottom-sheet: the container minus its top safe-area inset).
 *
 * An edge-to-edge sheet window spans the whole [windowHeight]: its snap base
 * is the window minus the top inset, and the sheet reaches the screen bottom
 * behind the navigation bar. A fitted (base) sheet window is laid out between
 * the system bars, so its base is the window minus the top and bottom bar
 * insets and the sheet rests on the navigation bar; the top inset is never
 * subtracted twice. Once the window is laid out, [laidOutContainerHeight]
 * (the real container) replaces the pre-layout window estimate. Since 1.34
 * every BottomSheet window is edge to edge ([modalWindowEdgeToEdge]).
 */
internal fun sheetAvailableHeight(
    laidOutContainerHeight: Int?,
    windowHeight: Int,
    topInset: Int,
    bottomInset: Int,
    edgeToEdge: Boolean,
): Int {
    val container = laidOutContainerHeight?.takeIf { it > 0 }
        ?: if (edgeToEdge) windowHeight else windowHeight - topInset - bottomInset
    return (container - if (edgeToEdge) topInset else 0).coerceAtLeast(1)
}

/**
 * Whether a modal window draws under the system bars. A BottomSheet window
 * (presentation 3) always does: React Native's @gorhom sheet lives in the
 * edge-to-edge root, so its backdrop covers the status and navigation bars
 * and the sheet reaches the screen bottom (its content receives the bottom
 * inset). Other presentations fit the bars unless declared translucent.
 */
internal fun modalWindowEdgeToEdge(
    presentation: Int,
    statusBarTranslucent: Boolean,
    navigationBarTranslucent: Boolean,
): Boolean = presentation == 3 || statusBarTranslucent || navigationBarTranslucent

/** The navigation bar a modal window draws, see [modalNavigationBarStyle]. */
internal data class ModalNavigationBarStyle(
    val color: Int,
    val contrastEnforced: Boolean,
    val lightAppearance: Boolean,
)

/**
 * React Native's Modal navigation bar. A `navigationBarTranslucent` modal
 * goes edge to edge like RN's `WindowUtil.enableEdgeToEdge`: a transparent
 * bar the system scrims (contrast enforced, API 29+), or RN's translucent
 * light/dark colour before it, with icons that follow the app's light/dark
 * appearance. A fitted modal paints the app's window background behind the
 * bar instead of the Dialog theme's black. Light icons need API 26; below
 * it a light bar would hide them, so the dark colour is kept.
 *
 * A BottomSheet ([sheet]) is the @gorhom sheet inside React Native's edge-to-
 * edge root, whose window does not enforce navigation bar contrast: the sheet
 * surface shows through the transparent bar with no system scrim (Android
 * 10–14 drew a near-white / near-black scrim over the sheet bottom).
 */
internal fun modalNavigationBarStyle(
    sdkInt: Int,
    translucent: Boolean,
    lightAppearance: Boolean,
    windowBackground: Int,
    sheet: Boolean = false,
    authoredColor: Int? = null,
): ModalNavigationBarStyle {
    if (authoredColor != null) {
        // Modal `navigationBarColor`: that colour, no scrim, buttons by contrast.
        return ModalNavigationBarStyle(
            color = authoredColor,
            contrastEnforced = false,
            lightAppearance = sdkInt >= Build.VERSION_CODES.O && isLightNavigationBarColor(authoredColor),
        )
    }
    val light = lightAppearance && sdkInt >= Build.VERSION_CODES.O
    val color = when {
        translucent && sdkInt >= Build.VERSION_CODES.Q -> Color.TRANSPARENT
        translucent && light -> MODAL_LIGHT_NAVIGATION_BAR
        translucent -> MODAL_DARK_NAVIGATION_BAR
        !light && lightAppearance -> MODAL_DARK_NAVIGATION_BAR
        else -> windowBackground
    }
    return ModalNavigationBarStyle(
        color = color,
        contrastEnforced = translucent && !sheet,
        lightAppearance = light,
    )
}

/**
 * A modal whose content draws under a transparent navigation bar (edge to
 * edge, Android 10+) gives its buttons the style of the StatusBar declared
 * inside it: an always-dark editor in the light theme gets light buttons. An opaque or
 * scrimmed bar is painted in the theme's colour, so its buttons keep the
 * theme's appearance.
 */
internal fun modalNavigationBarLightAppearance(
    sdkInt: Int,
    edgeToEdge: Boolean,
    authoredDarkIcons: Boolean?,
    themeDarkIcons: Boolean,
): Boolean = if (edgeToEdge && sdkInt >= Build.VERSION_CODES.Q) {
    useDarkNavigationBarIcons(authoredDarkIcons, themeDarkIcons)
} else {
    themeDarkIcons
}

/** True when [argb] is visible and light enough to need dark buttons. */
internal fun isLightNavigationBarColor(argb: Int): Boolean {
    if ((argb ushr 24) == 0) return false
    val r = (argb shr 16) and 0xFF
    val g = (argb shr 8) and 0xFF
    val b = argb and 0xFF
    return 0.299 * r + 0.587 * g + 0.114 * b > 160.0
}

/** RN `WindowUtil` LightNavigationBarColor / DarkNavigationBarColor. */
internal const val MODAL_LIGHT_NAVIGATION_BAR = 0xE6FFFFFF.toInt()
internal const val MODAL_DARK_NAVIGATION_BAR = 0x801B1B1B.toInt()

/**
 * The view a modal focuses when it opens without autoFocus: never an input
 * (focusing one shows its caret with no keyboard; RN focuses none).
 */
internal fun isModalInitialFocusCandidate(
    isInput: Boolean,
    focusable: Boolean,
    enabled: Boolean,
    visible: Boolean,
): Boolean = !isInput && focusable && enabled && visible

internal fun isPointOutsideModalChild(
    x: Float,
    y: Float,
    left: Int,
    top: Int,
    right: Int,
    bottom: Int,
): Boolean = x < left || x >= right || y < top || y >= bottom

/** True when ([x], [y]) hits none of the modal's top-level children ([left, top, right, bottom]). */
internal fun isPointOutsideModalChildren(x: Float, y: Float, children: List<IntArray>): Boolean =
    children.all { isPointOutsideModalChild(x, y, it[0], it[1], it[2], it[3]) }

/**
 * A mounted modal Dialog is on screen only while its decor is visible.
 * Older platforms answer `isShowing` from the `mShowing` field, which
 * `Dialog.hide()` leaves true (API 26 does), so a hidden, reusable window
 * looked presented: it was never shown again on reopen and its close
 * notified twice.
 */
internal val Dialog.isPresentedWindow: Boolean
    get() = isShowing && window?.peekDecorView()?.visibility == View.VISIBLE

internal class PamModalHost @JvmOverloads constructor(
    context: Context,
    attrs: AttributeSet? = null,
    defStyleAttr: Int = 0,
    private val onBackConsumed: (() -> Unit)? = null,
) : FrameLayout(context, attrs, defStyleAttr) {
    private val content = PamModalContent(context)
    private val handle = View(context)
    private var dialog: Dialog? = null
    private var dialogBackCallback: OnBackInvokedCallback? = null
    private var presentation = PRESENTATION_DIALOG
    private var desiredVisible = true
    private var animationType = ANIMATION_NONE
    private var backdropColor = Color.argb(82, 0, 0, 0)
    private var transparent = false
    private var hardwareAccelerated = false
    private var navigationBarTranslucent = false
    private var statusBarTranslucent = false
    private var allowSwipeDismissal = false
    private var focusKeyboard = false
    private var autoFocusKeyboardPending = false
    private val clearAutoFocusKeyboard = Runnable { finishAutoFocusKeyboard() }
    private var onRequestClose: (() -> Unit)? = null
    private var onShow: (() -> Unit)? = null
    private var onDismiss: (() -> Unit)? = null
    private var onOrientationChange: ((Int) -> Unit)? = null
    private var previousFocus: WeakReference<View>? = null
    private var lastOrientation: Int? = null
    private var dialogGeneration = 0L
    private var slideFadeAnimator: ValueAnimator? = null
    private val shared = PamModalSharedTransition(content)

    /** The window an unmounted Modal keeps on screen while its tags fly home. */
    private var sharedRemoval: Dialog? = null

    /**
     * Pictures of the content views, recorded by [prepareRemoval] while they
     * are still laid out, that an unmounted Modal plays its exit with.
     */
    private var removalGhosts: List<View>? = null

    /** The window an unmounted Modal keeps on screen while its regular exit plays. */
    private var removalExit: Dialog? = null
    private var removalExitObserver: LifecycleEventObserver? = null
    private val dropRemovalGhosts = Runnable { removalGhosts = null }
    private val finishRemovalExitNow = Runnable { removalExit?.let(::finishRemovalExit) }
    private var updateScheduled = false
    private var bottomSheetSnapPoints = listOf(0.5f, 0.9f)
    private var dynamicSheetSizing = false
    private var dynamicSheetHeight = 0
    private var bottomSheetIndex = 0
    private var bottomSheetDismissible = true
    private var bottomSheetBackdropDismiss = true
    private var bottomSheetHandleVisible = true
    private var bottomSheetDragEnabled = true
    private var bottomSheetCornerRadius = 20f
    private var bottomSheetKeyboardBehavior = KEYBOARD_INTERACTIVE
    private var bottomSheetKeyboardInset = 0
    private var sheetKeyboardTranslation = 0f
    private var sheetImeAnimating = false
    private var surfaceKeyboardInset = 0
    private val surfaceKeyboardListeners = LinkedHashSet<(Int, Boolean) -> Unit>()

    /**
     * The IME of this modal's window that its content still has to avoid,
     * in pixels from the window bottom (0 when hidden), and whether it comes
     * from a running IME animation frame. KeyboardAvoidingViews inside the
     * modal read it instead of the covered activity window, which never sees
     * this window's keyboard.
     */
    internal var onSurfaceKeyboardInset: ((Int, Boolean) -> Unit)? = null
    internal var onKeyboardVisibility: ((Boolean) -> Unit)? = null
    /** Settled IME height in px over this modal's window (0 when hidden); never per frame. */
    internal var onKeyboardHeight: ((Int) -> Unit)? = null
    private var publishedKeyboardHeight = -1
    private var legacyKeyboardVisibility: PamLegacyImeObserver? = null
    private var keyboardVisibilityActive = true
    private var keyboardWindowFocusListener: android.view.ViewTreeObserver.OnWindowFocusChangeListener? = null

    internal fun setKeyboardVisibilityActive(active: Boolean) {
        keyboardVisibilityActive = active
        if (!active) {
            legacyKeyboardVisibility?.close()
            legacyKeyboardVisibility = null
            onKeyboardVisibility?.invoke(false)
        } else {
            dialog?.let {
                observeLegacyKeyboardVisibility(it)
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                    val decor = it.window?.decorView
                    onKeyboardVisibility?.invoke(desiredVisible && decor?.hasWindowFocus() == true &&
                        ViewCompat.getRootWindowInsets(decor)?.isVisible(WindowInsetsCompat.Type.ime()) == true)
                }
            }
        }
    }

    private fun observeLegacyKeyboardVisibility(modal: Dialog) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R || !keyboardVisibilityActive || legacyKeyboardVisibility != null) return
        val decor = modal.window?.decorView ?: return
        legacyKeyboardVisibility = PamLegacyImeObserver(decor, { desiredVisible }) { inset ->
            publishKeyboardHeight(if (desiredVisible) inset else 0)
            onKeyboardVisibility?.invoke(desiredVisible && inset > 0)
        }
    }
    private var lastSheetHeight = 0
    private var lastBaseSheetHeight = 0
    private var sheetAvailableViewportHeight = 0
    private val backdropDrawable = android.graphics.drawable.ColorDrawable(Color.TRANSPARENT)
    private var backdropAnimator: android.animation.ValueAnimator? = null
    private var onBottomSheetChange: ((Int, Float) -> Unit)? = null
    private var onBottomSheetDismiss: (() -> Unit)? = null
    private var dragStartY = 0f
    private var dragActive = false
    private var dragFromHandle = false
    private var dragScrollChain: List<View> = emptyList()
    /** Views under the finger that may own a downward drag (a vertical pan, a canvas). */
    private var dragOwners: List<View> = emptyList()
    private var modalBackdropPressed = false
    private var dragVelocity: VelocityTracker? = null

    /** Container the current sheet size was resolved against (0 = pre-layout estimate). */
    private var sheetLayoutContainerHeight = 0
    private var sheetLayoutContainerWidth = 0

    private val updateRunnable = Runnable {
        updateScheduled = false
        updateDialog()
    }

    private val mainHandler = android.os.Handler(android.os.Looper.getMainLooper())

    private val destroyDetachedDialog = Runnable {
        if (!isAttachedToWindow) destroyDialog(notify = false)
    }

    init {
        visibility = View.INVISIBLE
        // The window's first traversal focuses the first view focusable in
        // touch mode: without this the first input took it (blinking caret,
        // no keyboard) in a modal that never asked for focus. An input still
        // focuses on tap or autoFocus; the container holds the idle focus.
        content.isFocusable = true
        content.isFocusableInTouchMode = true
        content.clipChildren = false
        content.clipToPadding = false
        content.addOnLayoutChangeListener { _, _, _, _, _, _, _, _, _ ->
            val shown = dialog?.takeIf { it.isPresentedWindow }
            if (shown != null) {
                dispatchOrientation(force = false)
                // The first presentation is sized before its window exists;
                // re-resolve the snap point against the laid-out container
                // (and after rotation or split screen) within this same
                // traversal, before anything is drawn. IME-driven height
                // changes keep their keyboard behavior.
                if (
                    presentation == PRESENTATION_SHEET &&
                    content.height > 0 &&
                    (sheetLayoutContainerHeight == 0 || content.width != sheetLayoutContainerWidth)
                ) {
                    applyWindowLayout(shown)
                }
            }
            updateBottomSheetChrome()
        }
        handle.background = GradientDrawable().apply {
            shape = GradientDrawable.RECTANGLE
            cornerRadius = dp(2f)
            setColor(Color.argb(112, 120, 120, 128))
        }
        content.addView(
            handle,
            FrameLayout.LayoutParams(dp(36f).toInt(), dp(4f).toInt()),
        )
        content.observeMotion = ::onModalMotion
    }

    fun insert(view: View, index: Int) {
        val contentCount = content.childCount - 1
        content.addView(view, index.coerceIn(0, contentCount))
        handle.bringToFront()
        updateBottomSheetChrome()
    }

    private fun edgeToEdgeWindow(): Boolean =
        modalWindowEdgeToEdge(presentation, statusBarTranslucent, navigationBarTranslucent)

    internal fun usesWindowSizedContent(): Boolean = presentation != 2 && presentation != 3

    /** The dialog owns the detent even when the engine emits a new window-sized frame. */
    internal fun sheetChildLayoutParams(): FrameLayout.LayoutParams? =
        if (presentation == PRESENTATION_SHEET && lastSheetHeight > 0) {
            modalChildLayoutParams(presentation, lastSheetHeight)
        } else null

    fun setPresentation(value: Int) {
        if (presentation == value) return
        presentation = value
        dialog?.let {
            applyDismissPolicy(it)
            applyWindowConfiguration(it)
            applyWindowLayout(it)
        }
    }

    fun setVisible(value: Boolean) {
        if (desiredVisible == value && dialog?.isPresentedWindow == value) return
        desiredVisible = value
        scheduleUpdate()
    }

    fun setAnimationType(value: Int) {
        animationType = value.coerceIn(ANIMATION_NONE, ANIMATION_SLIDE_FADE)
    }

    fun setBackdropColor(color: Int) {
        backdropColor = color
        applyBackdrop()
    }

    fun setTransparent(value: Boolean) {
        transparent = value
        applyBackdrop()
    }

    fun setHardwareAccelerated(value: Boolean) {
        hardwareAccelerated = value
        dialog?.let(::applyWindowConfiguration)
    }

    private var navigationBarColor: Int? = null

    fun setNavigationBarColor(value: Int?) {
        if (navigationBarColor == value) return
        navigationBarColor = value
        dialog?.let(::applyNavigationBar)
    }

    fun setNavigationBarTranslucent(value: Boolean) {
        navigationBarTranslucent = value
        dialog?.let(::applyWindowConfiguration)
    }

    fun setStatusBarTranslucent(value: Boolean) {
        statusBarTranslucent = value
        dialog?.let(::applyWindowConfiguration)
    }

    fun setAllowSwipeDismissal(value: Boolean) {
        allowSwipeDismissal = value
    }

    fun setBottomSheetSnapPoints(points: List<Float>) {
        if (points.isEmpty()) {
            // Dynamic sizing: the engine lays the content out at its fitted
            // height (safe-area inset included); the sheet follows it.
            if (!dynamicSheetSizing) {
                dynamicSheetSizing = true
                bottomSheetIndex = 0
                dialog?.let(::applyWindowLayout)
            }
            return
        }
        dynamicSheetSizing = false
        dynamicSheetHeight = 0
        bottomSheetSnapPoints = points
            .map { it.coerceIn(0.05f, 1f) }
            .distinct()
            .sorted()
            .take(16)
        bottomSheetIndex = bottomSheetIndex.coerceIn(0, bottomSheetSnapPoints.lastIndex)
        dialog?.let(::applyWindowLayout)
    }

    internal fun usesDynamicSheetSizing(): Boolean =
        presentation == PRESENTATION_SHEET && dynamicSheetSizing

    /** Engine height (px) of a dynamically sized sheet's content. */
    internal fun setDynamicSheetContentHeight(height: Int) {
        if (!usesDynamicSheetSizing() || height <= 0 || kotlin.math.abs(height - dynamicSheetHeight) <= 1) return
        dynamicSheetHeight = height
        // Drag and dismissal resolve the single detent as a fraction.
        val available = sheetAvailableViewportHeight.takeIf { it > 0 } ?: resources.displayMetrics.heightPixels
        bottomSheetSnapPoints = listOf((height.toFloat() / available).coerceIn(0.05f, 1f))
        bottomSheetIndex = 0
        dialog?.let(::applyWindowLayout)
    }

    fun setBottomSheetIndex(value: Int, notify: Boolean = false) {
        val next = value.coerceIn(0, bottomSheetSnapPoints.lastIndex)
        if (bottomSheetIndex == next) return
        bottomSheetIndex = next
        dialog?.let(::applyWindowLayout)
        if (notify) onBottomSheetChange?.invoke(next, bottomSheetSnapPoints[next])
    }

    fun setBottomSheetDismissible(value: Boolean) {
        bottomSheetDismissible = value
        dialog?.let(::applyDismissPolicy)
    }

    fun setBottomSheetBackdropDismiss(value: Boolean) {
        bottomSheetBackdropDismiss = value
    }

    fun setBottomSheetHandleVisible(value: Boolean) {
        bottomSheetHandleVisible = value
        updateBottomSheetChrome()
    }

    fun setBottomSheetDragEnabled(value: Boolean) {
        bottomSheetDragEnabled = value
    }

    fun setBottomSheetCornerRadius(value: Float) {
        bottomSheetCornerRadius = value.coerceIn(0f, 128f)
        updateBottomSheetChrome()
    }

    /**
     * The StatusBar a modal's content declares. It is kept, not only applied:
     * the StatusBar node commits before the Dialog exists, and every window
     * configuration (setDecorFitsSystemWindows) resets the bar icons to
     * the app theme's, so it is re-applied after each one.
     */
    private var statusBarConfig: ModalStatusBar? = null

    private data class ModalStatusBar(
        val color: Int,
        val useDarkIcons: Boolean,
        val hidden: Boolean,
        val translucent: Boolean,
        val navigationBarHidden: Boolean,
        /** Style of the StatusBar declared inside this modal (null: none). */
        val navigationDarkIcons: Boolean?,
    )

    fun applyStatusBar(
        color: Int,
        useDarkIcons: Boolean,
        hidden: Boolean,
        translucent: Boolean,
        navigationBarHidden: Boolean = false,
        navigationDarkIcons: Boolean? = null,
    ) {
        statusBarConfig = ModalStatusBar(
            color,
            useDarkIcons,
            hidden,
            translucent,
            navigationBarHidden,
            navigationDarkIcons,
        )
        dialog?.let {
            applyStoredStatusBar(it)
            applyNavigationBar(it)
        }
    }

    /**
     * The Dialog theme gives a modal window a black navigation bar with light
     * icons whatever the app's appearance; RN's Modal follows the app's
     * light/dark (see [modalNavigationBarStyle]) and the declared
     * `navigationBarHidden`. Re-applied after each window configuration.
     */
    @Suppress("DEPRECATION")
    private fun applyNavigationBar(modal: Dialog) {
        val window = modal.window ?: return
        val dark = PamAppearance.isDark(context)
        val style = modalNavigationBarStyle(
            sdkInt = Build.VERSION.SDK_INT,
            // An edge-to-edge window (either bar translucent, or a bottom
            // sheet) draws its content under the navigation bar too.
            translucent = edgeToEdgeWindow(),
            lightAppearance = modalNavigationBarLightAppearance(
                sdkInt = Build.VERSION.SDK_INT,
                edgeToEdge = edgeToEdgeWindow(),
                authoredDarkIcons = statusBarConfig?.navigationDarkIcons,
                themeDarkIcons = PamAppearance.bool(context, R.bool.pam_light_navigation_bar, dark),
            ),
            windowBackground = PamAppearance.color(context, R.color.pam_window_background, dark),
            sheet = presentation == PRESENTATION_SHEET,
            authoredColor = navigationBarColor,
        )
        // Painted over the content where the bar is (Android 7-14), not with
        // the deprecated Window.setNavigationBarColor.
        PamSystemBarBands.of(window)?.navigationColor = style.color
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            window.isNavigationBarContrastEnforced = style.contrastEnforced
        }
        val controller = WindowCompat.getInsetsController(window, window.decorView)
        controller.isAppearanceLightNavigationBars = style.lightAppearance
        if (statusBarConfig?.navigationBarHidden == true) {
            controller.systemBarsBehavior =
                androidx.core.view.WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE
            controller.hide(WindowInsetsCompat.Type.navigationBars())
        } else {
            controller.show(WindowInsetsCompat.Type.navigationBars())
        }
    }

    @Suppress("DEPRECATION")
    private fun applyStoredStatusBar(modal: Dialog) {
        val config = statusBarConfig ?: return
        val window = modal.window ?: return
        // A statusBarTranslucent modal or a bottom sheet keeps its
        // transparent bar (its backdrop/content draws under it); only the
        // icons follow the StatusBar.
        PamSystemBarBands.of(window)?.statusColor =
            if (!config.translucent && !edgeToEdgeWindow()) config.color else Color.TRANSPARENT
        val controller = WindowCompat.getInsetsController(window, window.decorView)
        controller.isAppearanceLightStatusBars = config.useDarkIcons
        if (config.hidden) {
            controller.hide(androidx.core.view.WindowInsetsCompat.Type.statusBars())
        } else {
            controller.show(androidx.core.view.WindowInsetsCompat.Type.statusBars())
        }
    }

    fun setBottomSheetKeyboardBehavior(value: Int) {
        bottomSheetKeyboardBehavior = value.coerceIn(KEYBOARD_INTERACTIVE, KEYBOARD_CONTAIN)
        dialog?.let(::applyWindowConfiguration)
    }

    fun setBottomSheetCallbacks(
        onChange: ((Int, Float) -> Unit)?,
        onDismiss: (() -> Unit)?,
    ) {
        onBottomSheetChange = onChange
        onBottomSheetDismiss = onDismiss
    }

    fun setFocusKeyboard(value: Boolean) {
        focusKeyboard = value
    }

    private var engineKeyboardAvoidance = false
    private val windowSpanningChildren = java.util.Collections.newSetFromMap(java.util.WeakHashMap<View, Boolean>())

    /** The renderer reports whether a dialog child's engine frame spans this modal. */
    internal fun markWindowSpanningChild(child: View, spans: Boolean): Boolean =
        if (spans) windowSpanningChildren.add(child) else windowSpanningChildren.remove(child)

    internal fun isDialogPresentation(): Boolean = presentation == PRESENTATION_DIALOG

    /**
     * A KeyboardAvoidingView of this modal avoids the IME through the engine
     * (resize/padding): the window must not resize for it too.
     */
    internal fun setEngineKeyboardAvoidance(value: Boolean) {
        if (engineKeyboardAvoidance == value) return
        engineKeyboardAvoidance = value
        dialog?.let(::applySoftInputMode)
    }

    /**
     * An `autoFocus` input is about to take focus in this window. The window
     * keeps `adjustNothing` (interactive sheets), so with an unspecified
     * soft-input state the system hides the IME whenever the window gains
     * focus, which discarded the keyboard requested for the input (Android
     * 11-12: the request raced the window-focus hide). Until the IME shows,
     * ask the system itself to show it for the focused editor on focus gain.
     */
    fun prepareAutoFocusKeyboard() {
        removeCallbacks(clearAutoFocusKeyboard)
        postDelayed(clearAutoFocusKeyboard, AUTO_FOCUS_KEYBOARD_WINDOW_MS)
        if (autoFocusKeyboardPending) return
        autoFocusKeyboardPending = true
        dialog?.let(::applyWindowConfiguration)
    }

    private fun finishAutoFocusKeyboard() {
        removeCallbacks(clearAutoFocusKeyboard)
        if (!autoFocusKeyboardPending) return
        autoFocusKeyboardPending = false
        dialog?.let(::applyWindowConfiguration)
    }

    fun setCallbacks(
        onRequestClose: (() -> Unit)?,
        onShow: (() -> Unit)?,
        onDismiss: (() -> Unit)?,
        onOrientationChange: ((Int) -> Unit)?,
    ) {
        this.onRequestClose = onRequestClose
        this.onShow = onShow
        this.onDismiss = onDismiss
        this.onOrientationChange = onOrientationChange
        if (onOrientationChange != null && dialog?.isPresentedWindow == true) {
            dispatchOrientation(force = lastOrientation == null)
        }
    }

    fun close() {
        desiredVisible = false
        mainHandler.removeCallbacks(destroyDetachedDialog)
        mainHandler.removeCallbacks(dropRemovalGhosts)
        removeCallbacks(updateRunnable)
        updateScheduled = false
        val ghosts = removalGhosts
        removalGhosts = null
        if (ghosts == null || !startRemovalExit(ghosts)) {
            destroyDialog(notify = false)
            content.removeAllViews()
        }
        onRequestClose = null
        onShow = null
        onDismiss = null
        onOrientationChange = null
        onBottomSheetChange = null
        onBottomSheetDismiss = null
        dragVelocity?.recycle()
        dragVelocity = null
    }

    /** A sheet root's translation is the sheet's (drag, entrance, keyboard lift), never a KAV's. */
    internal fun ownsTranslationOf(view: View): Boolean =
        presentation == PRESENTATION_SHEET && view.parent === content

    fun isPresented(): Boolean = dialog?.isPresentedWindow == true

    /** Unmounted, its window still plays the exit (tests, diagnostics). */
    internal fun isExitingAfterRemoval(): Boolean = removalExit != null

    /**
     * Activity-level fallback for synthetic/OEM Back dispatch that reaches
     * both the dialog and its host activity. An open modal owns Back;
     * the activity must never pop its navigator or finish underneath it. A
     * modal the app has asked to present owns it too, from the commit: a
     * quick Back before its window appeared popped the screen behind it.
     * Once close was requested, a new Back may navigate during the exit.
     */
    fun consumeActivityBack(): Boolean {
        // Covered routes retain their attached modal and desired visibility
        // so it can reopen on return. They do not own the visible route's Back.
        if (routeCovered || !desiredVisible) return false
        if (!isPresented() && !(isAttachedToWindow && removalExit == null)) return false
        requestCloseFromBack()
        return true
    }

    override fun onAttachedToWindow() {
        super.onAttachedToWindow()
        mainHandler.removeCallbacks(destroyDetachedDialog)
        scheduleUpdate()
    }

    override fun onDetachedFromWindow() {
        removeCallbacks(updateRunnable)
        updateScheduled = false
        // A presented window survives a detach that is undone in the same
        // main-thread turn (the host re-attached elsewhere by one commit):
        // tearing it down there re-created the window and lost its focused
        // input and IME. A host that stays detached still closes its window.
        val activity = pamActivity()
        if (
            dialog?.isPresentedWindow == true &&
            activity != null &&
            !activity.isFinishing &&
            !activity.isDestroyed &&
            !activity.isChangingConfigurations
        ) {
            mainHandler.removeCallbacks(destroyDetachedDialog)
            mainHandler.post(destroyDetachedDialog)
        } else {
            destroyDialog(notify = false)
        }
        super.onDetachedFromWindow()
    }

    private fun scheduleUpdate() {
        if (!isAttachedToWindow || updateScheduled) return
        updateScheduled = true
        post(updateRunnable)
    }

    @Suppress("DEPRECATION")
    /** Its route is covered by a full-screen route or an inactive tab scene. */
    private var routeCovered = false

    /**
     * Hides the window while its route is covered and shows it again when the
     * route returns, keeping the sheet's state (iOS fades its lifted modal).
     */
    fun setRouteCovered(covered: Boolean) {
        if (routeCovered == covered) return
        routeCovered = covered
        if (covered) {
            dialog?.takeIf { it.isPresentedWindow }?.let(::hideWindow)
        } else if (desiredVisible && isAttachedToWindow) {
            updateDialog()
        }
    }

    private fun updateDialog() {
        if (!isAttachedToWindow || !desiredVisible) {
            dismiss(notify = true, animated = true)
            return
        }
        if (routeCovered) {
            dialog?.takeIf { it.isPresentedWindow }?.let(::hideWindow)
            return
        }
        val active = dialog
        if (active?.isPresentedWindow == true) {
            if (shared.running) {
                // Shown again while its tags flew home: it stays.
                shared.cancel()
                setHiddenWindowInput(active, hidden = false)
            }
            content.animate().cancel()
            content.alpha = 1f
            content.translationY = 0f
            applyWindowConfiguration(active)
            applyWindowLayout(active)
            return
        }
        if (active != null) {
            previousFocus = WeakReference(rootView.findFocus())
            val generation = ++dialogGeneration
            setHiddenWindowInput(active, hidden = false)
            active.show()
            if (dialogGeneration != generation || !desiredVisible) {
                hideWindow(active)
                return
            }
            applyWindowConfiguration(active)
            applyWindowLayout(active)
            animateEntrance()
            armSharedEntrance(active)
            dispatchOrientation(force = true)
            onShow?.invoke()
            focusModalContent(active)
            return
        }

        previousFocus = WeakReference(rootView.findFocus())
        val generation = ++dialogGeneration
        Dialog(context, R.style.Theme_PamNative_Modal).also { modal ->
            // Track the window before it is shown: a close()/removal that
            // runs while show() dispatches attach/focus callbacks must still
            // find and dismiss it, never leaving an orphan dimmed window.
            dialog = modal
            modal.requestWindowFeature(Window.FEATURE_NO_TITLE)
            (content.parent as? ViewGroup)?.removeView(content)
            modal.setContentView(content)
            pamActivity()?.observePamFocus(content)
            observeDialogIme(modal)
            applyDismissPolicy(modal)
            modal.setOnCancelListener {
                // Platform cancellation (legacy Back) closes this window only.
                pamActivity()?.suppressNextPamBack()
                requestClose()
            }
            modal.setOnKeyListener { _, keyCode, event ->
                val root = modal.window?.decorView
                if (pamActivity()?.consumeModalBackKey(event) == true) {
                    true
                } else if (keyCode == KeyEvent.KEYCODE_BACK && !desiredVisible) {
                    // The old dialog may still own window focus during its
                    // exit. A new Back belongs to the screen underneath it.
                    if (event.action == KeyEvent.ACTION_UP && !event.isCanceled) {
                        requestCloseFromBack(event)
                    }
                    true
                } else if (root != null && pamActivity()?.dispatchPamKey(root, event) == true) {
                    true
                } else if (keyCode != KeyEvent.KEYCODE_BACK) {
                    false
                } else {
                    // Own the whole Back gesture (down and up) so neither half
                    // reaches the activity's navigator below this window.
                    if (event.action == KeyEvent.ACTION_UP && !event.isCanceled) {
                        requestCloseFromBack(event)
                    }
                    true
                }
            }
            applyBackdrop()
            applyWindowConfiguration(modal)
            // Secure mode covers this window too, or a screenshot taken
            // while a Modal is open would show it over the blacked-out screen.
            hostActivity()?.let { PamSecureContent.follow(it, modal) }
            modal.show()
            if (dialog !== modal || dialogGeneration != generation || !desiredVisible) {
                modal.dismiss()
                if (dialog === modal) dialog = null
                return@also
            }
            registerDialogBackCallback(modal)
            modal.window?.let {
                PamSafeAreaInspector.attach(it, if (presentation == PRESENTATION_SHEET) "BottomSheet" else "Modal")
            }
            applyWindowConfiguration(modal)
            applyWindowLayout(modal)
            animateEntrance()
            armSharedEntrance(modal)
            dispatchOrientation(force = true)
            onShow?.invoke()
            focusModalContent(modal)
        }
    }

    /**
     * An interactive sheet's window keeps `adjustNothing`, so it must track
     * the IME itself. The insets are read on the dialog's decor view: a
     * window that fits system windows consumes them before they reach the
     * content (Android 11-14), which left the sheet behind the keyboard. The
     * covered activity window ignores this IME (see PamRootHost).
     */
    private fun observeDialogIme(modal: Dialog) {
        observeLegacyKeyboardVisibility(modal)
        val decor = modal.window?.decorView ?: return
        keyboardWindowFocusListener = android.view.ViewTreeObserver.OnWindowFocusChangeListener { focused ->
            if (!focused) onKeyboardVisibility?.invoke(false)
            else if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                onKeyboardVisibility?.invoke(desiredVisible && keyboardVisibilityActive &&
                    ViewCompat.getRootWindowInsets(decor)?.isVisible(WindowInsetsCompat.Type.ime()) == true)
            }
        }.also { decor.viewTreeObserver.addOnWindowFocusChangeListener(it) }
        ViewCompat.setOnApplyWindowInsetsListener(decor) { view, insets ->
            if (insets.isVisible(WindowInsetsCompat.Type.ime())) finishAutoFocusKeyboard()
            if (!sheetImeAnimating) {
                publishKeyboardHeight(rawKeyboardHeight(insets))
                updateSheetKeyboardInset(sheetKeyboardLiftFor(insets))
                publishSurfaceKeyboard(surfaceKeyboardInsetFor(insets), animating = false)
            }
            ViewCompat.onApplyWindowInsets(view, insets)
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            decor.setWindowInsetsAnimationCallback(
                object : android.view.WindowInsetsAnimation.Callback(
                    DISPATCH_MODE_CONTINUE_ON_SUBTREE,
                ) {
                    override fun onPrepare(animation: android.view.WindowInsetsAnimation) {
                        if (animation.typeMask and WindowInsets.Type.ime() != 0) {
                            sheetImeAnimating = true
                        }
                    }

                    override fun onProgress(
                        insets: WindowInsets,
                        running: MutableList<android.view.WindowInsetsAnimation>,
                    ): WindowInsets {
                        if (sheetImeAnimating && running.any { it.typeMask and WindowInsets.Type.ime() != 0 }) {
                            val frame = WindowInsetsCompat.toWindowInsetsCompat(insets, decor)
                            followSheetKeyboard(sheetKeyboardLiftFor(frame))
                            publishSurfaceKeyboard(surfaceKeyboardInsetFor(frame), animating = true)
                        }
                        return insets
                    }

                    override fun onEnd(animation: android.view.WindowInsetsAnimation) {
                        if (animation.typeMask and WindowInsets.Type.ime() == 0) return
                        sheetImeAnimating = false
                        val settled = ViewCompat.getRootWindowInsets(decor)
                        publishKeyboardHeight(settled?.let(::rawKeyboardHeight) ?: 0)
                        bottomSheetKeyboardInset = -1
                        updateSheetKeyboardInset(settled?.let(::sheetKeyboardLiftFor) ?: 0)
                        publishSurfaceKeyboard(
                            settled?.let(::surfaceKeyboardInsetFor) ?: 0,
                            animating = false,
                            force = true,
                        )
                    }
                },
            )
        }
    }

    /**
     * The part of this window's IME the modal content must avoid itself:
     * the whole IME over a full-screen or dialog modal; over an interactive
     * sheet only what the sheet's own lift leaves (nothing for a sheet that
     * rests on the window bottom); none for pan/resize sheets, whose window
     * already moves or shrinks with the IME.
     */
    private fun surfaceKeyboardInsetFor(insets: WindowInsetsCompat): Int {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            onKeyboardVisibility?.invoke(desiredVisible && insets.isVisible(WindowInsetsCompat.Type.ime()))
        }
        if (!desiredVisible) return 0
        val ime = animatedKeyboardInset(
            insets.getInsets(WindowInsetsCompat.Type.ime()).bottom,
            insets.isVisible(WindowInsetsCompat.Type.ime()), sheetImeAnimating,
        )
        return modalSurfaceKeyboardInset(
            imeInset = ime,
            presentation = presentation,
            interactiveSheet = usesInteractiveKeyboard(),
            sheetLift = when {
                !usesInteractiveKeyboard() -> 0
                sheetImeAnimating -> boundedInteractiveLift(sheetKeyboardLiftFor(insets))
                else -> sheetKeyboardLiftFor(insets)
            },
            containedSheet = presentation == PRESENTATION_SHEET &&
                bottomSheetKeyboardBehavior == KEYBOARD_CONTAIN,
        )
    }

    /** The whole IME over this modal's window, in px (0 when hidden or closing). */
    private fun rawKeyboardHeight(insets: WindowInsetsCompat): Int =
        if (desiredVisible && insets.isVisible(WindowInsetsCompat.Type.ime())) {
            insets.getInsets(WindowInsetsCompat.Type.ime()).bottom.coerceAtLeast(0)
        } else 0

    private fun publishKeyboardHeight(px: Int) {
        if (px == publishedKeyboardHeight) return
        publishedKeyboardHeight = px
        onKeyboardHeight?.invoke(px)
    }

    private fun publishSurfaceKeyboard(inset: Int, animating: Boolean, force: Boolean = false) {
        if (!force && inset == surfaceKeyboardInset && !animating) return
        surfaceKeyboardInset = inset
        onSurfaceKeyboardInset?.invoke(inset, animating)
        surfaceKeyboardListeners.toList().forEach { it(inset, animating) }
    }

    /** IME inset (px from the window bottom) last published for this modal's content. */
    internal fun currentSurfaceKeyboardInset(): Int = surfaceKeyboardInset

    /** Screen y of the bottom of this modal's window (its IME insets are measured from it). */
    internal fun windowBottomOnScreen(): Int? {
        val decor = dialog?.window?.decorView?.takeIf { it.isAttachedToWindow } ?: return null
        val location = IntArray(2)
        decor.getLocationOnScreen(location)
        return location[1] + decor.height
    }

    internal fun addSurfaceKeyboardListener(listener: (Int, Boolean) -> Unit): AutoCloseable {
        surfaceKeyboardListeners += listener
        listener(surfaceKeyboardInset, false)
        return AutoCloseable { surfaceKeyboardListeners -= listener }
    }

    private fun sheetKeyboardLiftFor(insets: WindowInsetsCompat): Int {
        val ime = animatedKeyboardInset(
            insets.getInsets(WindowInsetsCompat.Type.ime()).bottom,
            insets.isVisible(WindowInsetsCompat.Type.ime()), sheetImeAnimating,
        )
        val root = content.rootView ?: return 0
        if (root.height <= 0 || content.height <= 0) return 0
        val location = IntArray(2)
        content.getLocationInWindow(location)
        val contentBottom = location[1] - content.translationY.toInt() + content.height
        return sheetKeyboardLift(contentBottom, root.height, ime)
            .coerceAtMost(sheetAvailableViewportHeight.coerceAtLeast(0))
    }

    /** While the IME animates the sheet keeps its snap height and stops at the safe top edge. */
    private fun boundedInteractiveLift(lift: Int): Int = boundedSheetKeyboardLift(
        lift,
        sheetAvailableViewportHeight,
        lastBaseSheetHeight.takeIf { it > 0 } ?: lastSheetHeight,
    )

    private fun updateSheetKeyboardInset(lift: Int) {
        if (bottomSheetKeyboardInset == lift) return
        bottomSheetKeyboardInset = lift
        dialog?.let(::applyWindowLayout)
    }

    /** Moves the sheet with the IME frame by frame (gorhom `interactive`). */
    private fun followSheetKeyboard(lift: Int) {
        if (!usesInteractiveKeyboard()) return
        sheetKeyboardTranslation = -boundedInteractiveLift(lift.coerceAtLeast(0)).toFloat()
        if (backdropAnimator?.isRunning == true || dragActive) return
        (sheetChildren() + handle).forEach { view ->
            view.animate().cancel()
            view.translationY = sheetKeyboardTranslation
        }
    }

    private fun usesInteractiveKeyboard(): Boolean =
        presentation == PRESENTATION_SHEET && bottomSheetKeyboardBehavior == KEYBOARD_INTERACTIVE

    private fun focusModalContent(modal: Dialog) {
        content.post {
            // An auto-focused input that already took focus keeps it: moving
            // focus to the first focusable (a header button) would drop the
            // keyboard it is opening.
            if (dialog === modal && modal.isPresentedWindow && (focusKeyboard || content.findFocus().let { it == null || it === content })) {
                val focus = if (focusKeyboard) {
                    content.findFirstEditText()
                } else {
                    content.findFirstFocusable()
                }
                focus?.let {
                    focus.requestFocus()
                    if (focusKeyboard && focus is EditText) {
                        val keyboard = context.getSystemService(Context.INPUT_METHOD_SERVICE)
                            as? InputMethodManager
                        keyboard?.showSoftInput(focus, InputMethodManager.SHOW_IMPLICIT).also { if (android.os.Build.VERSION.SDK_INT >= 30) focus.windowInsetsController?.show(android.view.WindowInsets.Type.ime()) }
                    }
                }
            }
        }
    }

    private fun requestClose() {
        if (blocksModalDismissal(bottomSheetDismissible)) return
        // Every user dismissal of a sheet (swipe, Back, backdrop tap) is a
        // sheetDismiss: Back and the backdrop used to close the window
        // without telling PHP, so its bound state stayed open and the next
        // open request changed nothing.
        if (presentation == PRESENTATION_SHEET && desiredVisible) onBottomSheetDismiss?.invoke()
        desiredVisible = false
        val callback = onRequestClose
        if (callback != null) {
            callback()
            scheduleUpdate()
            return
        }
        dismiss(notify = true, animated = true)
    }

    private fun applyDismissPolicy(modal: Dialog) {
        val dismissible = !blocksModalDismissal(bottomSheetDismissible)
        modal.setCancelable(dismissible)
        // Sheets own their backdrop gesture inside PamModalContent. Dialog
        // windows have platform decor insets outside that content, so Android
        // itself must observe those touches and report them through onCancel.
        modal.setCanceledOnTouchOutside(
            presentation != PRESENTATION_SHEET && dismissible,
        )
    }

    private fun registerDialogBackCallback(modal: Dialog) {
        if (android.os.Build.VERSION.SDK_INT < android.os.Build.VERSION_CODES.TIRAMISU) {
            return
        }
        dialogBackCallback?.let {
            modal.onBackInvokedDispatcher.unregisterOnBackInvokedCallback(it)
        }
        dialogBackCallback = OnBackInvokedCallback { requestCloseFromBack() }.also { callback ->
            modal.onBackInvokedDispatcher.registerOnBackInvokedCallback(
                OnBackInvokedDispatcher.PRIORITY_OVERLAY,
                callback,
            )
        }
    }

    private fun unregisterDialogBackCallback(modal: Dialog) {
        if (android.os.Build.VERSION.SDK_INT < android.os.Build.VERSION_CODES.TIRAMISU) {
            return
        }
        dialogBackCallback?.let {
            modal.onBackInvokedDispatcher.unregisterOnBackInvokedCallback(it)
        }
        dialogBackCallback = null
    }

    private fun requestCloseFromBack(event: KeyEvent? = null) {
        if (routeCovered) return
        if (!desiredVisible) {
            pamActivity()?.dispatchBackFromClosingModal(event)
            return
        }
        if (hideVisibleKeyboard()) return
        onBackConsumed?.invoke()
        pamActivity()?.suppressNextPamBack(event)
        requestClose()
    }

    private fun pamActivity(): PamActivity? {
        var current: Context? = context
        while (current is ContextWrapper) {
            if (current is PamActivity) return current
            current = current.baseContext
        }
        return current as? PamActivity
    }

    private fun hostActivity(): android.app.Activity? {
        var current: Context? = context
        while (current is ContextWrapper) {
            if (current is android.app.Activity) return current
            current = current.baseContext
        }
        return null
    }

    private fun lifecycleOwner(): LifecycleOwner? = hostActivity() as? LifecycleOwner

    private fun hideVisibleKeyboard(): Boolean {
        if (android.os.Build.VERSION.SDK_INT < android.os.Build.VERSION_CODES.R) {
            return false
        }
        val focused = dialog?.currentFocus ?: return false
        val decor = dialog?.window?.decorView ?: return false
        if (decor.rootWindowInsets?.isVisible(WindowInsets.Type.ime()) != true) {
            return false
        }
        val keyboard = context.getSystemService(Context.INPUT_METHOD_SERVICE)
            as? InputMethodManager
        keyboard?.hideSoftInputFromWindow(focused.windowToken, 0)
        return true
    }

    @Suppress("DEPRECATION")
    private fun applySoftInputMode(modal: Dialog) {
        val adjustMode = modalSoftInputAdjustMode(
            focusKeyboard = focusKeyboard,
            presentation = presentation,
            bottomSheetKeyboardBehavior = bottomSheetKeyboardBehavior,
            engineAvoidsKeyboard = engineKeyboardAvoidance,
        )
        modal.window?.setSoftInputMode(
            adjustMode or
                if (focusKeyboard || autoFocusKeyboardPending) {
                    WindowManager.LayoutParams.SOFT_INPUT_STATE_ALWAYS_VISIBLE
                } else {
                    WindowManager.LayoutParams.SOFT_INPUT_STATE_UNSPECIFIED
                },
        )
    }

    private fun applyWindowConfiguration(modal: Dialog) {
        modal.window?.apply {
            setBackgroundDrawable(ColorDrawable(Color.TRANSPARENT))
            setFormat(PixelFormat.TRANSLUCENT)
            decorView.setBackgroundColor(Color.TRANSPARENT)
            clearFlags(WindowManager.LayoutParams.FLAG_DIM_BEHIND)
            attributes = attributes.apply { dimAmount = 0f }
            applySoftInputMode(modal)
            setGravity(
                if (presentation == PRESENTATION_SHEET) {
                    Gravity.BOTTOM
                } else {
                    Gravity.CENTER
                },
            )
            if (hardwareAccelerated) {
                addFlags(WindowManager.LayoutParams.FLAG_HARDWARE_ACCELERATED)
            } else {
                clearFlags(WindowManager.LayoutParams.FLAG_HARDWARE_ACCELERATED)
            }
            val edgeToEdge = edgeToEdgeWindow()
            if (edgeToEdge) {
                // WindowCompat.enableEdgeToEdge without its deprecated colour
                // setters: Theme.PamNative.Modal keeps both bars transparent
                // and PamSystemBarBands paints what a modal asks for.
                WindowCompat.setDecorFitsSystemWindows(this, false)
                PamSystemBarBands.of(this)?.statusColor = Color.TRANSPARENT
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                    isStatusBarContrastEnforced = false
                    isNavigationBarContrastEnforced = false
                }
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                    attributes = attributes.apply {
                        layoutInDisplayCutoutMode =
                            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                                WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_ALWAYS
                            } else {
                                WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_SHORT_EDGES
                            }
                    }
                }
            } else {
                WindowCompat.setDecorFitsSystemWindows(this, true)
            }
        }
        applyStoredStatusBar(modal)
        applyNavigationBar(modal)
        applyBackdrop()
    }

    private fun applyWindowLayout(modal: Dialog) {
        val laidOut = content.height.takeIf { it > 0 }
        sheetLayoutContainerHeight = laidOut ?: 0
        sheetLayoutContainerWidth = if (laidOut != null) content.width else 0
        val availableHeight = if (presentation == PRESENTATION_SHEET) {
            val insets = sheetSystemBarInsets()
            sheetAvailableHeight(
                laidOutContainerHeight = laidOut,
                windowHeight = rootView.height.takeIf { it > 0 }
                    ?: modal.window?.decorView?.height?.takeIf { it > 0 }
                    ?: resources.displayMetrics.heightPixels,
                topInset = insets.top,
                bottomInset = insets.bottom,
                edgeToEdge = edgeToEdgeWindow(),
            )
        } else {
            resources.displayMetrics.heightPixels
        }
        sheetAvailableViewportHeight = availableHeight
        val baseSheetHeight = if (dynamicSheetSizing && dynamicSheetHeight > 0) {
            dynamicSheetHeight.coerceIn(1, availableHeight)
        } else {
            (availableHeight * bottomSheetSnapPoints[bottomSheetIndex]).toInt()
        }
            .coerceAtLeast(1)
        val (sheetHeight, keyboardTranslation) = if (
            presentation == PRESENTATION_SHEET &&
            bottomSheetKeyboardBehavior == KEYBOARD_INTERACTIVE
        ) {
            if (sheetImeAnimating) {
                // The IME frames own the translation (followSheetKeyboard);
                // the settled layout below applies once the animation ends.
                (lastSheetHeight.takeIf { it > 0 } ?: baseSheetHeight) to sheetKeyboardTranslation
            } else {
                interactiveSheetKeyboardLayout(
                    baseHeight = baseSheetHeight,
                    availableHeight = availableHeight,
                    keyboardLift = bottomSheetKeyboardInset,
                )
            }
        } else {
            baseSheetHeight to 0f
        }
        lastSheetHeight = sheetHeight
        lastBaseSheetHeight = baseSheetHeight
        val sheetAnimating = presentation == PRESENTATION_SHEET && backdropAnimator?.isRunning == true
        // Between the entrance's offscreen start and its posted slide, a
        // relayout (insets, dynamic height) must not draw the sheet at rest.
        val entrancePending = presentation == PRESENTATION_SHEET && sheetEntranceOffset != null
        sheetKeyboardTranslation = keyboardTranslation
        repeat(content.childCount) { index ->
            val child = content.getChildAt(index)
            if (child === handle) return@repeat
            // Full-screen content is placed by the renderer from its engine
            // frames (windowSizedModalChildPlacement): forcing MATCH_PARENT
            // here stretched a short bottom-anchored child over the window.
            if (usesWindowSizedContent()) return@repeat
            // A dialog child whose frame spans the whole modal (a full-window
            // backdrop + KeyboardAvoidingView) fills it: wrapped and centered,
            // it shrank with its keyboard-padded content and slid down by
            // half the IME.
            if (presentation == PRESENTATION_DIALOG && child in windowSpanningChildren) {
                setModalChildLayoutParams(
                    child,
                    FrameLayout.LayoutParams(
                        ViewGroup.LayoutParams.MATCH_PARENT,
                        ViewGroup.LayoutParams.MATCH_PARENT,
                    ),
                )
                return@repeat
            }
            if (presentation == PRESENTATION_DIALOG) {
                // The card keeps the engine's size (width, padding, max-width
                // included) and is centred. WRAP_CONTENT re-measured it from
                // its children: a 320 dp card with 24 dp padding shrank to
                // 272 dp and ellipsized its action labels ("C...").
                setModalChildLayoutParams(child, dialogChildLayoutParams(child.layoutParams))
                return@repeat
            }
            setModalChildLayoutParams(child, modalChildLayoutParams(presentation, sheetHeight))
            if (entrancePending) child.translationY = sheetEntranceOffset!!
            else if (!sheetAnimating) child.translationY = keyboardTranslation
        }
        if (entrancePending) handle.translationY = sheetEntranceOffset!!
        else if (!sheetAnimating) handle.translationY = keyboardTranslation
        modal.window?.let { window ->
            // Re-applying identical window attributes requests a layout; done
            // from the layout listener that is a second pass and a late frame.
            val attributes = window.attributes
            if (
                attributes.width != ViewGroup.LayoutParams.MATCH_PARENT ||
                attributes.height != ViewGroup.LayoutParams.MATCH_PARENT
            ) {
                window.setLayout(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
            }
        }
        updateBottomSheetChrome()
    }

    /**
     * Assigns [params] only when they change: this runs from the content's
     * layout listener, and a redundant assignment requests a layout during
     * layout ("requestLayout() improperly called"), which Android defers to
     * the next frame - a visible size jump while a sheet opens.
     */
    private fun setModalChildLayoutParams(child: View, params: FrameLayout.LayoutParams) {
        val current = child.layoutParams as? FrameLayout.LayoutParams
        if (
            current != null &&
            current.width == params.width &&
            current.height == params.height &&
            current.gravity == params.gravity &&
            current.leftMargin == params.leftMargin &&
            current.topMargin == params.topMargin &&
            current.rightMargin == params.rightMargin &&
            current.bottomMargin == params.bottomMargin
        ) {
            return
        }
        child.layoutParams = params
    }

    /**
     * System-bar and cutout insets of the window the sheet covers. The
     * dialog's own insets exist only after it is attached; until then the
     * covered activity window reports the same edges.
     */
    private fun sheetSystemBarInsets(): androidx.core.graphics.Insets {
        val source = content.rootWindowInsets ?: rootWindowInsets
        return source?.let {
            dev.pam.nativeapp.windowSafeInsets(context, WindowInsetsCompat.toWindowInsetsCompat(it))
        } ?: androidx.core.graphics.Insets.NONE
    }

    private fun onModalMotion(event: MotionEvent) {
        if (presentation != PRESENTATION_SHEET) {
            // Layout-only wrappers are flattened, so the modal's content can
            // arrive as several siblings (a backdrop Pressable and the panel
            // below it): a touch is outside only when it hits none of them.
            val modalChildren = sheetChildren()
            if (modalChildren.isEmpty()) return
            val outside = isPointOutsideModalChildren(
                event.x,
                event.y,
                modalChildren.filter { it.visibility == View.VISIBLE }
                    .map { intArrayOf(it.left, it.top, it.right, it.bottom) },
            )
            when (event.actionMasked) {
                MotionEvent.ACTION_DOWN -> modalBackdropPressed = outside
                MotionEvent.ACTION_UP -> {
                    val shouldDismiss = modalBackdropPressed && outside
                    modalBackdropPressed = false
                    if (shouldDismiss) requestClose()
                }
                MotionEvent.ACTION_CANCEL -> modalBackdropPressed = false
            }
            return
        }
        val sheet = sheetChild() ?: return
        // Where the sheet is drawn: above the keyboard while the IME is up,
        // so a tap on its upper part is not taken for a backdrop tap.
        val sheetTop = (content.height - sheet.height + sheetKeyboardTranslation).toInt()
        when (event.actionMasked) {
            MotionEvent.ACTION_DOWN -> {
                dragStartY = event.y
                dragFromHandle = event.y in sheetTop.toFloat()..(sheetTop + dp(44f))
                // Like gorhom/react-native-bottom-sheet: a drag that starts on
                // a nested scrollable only moves the sheet once that
                // scrollable is at its top. Resolve the chain under the finger
                // now; the sheet's direct child is rarely the scroller.
                dragScrollChain = verticalScrollChainAt(content, event.x, event.y)
                dragOwners = PamGestureArbiter.candidatesAt(content, event.x, event.y)
                dragActive = false
                dragVelocity?.recycle()
                dragVelocity = VelocityTracker.obtain().also { it.addMovement(event) }
            }
            MotionEvent.ACTION_MOVE -> {
                dragVelocity?.addMovement(event)
                val delta = event.y - dragStartY
                if (
                    bottomSheetDragEnabled &&
                    !dragActive &&
                    kotlin.math.abs(delta) >= dp(8f) &&
                    (
                        dragFromHandle ||
                            delta > 0 &&
                            !sheet.canScrollVertically(-1) &&
                            dragScrollChain.none { it.canScrollVertically(-1) } &&
                            // A vertical pan or a drawing surface under the
                            // finger keeps the drag: the sheet would move with it.
                            PamGestureArbiter.ownership(
                                dragOwners,
                                horizontal = false,
                                fingerSign = 1,
                                navigation = false,
                            ) < PamGestureArbiter.DIRECTIONAL
                        )
                ) {
                    dragActive = true
                }
                if (dragActive) {
                    val translation = (sheetKeyboardTranslation + delta).coerceAtLeast(
                        -(content.height - sheet.height).toFloat(),
                    )
                    sheetChildren().forEach { it.translationY = translation }
                    handle.translationY = translation
                }
            }
            MotionEvent.ACTION_UP, MotionEvent.ACTION_CANCEL -> {
                dragVelocity?.addMovement(event)
                dragVelocity?.computeCurrentVelocity(1_000)
                val velocityY = dragVelocity?.yVelocity ?: 0f
                val delta = event.y - dragStartY
                if (dragActive && event.actionMasked != MotionEvent.ACTION_CANCEL) {
                    settleBottomSheet(delta, velocityY)
                } else {
                    resetSheetTranslation()
                    if (
                        event.actionMasked == MotionEvent.ACTION_UP &&
                        event.y < sheetTop &&
                        bottomSheetBackdropDismiss
                    ) {
                        requestClose()
                    }
                }
                dragVelocity?.recycle()
                dragVelocity = null
                dragActive = false
                dragScrollChain = emptyList()
                dragOwners = emptyList()
            }
        }
    }

    private fun settleBottomSheet(delta: Float, velocityY: Float) {
        val height = content.height.coerceAtLeast(1)
        val current = bottomSheetSnapPoints[bottomSheetIndex]
        val projected = current - (delta + velocityY * 0.12f) / height
        if (
            bottomSheetDismissible &&
            bottomSheetIndex == 0 &&
            projected < bottomSheetSnapPoints.first() * 0.55f
        ) {
            requestClose()
            return
        }
        val next = bottomSheetSnapPoints.indices.minByOrNull { index ->
            kotlin.math.abs(bottomSheetSnapPoints[index] - projected)
        } ?: bottomSheetIndex
        bottomSheetIndex = next
        dialog?.let(::applyWindowLayout)
        resetSheetTranslation()
        onBottomSheetChange?.invoke(next, bottomSheetSnapPoints[next])
    }

    private fun resetSheetTranslation() {
        val keyboardTranslation = if (
            presentation == PRESENTATION_SHEET &&
            bottomSheetKeyboardBehavior == KEYBOARD_INTERACTIVE
        ) {
            -bottomSheetKeyboardInset.coerceAtLeast(0).toFloat()
        } else {
            0f
        }
        sheetChildren().forEach { child ->
            child.animate().translationY(keyboardTranslation).setDuration(180L).start()
        }
        handle.animate().translationY(keyboardTranslation).setDuration(180L).start()
    }

    private fun sheetChildren(): List<View> =
        buildList {
            repeat(content.childCount) { index ->
                content.getChildAt(index).takeIf { it !== handle }?.let(::add)
            }
        }

    private fun sheetChild(): View? = sheetChildren().firstOrNull()

    private fun updateBottomSheetChrome() {
        // An unmounted sheet's exit keeps its handle and pictures as they were.
        if (removalExit != null) return
        val sheet = sheetChild()
        handle.visibility = if (
            presentation == PRESENTATION_SHEET &&
            bottomSheetHandleVisible &&
            desiredVisible
        ) {
            View.VISIBLE
        } else {
            View.GONE
        }
        if (sheet == null || presentation != PRESENTATION_SHEET) return
        sheet.clipToOutline = bottomSheetCornerRadius > 0f
        sheet.outlineProvider = object : ViewOutlineProvider() {
            override fun getOutline(view: View, outline: Outline) {
                outline.setRoundRect(
                    0,
                    0,
                    view.width,
                    view.height + dp(bottomSheetCornerRadius).toInt(),
                    dp(bottomSheetCornerRadius),
                )
            }
        }
        sheet.invalidateOutline()
        handle.x = (content.width - handle.layoutParams.width) / 2f
        followSheetWithHandle()
        handle.bringToFront()
    }

    private var handleFollower: android.view.ViewTreeObserver.OnPreDrawListener? = null
    private var handleFollowerObserver: android.view.ViewTreeObserver? = null

    /**
     * The handle is drawn 10dp below the sheet's top edge, wherever the sheet
     * is: before every frame it takes the sheet's position (layout top plus
     * drag, snap, keyboard or entrance translation). Positioning it from the
     * sheet's height and its own translation drifted apart after a snap: the
     * handle stayed at the top of the screen over a half-height sheet.
     */
    private fun followSheetWithHandle() {
        val observer = content.viewTreeObserver
        if (handleFollower != null && handleFollowerObserver === observer && observer.isAlive) return
        handleFollower?.let { old -> handleFollowerObserver?.takeIf { it.isAlive }?.removeOnPreDrawListener(old) }
        val follower = android.view.ViewTreeObserver.OnPreDrawListener {
            val sheet = sheetChild()
            if (sheet != null && presentation == PRESENTATION_SHEET && removalExit == null) {
                val y = sheet.y + dp(10f)
                if (handle.y != y) handle.y = y
            }
            true
        }
        handleFollower = follower
        handleFollowerObserver = observer
        observer.addOnPreDrawListener(follower)
    }

    private fun dp(value: Float): Float = value * resources.displayMetrics.density

    /**
     * The backdrop's fade level (what `setAlpha` was given). `getAlpha` is
     * that level times the colour's own alpha: a close starting from it
     * dropped a 32% backdrop to 10% in its first frame.
     */
    private fun backdropLevel(): Int {
        val base = Color.alpha(backdropColor)
        if (base == 0) return 255
        return ((backdropDrawable.alpha * 255 + base / 2) / base).coerceIn(0, 255)
    }

    private fun applyBackdrop() {
        backdropDrawable.color = backdropColor
        if (content.background !== backdropDrawable) content.background = backdropDrawable
    }

    /**
     * Sheets animate like @gorhom/bottom-sheet: the backdrop fades while the
     * sheet (and its handle) slide by their own height, independently.
     */
    /** Offscreen start of a posted sheet entrance (null once it slides). */
    private var sheetEntranceOffset: Float? = null

    private fun animateSheet(entering: Boolean, endAction: (() -> Unit)? = null) {
        sheetEntranceOffset = null
        // Shared elements set the entrance (a fade in step with the flights).
        if (entering && shared.running) return
        val distance = (lastSheetHeight.takeIf { it > 0 } ?: sheetChild()?.height ?: 0).toFloat() + dp(24f)
        val movers = sheetChildren() + handle
        backdropAnimator?.cancel()
        content.alpha = 1f
        content.translationY = 0f
        val from = if (entering) 0 else backdropLevel()
        val to = if (entering) 255 else 0
        movers.forEach { view ->
            view.animate().cancel()
            if (entering) view.translationY = sheetKeyboardTranslation + distance
            view.animate()
                .translationY(if (entering) sheetKeyboardTranslation else sheetKeyboardTranslation + distance)
                .setDuration(if (entering) SHEET_ENTER_DURATION_MS else SHEET_EXIT_DURATION_MS)
                .setInterpolator(android.view.animation.DecelerateInterpolator(1.6f))
                .start()
        }
        backdropAnimator = android.animation.ValueAnimator.ofInt(from, to).apply {
            duration = if (entering) SHEET_ENTER_DURATION_MS else SHEET_EXIT_DURATION_MS
            addUpdateListener { backdropDrawable.alpha = it.animatedValue as Int }
            addListener(object : android.animation.AnimatorListenerAdapter() {
                private var cancelled = false

                override fun onAnimationCancel(animation: android.animation.Animator) {
                    cancelled = true
                }

                override fun onAnimationEnd(animation: android.animation.Animator) {
                    if (cancelled) return
                    // The IME of the window below usually hides while the
                    // sheet enters; its target translation was captured at
                    // the start, so settle on the current keyboard inset.
                    if (entering) {
                        movers.forEach { view ->
                            if (view.translationY != sheetKeyboardTranslation) {
                                view.animate()
                                    .translationY(sheetKeyboardTranslation)
                                    .setDuration(SHEET_KEYBOARD_SETTLE_MS)
                                    .start()
                            }
                        }
                    }
                    endAction?.invoke()
                }
            })
            start()
        }
    }

    /**
     * `slide-fade`: the backdrop fades while the sheet/content slides from
     * fully below the screen on its own curve (RN sheet modals). One
     * frame-synchronised animator drives both on the UI thread.
     */
    private fun animateSlideFade(entering: Boolean, end: (() -> Unit)? = null) {
        if (entering && shared.running) return
        slideFadeAnimator?.cancel()
        content.alpha = 1f
        content.translationY = 0f
        val backdrop = content.background as? ColorDrawable
        val distance = { child: View ->
            (content.height - child.top).coerceAtLeast(resources.displayMetrics.heightPixels / 2).toFloat()
        }
        val sheetEasing = if (entering) PamEasings.parse("ease-out-cubic") else PamEasings.parse("ease-in-quad")
        fun apply(progress: Float) {
            // progress 0 = hidden, 1 = shown
            backdrop?.alpha = (255 * (progress / SLIDE_FADE_BACKDROP_SHARE).coerceIn(0f, 1f)).toInt()
            // Fraction of the travel still hidden below the screen.
            val slide = if (entering) 1f - sheetEasing.transform(progress) else sheetEasing.transform(1f - progress)
            for (index in 0 until content.childCount) {
                val child = content.getChildAt(index)
                child.translationY = distance(child) * slide.coerceIn(0f, 1f)
            }
        }
        apply(if (entering) 0f else 1f)
        slideFadeAnimator = ValueAnimator.ofFloat(if (entering) 0f else 1f, if (entering) 1f else 0f).apply {
            duration = if (entering) SLIDE_FADE_ENTER_DURATION_MS else SLIDE_FADE_EXIT_DURATION_MS
            interpolator = android.view.animation.LinearInterpolator()
            addUpdateListener { apply(it.animatedValue as Float) }
            addListener(object : android.animation.AnimatorListenerAdapter() {
                private var cancelled = false
                override fun onAnimationCancel(animation: android.animation.Animator) {
                    cancelled = true
                }
                override fun onAnimationEnd(animation: android.animation.Animator) {
                    slideFadeAnimator = null
                    if (!cancelled) end?.invoke()
                }
            })
            start()
        }
    }

    private fun resetSlideFade() {
        slideFadeAnimator?.cancel()
        slideFadeAnimator = null
        (content.background as? ColorDrawable)?.alpha = 255
        if (animationType == ANIMATION_SLIDE_FADE) {
            for (index in 0 until content.childCount) content.getChildAt(index).translationY = 0f
        }
    }

    private fun animateEntrance() {
        backdropAnimator?.cancel()
        backdropDrawable.alpha = 255
        if (
            presentation == PRESENTATION_SHEET &&
            animationType != ANIMATION_NONE &&
            !PamMotionPolicy.isReduced(context)
        ) {
            // The sheet starts below the window: posting the slide left its
            // first frame drawn at rest (a one-frame flash of the open sheet).
            val offscreen = sheetKeyboardTranslation +
                (lastSheetHeight.takeIf { it > 0 } ?: resources.displayMetrics.heightPixels).toFloat() + dp(24f)
            (sheetChildren() + handle).forEach { view ->
                view.animate().cancel()
                view.translationY = offscreen
            }
            sheetEntranceOffset = offscreen
            // Not once the window closed or was unmounted before the post ran.
            val generation = dialogGeneration
            content.post { if (generation == dialogGeneration && removalExit == null) animateSheet(entering = true) }
            backdropDrawable.alpha = 0
            return
        }
        content.animate().cancel()
        resetSlideFade()
        if (animationType == ANIMATION_NONE || PamMotionPolicy.isReduced(context)) {
            content.alpha = 1f
            content.translationY = 0f
            return
        }
        if (animationType == ANIMATION_SLIDE_FADE) {
            if (content.isLaidOut) {
                animateSlideFade(entering = true)
            } else {
                val generation = dialogGeneration
                content.post {
                    if (generation == dialogGeneration && removalExit == null) animateSlideFade(entering = true)
                }
            }
            return
        }
        content.alpha = if (animationType == ANIMATION_FADE) 0f else 1f
        content.translationY = if (animationType == ANIMATION_SLIDE) {
            resources.displayMetrics.heightPixels * SLIDE_DISTANCE_FRACTION
        } else {
            0f
        }
        content.animate()
            .alpha(1f)
            .translationY(0f)
            .setDuration(MODAL_ENTER_DURATION_MS)
            .start()
    }

    /**
     * On the Modal's first frame (laid out, nothing drawn yet), tags on
     * screen below fly into it ([PamModalSharedTransition]); the Modal then
     * fades in with them instead of its own entrance.
     */
    private fun armSharedEntrance(modal: Dialog) {
        if (PamMotionPolicy.isReduced(context)) return
        val generation = dialogGeneration
        val observer = content.viewTreeObserver
        observer.addOnPreDrawListener(object : android.view.ViewTreeObserver.OnPreDrawListener {
            override fun onPreDraw(): Boolean {
                content.viewTreeObserver.takeIf { it.isAlive }?.removeOnPreDrawListener(this)
                if (observer.isAlive && observer !== content.viewTreeObserver) observer.removeOnPreDrawListener(this)
                if (dialog === modal && generation == dialogGeneration && modal.isPresentedWindow && desiredVisible) {
                    startSharedEntrance(modal)
                }
                return true
            }
        })
    }

    private fun startSharedEntrance(modal: Dialog) {
        val window = modal.window?.decorView as? ViewGroup ?: return
        val below = sharedBelow() ?: return
        if (!PamModalSharedTransition.hasTag(content)) return
        // Destinations are measured at rest: the entrance offsets wait.
        val rest = sheetRestTranslation()
        val movers = content.children() + content
        val offsets = movers.map { it.translationY }
        movers.forEach { it.translationY = if (it === content) 0f else rest }
        if (!shared.enter(window, below, MODAL_ENTER_DURATION_MS)) {
            movers.forEachIndexed { index, view -> view.translationY = offsets[index] }
            return
        }
        content.animate().cancel()
        slideFadeAnimator?.cancel()
        slideFadeAnimator = null
        backdropAnimator?.cancel()
        backdropDrawable.alpha = 255
        movers.forEach { it.animate().cancel() }
    }

    private fun sheetRestTranslation(): Float =
        if (presentation == PRESENTATION_SHEET) sheetKeyboardTranslation else 0f

    private fun ViewGroup.children(): List<View> = List(childCount, ::getChildAt)

    /** The window under this Modal: where its anchor lives (the screen, or the Modal below). */
    private fun sharedBelow(): View? = rootView.takeIf { isAttachedToWindow && it !== this }

    /**
     * The Modal's tags fly home to the window below while it fades. [shade]
     * keeps a cover of the Modal's background for an unmounted Modal, whose
     * views go away at once. The window stops taking touches meanwhile.
     */
    private fun startSharedExit(modal: Dialog, shade: Boolean, onEnd: (Boolean) -> Unit): Boolean {
        if (PamMotionPolicy.isReduced(context)) return false
        val window = modal.window?.decorView as? ViewGroup ?: return false
        val below = sharedBelow() ?: return false
        val cover = if (shade) PamModalSharedTransition.coverColor(content, handle) else null
        val flying = shared.exit(window, below, MODAL_EXIT_DURATION_MS, cover, onEnd)
        if (flying) {
            content.animate().cancel()
            slideFadeAnimator?.cancel()
            slideFadeAnimator = null
            backdropAnimator?.cancel()
            setHiddenWindowInput(modal, hidden = true)
        }
        return flying
    }

    /**
     * The Modal (or an ancestor) is about to be unmounted in this commit:
     * while its views are still laid out, its tags start flying home and the
     * window stays until they land (see [destroyDialog]). Without tags, its
     * content is recorded as pictures, and [close] plays the regular exit
     * with them before the window goes (see [startRemovalExit]).
     */
    internal fun prepareRemoval() {
        val modal = dialog?.takeIf { it.isPresentedWindow } ?: return
        if (sharedRemoval != null || removalGhosts != null) return
        if (shared.running) shared.cancel()
        val started = startSharedExit(modal, shade = true) { completed ->
            if (sharedRemoval === modal) sharedRemoval = null
            when {
                // Unmounted: the kept window goes now.
                dialog !== modal -> runCatching { modal.dismiss() }
                // Still mounted after all (the commit did not remove it): close it the regular way.
                completed -> dismissNow(modal, notify = true)
            }
        }
        if (started) {
            sharedRemoval = modal
            return
        }
        if (routeCovered || !canAnimateExit()) return
        removalGhosts = recordContentGhosts()
        // Still mounted after all: the pictures go with this main-thread turn.
        mainHandler.post(dropRemovalGhosts)
    }

    /**
     * One picture per content view (not the handle), drawn where the view
     * is now (frame, translation, alpha, outline). Recording only stores the
     * draw commands (no pixels): decoded bitmaps, hardware ones included,
     * are shared with the views being removed.
     */
    // Ghosts sit at the removed views' physical frames (View.left/top), so
    // LEFT is the right gravity in RTL too.
    @SuppressLint("RtlHardcoded")
    private fun recordContentGhosts(): List<View> {
        val ghosts = ArrayList<View>(1)
        for (index in 0 until content.childCount) {
            val child = content.getChildAt(index)
            if (child === handle || child.visibility != View.VISIBLE || child.width <= 0 || child.height <= 0) continue
            val picture = recordModalPicture(child) ?: continue
            ghosts += PamModalExitGhost(context, picture).apply {
                layoutParams = FrameLayout.LayoutParams(child.width, child.height, Gravity.LEFT or Gravity.TOP).apply {
                    leftMargin = child.left - content.paddingLeft
                    topMargin = child.top - content.paddingTop
                }
                layout(child.left, child.top, child.right, child.bottom)
                translationX = child.translationX
                translationY = child.translationY
                alpha = child.alpha
                scaleX = child.scaleX
                scaleY = child.scaleY
                rotation = child.rotation
                pivotX = child.pivotX
                pivotY = child.pivotY
                elevation = child.elevation
                translationZ = child.translationZ
                // The child's outline as it is now (rounded sheet corners, its
                // background's shape): the picture has no background of its own.
                val outline = child.outlineProvider?.let { provider ->
                    Outline().also { provider.getOutline(child, it) }
                }
                outlineProvider = outline?.let { captured ->
                    object : ViewOutlineProvider() {
                        override fun getOutline(view: View, target: Outline) = target.set(captured)
                    }
                }
                clipToOutline = outline != null && child.clipToOutline
                importantForAccessibility = View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS
            }
        }
        return ghosts
    }

    /**
     * The Modal was unmounted (`p-if`) while presented: the PHP side already
     * closed it, so nothing is notified, but the window stays and plays the
     * same exit as `visible = false` (curve, duration, backdrop fade) over
     * the pictures [prepareRemoval] recorded, then goes. It takes no touches
     * nor focus meanwhile (they reach the screen below), and a Modal opened
     * meanwhile shows in its own window above it. The window goes at once
     * when the activity stops or is destroyed, and at the latest after
     * [REMOVAL_EXIT_TIMEOUT_MS] (an animator that never ends).
     */
    private fun startRemovalExit(ghosts: List<View>): Boolean {
        val modal = dialog?.takeIf { it.isPresentedWindow } ?: return false
        if (sharedRemoval === modal || removalExit != null || routeCovered || !canAnimateExit()) return false
        val owner = lifecycleOwner()
        if (owner != null && !owner.lifecycle.currentState.isAtLeast(Lifecycle.State.STARTED)) return false
        val activity = hostActivity()
        if (activity == null || activity.isFinishing || activity.isDestroyed) return false
        destroyDialog(notify = false, keepForExit = true)
        modal.setOnKeyListener(null)
        modal.setOnCancelListener(null)
        modal.setCancelable(false)
        modal.window?.peekDecorView()?.let { decor ->
            // The IME of the window below must not move the pictures.
            ViewCompat.setOnApplyWindowInsetsListener(decor, null)
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) decor.setWindowInsetsAnimationCallback(null)
        }
        setHiddenWindowInput(modal, hidden = true)
        for (index in content.childCount - 1 downTo 0) {
            val child = content.getChildAt(index)
            if (child !== handle) {
                child.animate().cancel()
                content.removeViewAt(index)
            }
        }
        ghosts.forEachIndexed { index, ghost -> content.addView(ghost, index) }
        if (handle.parent === content) handle.bringToFront()
        removalExit = modal
        if (owner != null) {
            removalExitObserver = LifecycleEventObserver { _, event ->
                if (event == Lifecycle.Event.ON_STOP || event == Lifecycle.Event.ON_DESTROY) {
                    finishRemovalExit(modal)
                }
            }.also(owner.lifecycle::addObserver)
        }
        mainHandler.postDelayed(finishRemovalExitNow, REMOVAL_EXIT_TIMEOUT_MS)
        startExitAnimation { finishRemovalExit(modal) }
        return true
    }

    /** The unmounted Modal's exit ended (or was cut short): its window and pictures go. */
    private fun finishRemovalExit(modal: Dialog) {
        if (removalExit !== modal) return
        removalExit = null
        mainHandler.removeCallbacks(finishRemovalExitNow)
        removalExitObserver?.let { observer -> lifecycleOwner()?.lifecycle?.removeObserver(observer) }
        removalExitObserver = null
        backdropAnimator?.cancel()
        backdropAnimator = null
        slideFadeAnimator?.cancel()
        slideFadeAnimator = null
        content.animate().cancel()
        for (index in 0 until content.childCount) content.getChildAt(index).animate().cancel()
        runCatching { modal.dismiss() }
        content.removeAllViews()
    }

    internal fun activeSharedElementCount(): Int = shared.activeCount()

    internal fun activeSharedElementFrames(): List<FloatArray> = shared.activeFrames()

    private fun dismiss(notify: Boolean, animated: Boolean) {
        val modal = dialog ?: return
        if (!modal.isPresentedWindow) {
            dismissNow(modal, notify)
            return
        }
        if (animated && sharedRemoval == null && !shared.running) {
            val generation = dialogGeneration + 1
            val flying = startSharedExit(modal, shade = false) { completed ->
                if (completed && dialogGeneration == generation && dialog === modal && !desiredVisible) {
                    dismissNow(modal, notify)
                }
            }
            if (flying) {
                ++dialogGeneration
                return
            }
        }
        if (animated && canAnimateExit()) {
            val generation = ++dialogGeneration
            startExitAnimation {
                if (dialogGeneration == generation && dialog === modal && !desiredVisible) {
                    dismissNow(modal, notify)
                }
            }
            return
        }
        dismissNow(modal, notify)
    }

    private fun canAnimateExit(): Boolean =
        animationType != ANIMATION_NONE && !PamMotionPolicy.isReduced(context)

    /**
     * The regular exit of this Modal (sheet slide and backdrop fade,
     * slide-fade, slide or fade). [end] runs once it completes, never when
     * it is cut short.
     */
    private fun startExitAnimation(end: () -> Unit) {
        if (presentation == PRESENTATION_SHEET) {
            animateSheet(entering = false, end)
            return
        }
        content.animate().cancel()
        if (animationType == ANIMATION_SLIDE_FADE) {
            animateSlideFade(entering = false, end)
            return
        }
        content.animate()
            .alpha(if (animationType == ANIMATION_FADE) 0f else 1f)
            .translationY(
                if (animationType == ANIMATION_SLIDE) {
                    resources.displayMetrics.heightPixels * SLIDE_DISTANCE_FRACTION
                } else {
                    0f
                },
            )
            .setDuration(MODAL_EXIT_DURATION_MS)
            .withEndAction(end)
            .start()
    }

    private fun dismissNow(modal: Dialog, notify: Boolean) {
        if (dialog !== modal) return
        ++dialogGeneration
        shared.cancel()
        removeCallbacks(clearAutoFocusKeyboard)
        autoFocusKeyboardPending = false
        backdropAnimator?.cancel()
        backdropDrawable.alpha = 255
        content.animate().cancel()
        resetSlideFade()
        content.alpha = 1f
        content.translationY = 0f
        val wasShowing = modal.isPresentedWindow
        if (focusKeyboard) {
            modal.currentFocus?.let { focus ->
                val keyboard = context.getSystemService(Context.INPUT_METHOD_SERVICE)
                    as? InputMethodManager
                keyboard?.hideSoftInputFromWindow(focus.windowToken, 0)
                focus.clearFocus()
            }
            previousFocus = null
        }
        hideWindow(modal)
        lastOrientation = null
        onKeyboardVisibility?.invoke(false)
        publishSurfaceKeyboard(0, animating = false)
        if (!focusKeyboard) restoreFocus()
        if (notify && wasShowing) {
            onDismiss?.invoke()
        }
    }

    /**
     * Hides a mounted Dialog that stays around to be reopened. `hide()` only
     * makes its decor GONE: once the activity is stopped and restarted (Play
     * Services' location settings dialog, a share sheet, the camera) Android
     * 12 shows that window's surface again and the GONE, fill-parent window
     * became an input target that swallowed every touch meant for the screen
     * below. A hidden modal window is never touchable nor focusable; both
     * flags travel to the window manager with the same traversal as `hide()`.
     */
    private fun hideWindow(modal: Dialog) {
        sheetEntranceOffset = null
        setHiddenWindowInput(modal, hidden = true)
        modal.hide()
    }

    /** Cleared before `show()`, so a reopened window takes focus and touches when it is added back. */
    private fun setHiddenWindowInput(modal: Dialog, hidden: Boolean) {
        val window = modal.window ?: return
        val flags = WindowManager.LayoutParams.FLAG_NOT_TOUCHABLE or
            WindowManager.LayoutParams.FLAG_NOT_FOCUSABLE
        if (hidden) window.addFlags(flags) else window.clearFlags(flags)
    }

    /**
     * Releases the Modal's window. It stays on screen (still released from
     * everything else) while an unmounted Modal's tags fly home, or with
     * [keepForExit] while it plays its exit ([startRemovalExit]).
     */
    private fun destroyDialog(notify: Boolean, keepForExit: Boolean = false) {
        val modal = dialog ?: return
        ++dialogGeneration
        // An unmounted Modal whose tags fly home keeps its window until they land.
        val keepWindow = keepForExit ||
            (sharedRemoval === modal && shared.running && pamActivity()?.isFinishing != true)
        if (keepForExit || !keepWindow) shared.cancel()
        if (!keepForExit) {
            content.animate().cancel()
            resetSlideFade()
            content.alpha = 1f
            content.translationY = 0f
        }
        val wasShowing = modal.isPresentedWindow
        pamActivity()?.unobservePamFocus(content)
        unregisterDialogBackCallback(modal)
        legacyKeyboardVisibility?.close()
        legacyKeyboardVisibility = null
        keyboardWindowFocusListener?.let { listener ->
            modal.window?.decorView?.viewTreeObserver?.takeIf { it.isAlive }?.removeOnWindowFocusChangeListener(listener)
        }
        keyboardWindowFocusListener = null
        modal.window?.let(PamSafeAreaInspector::detach)
        hostActivity()?.let { PamSecureContent.unfollow(it, modal) }
        if (!keepWindow) modal.dismiss()
        dialog = null
        lastOrientation = null
        onKeyboardVisibility?.invoke(false)
        publishSurfaceKeyboard(0, animating = false)
        if (notify && wasShowing) {
            onDismiss?.invoke()
        }
    }

    private fun dispatchOrientation(force: Boolean) {
        val orientation = when (resources.configuration.orientation) {
            Configuration.ORIENTATION_LANDSCAPE -> ORIENTATION_LANDSCAPE
            else -> ORIENTATION_PORTRAIT
        }
        if (!force && lastOrientation == orientation) return
        lastOrientation = orientation
        onOrientationChange?.invoke(orientation)
    }

    private fun restoreFocus() {
        previousFocus?.get()?.let { focus ->
            if (focus.isAttachedToWindow && focus.visibility == View.VISIBLE) {
                focus.post { focus.requestFocus() }
            }
        }
        previousFocus = null
    }

    private fun View.findFirstFocusable(): View? {
        if (this !== content && isModalInitialFocusCandidate(this is EditText, isFocusable, isEnabled, visibility == View.VISIBLE)) {
            return this
        }
        if (this is EditText) return null
        if (this !is ViewGroup) return null
        repeat(childCount) { index ->
            getChildAt(index).findFirstFocusable()?.let { return it }
        }
        return null
    }

    private fun View.findFirstEditText(): EditText? {
        if (this is EditText && isEnabled && visibility == View.VISIBLE) return this
        if (this !is ViewGroup) return null
        repeat(childCount) { index ->
            getChildAt(index).findFirstEditText()?.let { return it }
        }
        return null
    }

    private companion object {
        const val PRESENTATION_DIALOG = 2
        const val PRESENTATION_SHEET = 3
        const val ANIMATION_NONE = 1
        const val ANIMATION_SLIDE = 2
        const val ANIMATION_FADE = 3
        const val ANIMATION_SLIDE_FADE = 4
        const val SLIDE_FADE_ENTER_DURATION_MS = 320L
        const val SLIDE_FADE_EXIT_DURATION_MS = 220L
        const val SLIDE_FADE_BACKDROP_SHARE = 0.7f
        const val ORIENTATION_PORTRAIT = 1
        const val ORIENTATION_LANDSCAPE = 2
        const val KEYBOARD_INTERACTIVE = 1
        const val KEYBOARD_EXTEND = 2
        const val KEYBOARD_FILL_PARENT = 3
        const val KEYBOARD_CONTAIN = 4
        const val MODAL_ENTER_DURATION_MS = 225L
        const val MODAL_EXIT_DURATION_MS = 125L
        const val SHEET_ENTER_DURATION_MS = 250L
        const val SHEET_KEYBOARD_SETTLE_MS = 160L
        const val AUTO_FOCUS_KEYBOARD_WINDOW_MS = 4_000L
        const val SHEET_EXIT_DURATION_MS = 200L
        const val SLIDE_DISTANCE_FRACTION = 0.25f

        /** Longest exit (slide-fade) plus slack for a late first frame. */
        const val REMOVAL_EXIT_TIMEOUT_MS = 1_000L
    }
}

/**
 * The draw commands of [view] (not its own transform nor alpha), or null
 * when it cannot be recorded. Nothing is rasterised: bitmaps are referenced.
 */
internal fun recordModalPicture(view: View): Picture? = runCatching {
    Picture().also { picture ->
        val canvas = picture.beginRecording(view.width, view.height)
        try {
            canvas.translate(-view.scrollX.toFloat(), -view.scrollY.toFloat())
            view.draw(canvas)
        } finally {
            picture.endRecording()
        }
    }
}.getOrNull()

/** A removed Modal view's last picture, drawn where the view was while the Modal exits. */
@SuppressLint("ViewConstructor") // Created only by the renderer, never inflated.
private class PamModalExitGhost(context: Context, private val picture: Picture) : View(context) {
    override fun onDraw(canvas: Canvas) {
        if (
            !canvas.isHardwareAccelerated &&
            Build.VERSION.SDK_INT >= Build.VERSION_CODES.P &&
            picture.requiresHardwareAcceleration()
        ) {
            return
        }
        canvas.drawPicture(picture)
    }
}

internal fun modalChildLayoutParams(
    presentation: Int,
    sheetHeight: Int,
): FrameLayout.LayoutParams = when (presentation) {
    2 -> FrameLayout.LayoutParams(
        ViewGroup.LayoutParams.WRAP_CONTENT,
        ViewGroup.LayoutParams.WRAP_CONTENT,
        Gravity.CENTER,
    )
    3 -> FrameLayout.LayoutParams(
        ViewGroup.LayoutParams.MATCH_PARENT,
        sheetHeight,
        Gravity.BOTTOM,
    )
    else -> FrameLayout.LayoutParams(
        ViewGroup.LayoutParams.MATCH_PARENT,
        ViewGroup.LayoutParams.MATCH_PARENT,
    )
}

/** A centred dialog child at its engine size (exact pixels), else wrapped. */
internal fun dialogChildLayoutParams(current: ViewGroup.LayoutParams?): FrameLayout.LayoutParams =
    FrameLayout.LayoutParams(
        current?.width?.takeIf { it > 0 } ?: ViewGroup.LayoutParams.WRAP_CONTENT,
        current?.height?.takeIf { it > 0 } ?: ViewGroup.LayoutParams.WRAP_CONTENT,
        Gravity.CENTER,
    )

private class PamModalContent(context: Context) : FrameLayout(context) {
    var observeMotion: ((MotionEvent) -> Unit)? = null

    override fun dispatchTouchEvent(event: MotionEvent): Boolean {
        observeMotion?.invoke(event)
        return super.dispatchTouchEvent(event)
    }

    // Keep a gesture that starts on the otherwise empty backdrop alive until
    // ACTION_UP. Child controls still receive events first through
    // dispatchTouchEvent, so this only consumes touches no descendant handled.
    override fun onTouchEvent(event: MotionEvent): Boolean {
        if (event.actionMasked == MotionEvent.ACTION_UP) performClick()
        return true
    }

    override fun performClick(): Boolean {
        super.performClick()
        return true
    }
}

/**
 * Vertically scrollable views under ([x], [y]) in [root]'s coordinates, from
 * the outermost to the innermost, following the same child order and
 * geometry (scroll offsets, translations) as touch dispatch.
 */
internal fun verticalScrollChainAt(root: View, x: Float, y: Float): List<View> {
    val chain = ArrayList<View>()
    var current: View = root
    var localX = x
    var localY = y
    var depth = 0
    while (depth++ < 64) {
        if (current !== root && (current.canScrollVertically(1) || current.canScrollVertically(-1))) {
            chain += current
        }
        val group = current as? ViewGroup ?: break
        var next: View? = null
        for (index in group.childCount - 1 downTo 0) {
            val child = group.getChildAt(index)
            if (child.visibility != View.VISIBLE) continue
            val childX = localX + group.scrollX - child.left - child.translationX
            val childY = localY + group.scrollY - child.top - child.translationY
            if (childX >= 0f && childY >= 0f && childX < child.width && childY < child.height) {
                next = child
                localX = childX
                localY = childY
                break
            }
        }
        current = next ?: break
    }
    return chain
}
