package dev.pam.nativeapp.render

import android.animation.ValueAnimator
import android.content.Context
import android.graphics.Color
import android.graphics.Rect
import android.view.Choreographer
import android.view.MotionEvent
import android.view.VelocityTracker
import android.view.ContextThemeWrapper
import android.view.View
import android.view.ViewConfiguration
import android.view.ViewGroup
import android.view.inputmethod.InputMethodManager
import android.view.animation.AccelerateDecelerateInterpolator
import android.widget.FrameLayout
import android.widget.HorizontalScrollView
import android.widget.ScrollView
import kotlin.math.abs
import kotlin.math.max
import kotlin.math.roundToInt

internal class PamScrollContainer @JvmOverloads constructor(
    context: Context,
    initialHorizontal: Boolean = false,
    initialPersistentScrollbar: Boolean = false,
    initialIndicatorStyle: ScrollIndicatorStyle = ScrollIndicatorStyle.AUTO,
) : FrameLayout(context) {
    /** Inside onVisibilityAggregated: drawable visibility invalidations are filtered ([drawsSameWhenHidden]). */
    private var aggregatingVisibility = false

    override fun onVisibilityAggregated(isVisible: Boolean) {
        aggregatingVisibility = true
        try {
            super.onVisibilityAggregated(isVisible)
        } finally {
            aggregatingVisibility = false
        }
    }

    override fun invalidateDrawable(drawable: android.graphics.drawable.Drawable) {
        if (aggregatingVisibility && drawsSameWhenHidden(drawable)) return
        super.invalidateDrawable(drawable)
    }

    private var horizontal = initialHorizontal
    private var scrollEnabled = true
    private var showsIndicator = false
    private var fillViewport = true
    private var nestedScrollEnabled = true
    private var configuredOverScrollMode = OVER_SCROLL_IF_CONTENT_SCROLLS
    private var fadingEdgeLengthPx = 0
    private var persistentScrollbar = initialPersistentScrollbar
    private var indicatorStyle = initialIndicatorStyle
    private var pagingEnabled = false
    private var snapIntervalPx = 0
    private var scrollPhase: ((Int, Float, Float, Float, Float) -> Unit)? = null
    private var pointerDown = false
    private var dragging = false
    private var velocity: VelocityTracker? = null
    private var momentumWatching = false
    private var touchHeldMomentum = false
    private var momentumStableFrames = 0
    private var momentumLastX = 0
    private var momentumLastY = 0
    private var decelerationRate = NORMAL_DECELERATION_RATE
    private var keyboardDismissMode = KEYBOARD_DISMISS_NONE
    private var keyboardTaps: KeyboardTapTracker? = null
    private var requestedOffsetX = 0
    private var requestedOffsetY = 0
    private var hasRequestedOffsetX = false
    private var hasRequestedOffsetY = false
    private var offsetScheduled = false
    /** `contentOffsetAnimationMs`: a changed contentOffset glides instead of jumping. */
    private var offsetAnimationMs = 0L
    private var offsetAnimator: ValueAnimator? = null
    private var glideTargetX = 0
    private var glideTargetY = 0
    private var offsetAppliedOnce = false
    private var offsetAwaitsLayout = false
    private var previousPrimaryMaxOffset = 0
    private var primaryMaxOffsetBeforeLastLayout = 0
    private var anchorToEnd = false
    private var initialEndAnchorApplied = false
    private var maintainVisibleContentPosition = false
    private var autoScrollToEndThresholdPx = 24
    private var scrollTargetTestId = ""
    private var scrollTargetOffsetPx = -1
    private var scrollTargetAlignment = SCROLL_TARGET_START
    private var keyboardAvoidanceInsetPx = 0
    private var keyboardBaseContentExtentPx = 0
    private var engineContentWidthPx = 0
    private var engineContentHeightPx = 0
    private val applyOffsetRunnable = Runnable {
        offsetScheduled = false
        applyRequestedOffset()
    }
    private var viewportChanged: ((Float, Float) -> Unit)? = null
    private var offsetChanged: ((Float, Float) -> Unit)? = null
    private val pageTransformer = PamPageTransformer()
    private val stickyChildren = LinkedHashSet<View>()
    private val content = object : FrameLayout(context) {
        init {
            isChildrenDrawingOrderEnabled = true
        }

        // Sticky headers draw above the rows that scroll underneath them.
        override fun getChildDrawingOrder(childCount: Int, drawingPosition: Int): Int {
            if (stickyChildren.isEmpty()) return drawingPosition
            val regular = (0 until childCount).filter { getChildAt(it) !in stickyChildren }
            val sticky = (0 until childCount).filter { getChildAt(it) in stickyChildren }
            return (regular + sticky).getOrElse(drawingPosition) { drawingPosition }
        }

        override fun onLayout(changed: Boolean, left: Int, top: Int, right: Int, bottom: Int) {
            super.onLayout(changed, left, top, right, bottom)
            updateStickyChildren()
            applyPageTransform()
        }
    }.apply {
        clipChildren = false
        clipToPadding = false
        setBackgroundColor(Color.TRANSPARENT)
    }

    /**
     * React Native sticky headers (`stickyHeaderIndices`): a sticky child stays
     * pinned to the top of the viewport after it scrolls past it until the
     * next sticky child pushes it away.
     */
    fun setSticky(child: View, sticky: Boolean, marginTopPx: Int = 0, marginBottomPx: Int = 0) {
        val margins = marginTopPx to marginBottomPx
        val marginsChanged = if (sticky) stickyMargins.put(child, margins) != margins else {
            stickyMargins.remove(child) != null
        }
        val changed = if (sticky) stickyChildren.add(child) else stickyChildren.remove(child)
        if (!sticky) child.translationY = 0f
        if (changed || marginsChanged) {
            content.invalidate()
            updateStickyChildren()
        }
    }

    /** Vertical margins of each sticky child, in pixels. */
    private val stickyMargins = HashMap<View, Pair<Int, Int>>()

    private fun updateStickyChildren() {
        if (stickyChildren.isEmpty()) return
        stickyChildren.retainAll { it.parent === content }
        stickyMargins.keys.retainAll(stickyChildren)
        val offset = if (horizontal) 0 else scrollYOf(activeScroll)
        // Like React Native's sticky header wrapper, a header pins and is
        // pushed by its margin box (the margins stay around the header).
        val ordered = stickyChildren.sortedBy(View::getTop)
        ordered.forEachIndexed { index, child ->
            val (marginTop, marginBottom) = stickyMargins[child] ?: (0 to 0)
            val pinned = stickyPinOffset(
                scrollOffset = offset,
                top = child.top - marginTop,
                extent = child.height + marginTop + marginBottom,
                nextTop = ordered.getOrNull(index + 1)?.let { next ->
                    next.top - (stickyMargins[next]?.first ?: 0)
                },
                horizontal = horizontal,
            )
            if (child.translationY != pinned.toFloat()) child.translationY = pinned.toFloat()
        }
    }

    /**
     * Test hook: gets the snap of a paging release without a fling instead of
     * [View.post], to start it frames later, as a busy main thread can.
     */
    internal var releaseSnapScheduler: ((Runnable) -> Unit)? = null

    private fun scheduleReleaseSnap(view: View, snap: Runnable) {
        val hook = releaseSnapScheduler
        if (hook != null) hook(snap) else view.post(snap)
    }

    private var activeScroll: ViewGroup = if (horizontal) createHorizontalScroll() else createVerticalScroll()

    init {
        clipChildren = true
        clipToPadding = true
        importantForAccessibility = IMPORTANT_FOR_ACCESSIBILITY_AUTO
        applyContentInsets()
        activeScroll.setBackgroundColor(Color.TRANSPARENT)
        activeScroll.addView(content, contentLayout())
        addView(activeScroll, matchParentLayout())
        applyConfiguration()
    }

    /** Adds [child] to the content at [index] (its logical place), or last when [index] is negative. */
    fun insert(child: View, index: Int = -1) {
        if (index < 0) content.addView(child) else content.addView(child, index.coerceAtMost(content.childCount))
        requestOffsetApplication()
    }

    /**
     * The vertical offset (pixels) the content is about to be drawn at, or
     * null while it is not known: a requested non-zero offset or an end
     * anchor still waits for layout, or a glide is running. A sliced mount
     * builds the rows around this offset first.
     */
    fun settledOffsetY(): Int? {
        if (horizontal || offsetAnimator != null) return null
        // A request aimed at a testID looks the target view up: it must exist.
        if (anchorToEnd || maintainVisibleContentPosition || scrollTargetTestId.isNotEmpty()) return null
        if (hasRequestedOffsetY) return if (requestedOffsetY == 0 || remountOffsetPending) requestedOffsetY else null
        return scrollYOf(activeScroll)
    }

    fun setHorizontal(value: Boolean) {
        if (horizontal == value) return
        horizontal = value
        replaceActiveScroll()
    }

    fun setIndicatorStyle(value: Int) {
        val next = ScrollIndicatorStyle.fromWire(value)
        if (indicatorStyle == next) return
        indicatorStyle = next
        replaceActiveScroll()
    }

    private fun replaceActiveScroll() {
        val previous = activeScroll
        val previousX = scrollXOf(previous)
        val previousY = scrollYOf(previous)
        val focused = content.findFocus()
        previous.setOnScrollChangeListener(null as View.OnScrollChangeListener?)
        previous.removeView(content)
        removeView(previous)
        activeScroll = if (horizontal) createHorizontalScroll() else createVerticalScroll()
        applyContentInsets()
        activeScroll.setBackgroundColor(Color.TRANSPARENT)
        activeScroll.addView(content, contentLayout())
        // Attaching a fading viewport schedules the platform's fade callback.
        // Disabling fading later does not cancel that already queued callback.
        // Configure before attachment so persistent indicators never enqueue it.
        applyConfiguration()
        addView(activeScroll, matchParentLayout())
        if (!hasRequestedOffsetX) requestedOffsetX = previousX
        if (!hasRequestedOffsetY) requestedOffsetY = previousY
        applyRequestedOffset()
        focused?.requestFocus()
        // Theme changes must not jump back to the beginning. Let the new
        // platform viewport measure before restoring uncontrolled offsets.
        restoreOffsetPixels(previousX, previousY)
    }

    fun isHorizontal(): Boolean = horizontal

    /** RN `pagingEnabled`: the remount anchor is the page, not a row inside it. */
    fun isPagingEnabled(): Boolean = pagingEnabled

    fun setScrollEnabled(value: Boolean) {
        scrollEnabled = value
        activeScroll.isEnabled = value
        if (!value) {
            (activeScroll as? ScrollView)?.fling(0)
            (activeScroll as? HorizontalScrollView)?.fling(0)
        }
        configurable().scrollingEnabled = value
    }

    fun setShowsScrollIndicator(value: Boolean) {
        showsIndicator = value
        activeScroll.isHorizontalScrollBarEnabled = value && horizontal
        activeScroll.isVerticalScrollBarEnabled = value && !horizontal
        // The framework flags can change without invalidating the hardware
        // display list: Canvas.draw sees them while the window stays stale.
        activeScroll.invalidate()
    }

    fun setFillViewport(value: Boolean) {
        fillViewport = value
        when (val scroll = activeScroll) {
            is ScrollView -> scroll.isFillViewport = value
            is HorizontalScrollView -> scroll.isFillViewport = value
        }
    }

    fun setNestedScrollEnabled(value: Boolean) {
        nestedScrollEnabled = value
        activeScroll.isNestedScrollingEnabled = value
    }

    fun setOverScrollModeValue(value: Int) {
        configuredOverScrollMode = when (value) {
            OVER_SCROLL_ALWAYS_VALUE -> OVER_SCROLL_ALWAYS
            OVER_SCROLL_NEVER_VALUE -> OVER_SCROLL_NEVER
            else -> OVER_SCROLL_IF_CONTENT_SCROLLS
        }
        activeScroll.overScrollMode = configuredOverScrollMode
    }

    fun setFadingEdgeLength(value: Float) {
        fadingEdgeLengthPx = dp(value.coerceAtLeast(0f))
        applyFadingEdge()
    }

    fun setPersistentScrollbar(value: Boolean) {
        if (persistentScrollbar == value) return
        persistentScrollbar = value
        // A fresh viewport drops any fade callback queued by the old one.
        // Content, focus and scroll offsets are retained by replacement.
        replaceActiveScroll()
    }

    /** `ScrollPageTransform` of a horizontal pager (0 = none, 1 = cube). */
    fun setPageTransform(value: Int) {
        pageTransformer.setKind(value)
        applyPageTransform()
    }

    private fun applyPageTransform() {
        if (pageTransformer.kind == PamPageTransformKind.NONE || !horizontal) return
        pageTransformer.apply(content, activeScroll.scrollX, activeScroll.width)
    }

    fun setPagingEnabled(value: Boolean) {
        pagingEnabled = value
        configurable().pagingEnabled = value
    }

    fun setSnapInterval(value: Float) {
        snapIntervalPx = dp(value.coerceAtLeast(0f))
        configurable().snapIntervalPx = snapIntervalPx
    }

    fun setDecelerationRate(value: Float) {
        decelerationRate = value.coerceIn(0f, 1f)
        configurable().decelerationRate = decelerationRate
    }

    fun setKeyboardDismissMode(value: Int) {
        keyboardDismissMode = value.coerceIn(
            KEYBOARD_DISMISS_NONE,
            KEYBOARD_DISMISS_INTERACTIVE,
        )
        configurable().dismissKeyboardOnDrag =
            keyboardDismissMode != KEYBOARD_DISMISS_NONE
    }

    fun setContentOffsetX(value: Float) {
        requestedOffsetX = dp(value.coerceAtLeast(0f))
        hasRequestedOffsetX = true
        requestOffsetApplication()
    }

    fun setOffsetAnimationMs(value: Long) {
        // A reset to 0 (a later commit, e.g. a geometry report) only makes the
        // next new target jump; a glide already running ends on its own.
        offsetAnimationMs = value.coerceIn(0L, MAX_OFFSET_ANIMATION_MS)
    }

    /**
     * Glides the viewport to (x, y) in [offsetAnimationMs] (RN `withTiming`
     * ease-in-out), one scrollTo per frame, so scroll listeners and the page
     * transform run during the glide. A finger down completes it at once, so
     * a pager is never left between two pages.
     */
    private fun animateOffset(x: Int, y: Int) {
        offsetAnimator?.cancel()
        val startX = scrollXOf(activeScroll)
        val startY = scrollYOf(activeScroll)
        glideTargetX = x
        glideTargetY = y
        offsetAnimator = ValueAnimator.ofFloat(0f, 1f).apply {
            duration = offsetAnimationMs
            interpolator = AccelerateDecelerateInterpolator()
            addUpdateListener {
                val fraction = it.animatedValue as Float
                activeScroll.scrollTo(
                    pamLerpOffset(startX, x, fraction),
                    pamLerpOffset(startY, y, fraction),
                )
            }
            addListener(object : android.animation.AnimatorListenerAdapter() {
                override fun onAnimationEnd(animation: android.animation.Animator) {
                    if (offsetAnimator === animation) offsetAnimator = null
                }
            })
            start()
        }
    }

    private fun finishOffsetAnimation(jump: Boolean) {
        val animator = offsetAnimator ?: return
        offsetAnimator = null
        if (jump) animator.end() else animator.cancel()
    }

    /** A remount restore is pending: its target is known before layout (see [restoreRemountOffset]). */
    private var remountOffsetPending = false
    private var remountToEnd = false

    /**
     * A configuration remount rebuilt this container from the retained tree:
     * the reader's position (computed from the anchor row's new frame) wins
     * over the retained `contentOffset` and the initial end anchor. [toEnd]
     * rests at the end of the re-measured content instead ([primary] is
     * then only the estimate a sliced mount builds around). One-shot.
     */
    fun restoreRemountOffset(primary: Int, toEnd: Boolean) {
        finishOffsetAnimation(jump = true)
        val target = primary.coerceAtLeast(0)
        if (horizontal) {
            requestedOffsetX = target
            hasRequestedOffsetX = true
            hasRequestedOffsetY = false
        } else {
            requestedOffsetY = target
            hasRequestedOffsetY = true
            hasRequestedOffsetX = false
        }
        remountOffsetPending = true
        remountToEnd = toEnd
        // The initial end anchor of a fresh container would replace the
        // reader's offset on the first layout; one at the end is restored to it.
        if (anchorToEnd) initialEndAnchorApplied = true
        // A restore is a jump, never a glide.
        offsetAppliedOnce = false
        requestOffsetApplication()
    }

    fun setContentOffsetY(value: Float) {
        requestedOffsetY = dp(value.coerceAtLeast(0f))
        hasRequestedOffsetY = true
        requestOffsetApplication()
    }

    fun setAnchorToEnd(value: Boolean) {
        if (anchorToEnd == value) return
        anchorToEnd = value
        if (value) {
            initialEndAnchorApplied = false
            requestOffsetApplication()
        }
    }

    fun setMaintainVisibleContentPosition(value: Boolean) {
        maintainVisibleContentPosition = value
    }

    fun setAutoScrollToEndThreshold(value: Float) {
        autoScrollToEndThresholdPx = dp(value.coerceAtLeast(0f))
    }

    fun setScrollTargetTestId(value: String) {
        scrollTargetTestId = value
    }

    fun setScrollTargetOffset(value: Float) {
        scrollTargetOffsetPx = if (value < 0f) -1 else dp(value)
    }

    fun setScrollTargetAlignment(value: Int) {
        scrollTargetAlignment = value.coerceIn(SCROLL_TARGET_START, SCROLL_TARGET_END)
    }

    private var scrollAnimated = false

    /** `scrollAnimated`: the next scroll requests glide to their target. */
    fun setScrollAnimated(value: Boolean) {
        scrollAnimated = value
    }

    fun requestScroll() {
        requestScrollAfterLayout(retry = true)
    }

    /**
     * A requested scroll lands exactly on its target: a fling in progress is
     * stopped first (it otherwise kept moving after the jump). Animated
     * requests glide there and skip the follow-up correction, which would
     * cut the animation short.
     */
    private fun scrollToRequested(offset: Int) {
        (activeScroll as? ConfigurableScroll)?.stopFling()
        if (!scrollAnimated) {
            scrollToPrimary(offset)
            return
        }
        val bounded = offset.coerceIn(0, primaryMaxOffset())
        val viewport = if (horizontal) activeScroll.width else activeScroll.height
        // A long glide (the top of a long feed) jumps to one screen from the
        // target and animates only that last screen.
        val start = longGlideStart(primaryCurrentOffset(), bounded, viewport)
        if (start != primaryCurrentOffset()) scrollToPrimary(start)
        when (val scroll = activeScroll) {
            is HorizontalScrollView -> scroll.smoothScrollTo(bounded, scroll.scrollY)
            is ScrollView -> scroll.smoothScrollTo(scroll.scrollX, bounded)
            else -> scrollToPrimary(offset)
        }
    }

    private fun requestScrollAfterLayout(retry: Boolean) {
        activeScroll.post {
            if (!isAttachedToWindow) return@post
            if (scrollTargetTestId.isNotEmpty()) {
                val target = findDescendantByTestId(content, scrollTargetTestId)
                    ?: return@post
                val rect = Rect(0, 0, target.width, target.height)
                content.offsetDescendantRectToMyCoords(target, rect)
                val targetStart = if (horizontal) rect.left else rect.top
                val targetExtent = if (horizontal) rect.width() else rect.height()
                val viewportExtent = if (horizontal) activeScroll.width else activeScroll.height
                scrollToRequested(
                    alignedTargetOffset(
                        targetStart,
                        targetExtent,
                        viewportExtent,
                        scrollTargetAlignment,
                    ),
                )
                if (retry && !scrollAnimated) {
                    activeScroll.postOnAnimation {
                        requestScrollAfterLayout(retry = false)
                    }
                }
                return@post
            }
            if (scrollTargetOffsetPx >= 0) {
                scrollToRequested(scrollTargetOffsetPx)
            } else {
                scrollToRequested(primaryMaxOffset())
            }
            if (retry && !scrollAnimated) {
                activeScroll.postOnAnimation {
                    requestScrollAfterLayout(retry = false)
                }
            }
        }
    }

    fun setKeyboardAvoidanceInset(value: Int) {
        val inset = value.coerceAtLeast(0)
        if (keyboardAvoidanceInsetPx == inset) return
        val wasNearEnd =
            primaryMaxOffset() - primaryCurrentOffset() <= autoScrollToEndThresholdPx
        if (keyboardAvoidanceInsetPx == 0 && inset > 0) {
            keyboardBaseContentExtentPx = if (horizontal) content.width else content.height
        }
        keyboardAvoidanceInsetPx = inset
        if (horizontal) {
            content.setPadding(0, 0, inset, 0)
        } else {
            content.setPadding(0, 0, 0, inset)
        }
        applyMinimumContentExtent()
        if (inset == 0) keyboardBaseContentExtentPx = 0
        content.requestLayout()
        if (anchorToEnd && wasNearEnd) {
            activeScroll.post {
                if (isAttachedToWindow && keyboardAvoidanceInsetPx == inset) {
                    scrollToPrimary(primaryMaxOffset())
                }
            }
        }
    }

    fun keyboardAvoidanceInsetPixels(): Int = keyboardAvoidanceInsetPx

    var contentInsetLeft: Int = 0
        private set
    var contentInsetTop: Int = 0
        private set
    private var contentInsetRight: Int = 0
    private var contentInsetBottom: Int = 0

    fun setContentInsets(left: Int, top: Int, right: Int, bottom: Int) {
        contentInsetLeft = left
        contentInsetTop = top
        contentInsetRight = right
        contentInsetBottom = bottom
        applyContentInsets()
    }

    private fun applyContentInsets() {
        activeScroll.clipToPadding = false
        activeScroll.setPadding(contentInsetLeft, contentInsetTop, contentInsetRight, contentInsetBottom)
    }

    /**
     * Extent of the scroll content as laid out by the engine (pixels), i.e.
     * the content node's frame including its padding. A layout-only content
     * node has no view, so without it the FrameLayout only measured the last
     * child's bottom and the content's bottom padding could not be scrolled
     * into view.
     */
    fun setEngineContentExtent(widthPx: Int, heightPx: Int) {
        val width = widthPx.coerceAtLeast(0)
        val height = heightPx.coerceAtLeast(0)
        if (engineContentWidthPx == width && engineContentHeightPx == height) return
        engineContentWidthPx = width
        engineContentHeightPx = height
        applyMinimumContentExtent()
        content.requestLayout()
    }

    private fun applyMinimumContentExtent() {
        val inset = keyboardAvoidanceInsetPx
        if (horizontal) {
            content.minimumWidth = if (inset > 0) {
                maxOf(keyboardBaseContentExtentPx, engineContentWidthPx) + inset
            } else {
                engineContentWidthPx
            }
            content.minimumHeight = 0
        } else {
            content.minimumHeight = if (inset > 0) {
                maxOf(keyboardBaseContentExtentPx, engineContentHeightPx) + inset
            } else {
                engineContentHeightPx
            }
            content.minimumWidth = 0
        }
    }

    /** Bumped whenever a keyboard reveal is scheduled or scrolls. */
    private var keyboardRevealGeneration = 0

    fun ensureKeyboardTargetVisible(target: View) {
        if (keyboardAvoidanceInsetPx <= 0) return
        keyboardRevealGeneration++
        ensureTargetVisible(target, keyboardAvoidanceInsetPx, retry = true, keyboardGuard = true)
    }

    fun ensureViewportTargetVisible(target: View) {
        ensureTargetVisible(target, obscuredInsetPx = 0, retry = true)
    }

    private fun ensureTargetVisible(
        target: View,
        obscuredInsetPx: Int,
        retry: Boolean,
        keyboardGuard: Boolean = false,
        expectedOffset: Int? = null,
    ) {
        if (horizontal) return
        activeScroll.post {
            if (
                // The follow-up check yields to a scroll made since the reveal
                // (a finger, a PHP scrollTo): on a slow frame it ran after
                // that scroll and dragged the viewport back to the field.
                expectedOffset != null && primaryCurrentOffset() != expectedOffset ||
                !isAttachedToWindow ||
                !target.isAttachedToWindow ||
                !isDescendantOfContent(target) ||
                keyboardGuard && (
                    keyboardAvoidanceInsetPx != obscuredInsetPx ||
                    target is android.widget.EditText && !target.hasFocus()
                )
            ) {
                return@post
            }
            val rect = Rect(0, 0, target.width, target.height)
            content.offsetDescendantRectToMyCoords(target, rect)
            val current = primaryCurrentOffset()
            val viewportExtent = (activeScroll.height - obscuredInsetPx)
                .coerceAtLeast(0)
            // Keyboard: when everything from the field to the end of the
            // content fits above the keyboard, reveal that whole tail, so a
            // short form keeps the button below its field visible (iOS
            // PamKeyboardInsetObserver.revealOffset contentEnd).
            val contentEnd = content.height
            if (keyboardGuard && contentEnd > rect.bottom && contentEnd - rect.top <= viewportExtent) {
                rect.bottom = contentEnd
            }
            val clearance = minOf(
                dp(KEYBOARD_TARGET_CLEARANCE_DP),
                ((viewportExtent - rect.height()).coerceAtLeast(0) / 2),
            )
            val visibleEnd = current +
                viewportExtent
            val next = when {
                rect.bottom + clearance > visibleEnd ->
                    current + rect.bottom + clearance - visibleEnd
                rect.top - clearance < current -> rect.top - clearance
                else -> current
            }
            val boundedNext = next.coerceIn(0, primaryMaxOffset())
            if (boundedNext != current) {
                if (keyboardGuard) keyboardRevealGeneration++
                scrollToPrimary(boundedNext)
            }
            // Keyboard insets and orientation-driven PHP layout can settle on
            // the next frame. Recheck once so the focused editor cannot be
            // left outside a newly reduced viewport after rotation.
            if (retry) {
                val settled = primaryCurrentOffset()
                activeScroll.postOnAnimation {
                    ensureTargetVisible(
                        target,
                        obscuredInsetPx,
                        retry = false,
                        keyboardGuard = keyboardGuard,
                        expectedOffset = settled,
                    )
                }
            }
        }
    }

    fun setOnViewportChanged(listener: ((Float, Float) -> Unit)?) {
        viewportChanged = listener
    }

    /** Every scroll step's offset in dp, for `scrollDriven` views; independent of the scroll events. */
    fun setOnOffsetChanged(listener: ((Float, Float) -> Unit)?) {
        offsetChanged = listener
    }

    /** The current offset in dp (x, y). */
    fun offsetDp(): FloatArray {
        val density = resources.displayMetrics.density
        return floatArrayOf(scrollXOf(activeScroll) / density, scrollYOf(activeScroll) / density)
    }

    fun primaryOffset(x: Float, y: Float): Float = if (horizontal) x else y

    /** Pixels left before the end of the content along the scroll axis. */
    fun remainingPrimaryPixels(): Int = primaryMaxOffset() - primaryCurrentOffset()

    fun primaryViewportPixels(): Int = if (horizontal) activeScroll.width else activeScroll.height

    /** Whether the vertical content can still scroll towards its top. */
    fun canContentScrollUp(): Boolean = !horizontal && activeScroll.canScrollVertically(-1)

    fun snapshotOffsetPixels(): Pair<Int, Int> =
        scrollXOf(activeScroll) to scrollYOf(activeScroll)

    fun preserveOffsetAfterUnchangedKeyboardInsets() {
        if (hasRequestedOffsetX || hasRequestedOffsetY) return
        val (x, y) = snapshotOffsetPixels()
        val generation = keyboardRevealGeneration
        activeScroll.postOnAnimation {
            if (
                isAttachedToWindow &&
                !hasRequestedOffsetX &&
                !hasRequestedOffsetY &&
                keyboardAvoidanceInsetPx > 0 &&
                // A keyboard reveal scheduled or applied since the snapshot
                // moved the offset on purpose; restoring would undo it.
                generation == keyboardRevealGeneration
            ) {
                activeScroll.scrollTo(x, y)
            }
        }
    }

    fun restoreOffsetPixels(x: Int, y: Int) {
        if (hasRequestedOffsetX || hasRequestedOffsetY) return
        val targetOffset = if (horizontal) x else y
        val targetWasAtPreviousEnd =
            abs(targetOffset - previousPrimaryMaxOffset) <= autoScrollToEndThresholdPx ||
                abs(targetOffset - primaryMaxOffsetBeforeLastLayout) <=
                autoScrollToEndThresholdPx
        if (
            anchorToEnd &&
            targetWasAtPreviousEnd &&
            (primaryMaxOffset() - primaryCurrentOffset())
                .coerceAtLeast(0) <= autoScrollToEndThresholdPx
        ) {
            return
        }
        activeScroll.post {
            if (
                isAttachedToWindow
                && !hasRequestedOffsetX
                && !hasRequestedOffsetY
            ) {
                activeScroll.scrollTo(
                    x.coerceAtLeast(0),
                    y.coerceAtLeast(0),
                )
            }
        }
    }

    override fun onAttachedToWindow() {
        super.onAttachedToWindow()
        applyRequestedOffset()
    }

    override fun onLayout(
        changed: Boolean,
        left: Int,
        top: Int,
        right: Int,
        bottom: Int,
    ) {
        val previousMax = previousPrimaryMaxOffset
        val previousOffset = primaryOffset(
            scrollXOf(activeScroll).toFloat(),
            scrollYOf(activeScroll).toFloat(),
        ).roundToInt()
        val distanceFromEnd = (previousMax - previousOffset).coerceAtLeast(0)
        super.onLayout(changed, left, top, right, bottom)
        val newMax = primaryMaxOffset()
        primaryMaxOffsetBeforeLastLayout = previousMax
        previousPrimaryMaxOffset = newMax
        val restoring = remountOffsetPending
        if (offsetAwaitsLayout) {
            // The first layout applies the requested offset in the same frame:
            // a pager opened on page N draws page N first (a navigation
            // transition, or a shared element, measures it before any draw).
            applyRequestedOffset(laidOut = true)
            scheduleRequestedOffset()
        }
        // The remount restore just placed the reader: the end anchor and the
        // kept-position rules compare against the empty first layout.
        if (restoring && !remountOffsetPending) return
        when {
            anchorToEnd && !initialEndAnchorApplied -> {
                initialEndAnchorApplied = true
                scrollToPrimary(newMax)
                scheduleRequestedOffset()
            }
            anchorToEnd &&
                newMax != previousMax &&
                distanceFromEnd <= autoScrollToEndThresholdPx -> scrollToPrimary(newMax)
            maintainVisibleContentPosition && newMax > previousMax ->
                scrollToPrimary(previousOffset + newMax - previousMax)
            distanceFromEnd <= 2 && (hasRequestedOffsetX || hasRequestedOffsetY) ->
                requestOffsetApplication()
        }
    }

    override fun onDetachedFromWindow() {
        finishOffsetAnimation(jump = true)
        stopMomentumWatch()
        removeCallbacks(applyOffsetRunnable)
        offsetScheduled = false
        super.onDetachedFromWindow()
    }

    private fun createVerticalScroll(): ViewGroup =
        PamVerticalScrollView(indicatorContext(), ::dismissKeyboard, ::scheduleReleaseSnap).apply {
            setOnScrollChangeListener { _, scrollX, scrollY, _, _ ->
                updateStickyChildren()
                dispatchViewport(scrollX, scrollY)
            }
        }

    private fun createHorizontalScroll(): ViewGroup =
        PamHorizontalScrollView(indicatorContext(), ::dismissKeyboard, ::scheduleReleaseSnap).apply {
            setOnScrollChangeListener { _, scrollX, scrollY, _, _ ->
                applyPageTransform()
                dispatchViewport(scrollX, scrollY)
            }
        }

    private fun indicatorContext(): Context =
        if (indicatorStyle == ScrollIndicatorStyle.AUTO) context
        else ContextThemeWrapper(context, indicatorStyle.themeResource)

    private fun applyConfiguration() {
        activeScroll.clipChildren = true
        activeScroll.clipToPadding = true
        activeScroll.isEnabled = scrollEnabled
        setShowsScrollIndicator(showsIndicator)
        setFillViewport(fillViewport)
        setNestedScrollEnabled(nestedScrollEnabled)
        activeScroll.overScrollMode = configuredOverScrollMode
        activeScroll.isScrollbarFadingEnabled = !persistentScrollbar
        applyFadingEdge()
        configurable().apply {
            scrollingEnabled = scrollEnabled
            pagingEnabled = this@PamScrollContainer.pagingEnabled
            snapIntervalPx = this@PamScrollContainer.snapIntervalPx
            decelerationRate = this@PamScrollContainer.decelerationRate
            dismissKeyboardOnDrag =
                keyboardDismissMode != KEYBOARD_DISMISS_NONE
        }
    }

    private fun applyFadingEdge() {
        val enabled = fadingEdgeLengthPx > 0
        activeScroll.isHorizontalFadingEdgeEnabled = enabled && horizontal
        activeScroll.isVerticalFadingEdgeEnabled = enabled && !horizontal
        if (enabled) activeScroll.setFadingEdgeLength(fadingEdgeLengthPx)
    }

    private fun applyRequestedOffset(laidOut: Boolean = isLaidOut) {
        if (!laidOut || activeScroll.childCount == 0) {
            // Retried from the next layout. Re-posting itself here spun the
            // UI thread for as long as the container stayed unlaid (a GONE or
            // never-measured scroll view): ~60% CPU on the S10.
            offsetAwaitsLayout = true
            return
        }
        offsetAwaitsLayout = false
        if (remountOffsetPending) {
            remountOffsetPending = false
            if (remountToEnd) {
                remountToEnd = false
                if (horizontal) requestedOffsetX = primaryMaxOffset() else requestedOffsetY = primaryMaxOffset()
            }
            scrollToPrimary(if (horizontal) requestedOffsetX else requestedOffsetY)
            // One-shot: a target past the re-measured content is clamped, not
            // kept pending (it would pull the reader there on a later layout).
            hasRequestedOffsetX = false
            hasRequestedOffsetY = false
            offsetAppliedOnce = true
            return
        }
        if (offsetAnimator != null && pamRequestKeepsGlide(
                hasRequestedOffsetX, requestedOffsetX,
                hasRequestedOffsetY, requestedOffsetY,
                glideTargetX, glideTargetY,
            )
        ) {
            // The running glide already heads there: re-requesting its target
            // (a re-render) neither restarts nor snaps it.
            hasRequestedOffsetX = false
            hasRequestedOffsetY = false
            return
        }
        val x = if (hasRequestedOffsetX) requestedOffsetX else scrollXOf(activeScroll)
        val y = if (hasRequestedOffsetY) requestedOffsetY else scrollYOf(activeScroll)
        val glide = offsetAnimationMs > 0L && offsetAppliedOnce && !pointerDown &&
            isAttachedToWindow && PamMotionPolicy.animatorsEnabled(context) &&
            (x != scrollXOf(activeScroll) || y != scrollYOf(activeScroll))
        offsetAppliedOnce = true
        if (glide) {
            // The request is consumed by the glide (a relayout must not restart it).
            hasRequestedOffsetX = false
            hasRequestedOffsetY = false
            animateOffset(x, y)
            return
        }
        if (offsetAnimator != null && (hasRequestedOffsetX || hasRequestedOffsetY)) {
            finishOffsetAnimation(jump = false)
        }
        activeScroll.scrollTo(x, y)
        // A reached request is one-shot. Leaving it armed would replay the
        // initial offset after the user reaches the end and a child relayouts.
        // Keep clamped requests pending until later content makes them reachable.
        if (hasRequestedOffsetX && scrollXOf(activeScroll) == requestedOffsetX) {
            hasRequestedOffsetX = false
        }
        if (hasRequestedOffsetY && scrollYOf(activeScroll) == requestedOffsetY) {
            hasRequestedOffsetY = false
        }
    }

    private fun requestOffsetApplication() {
        applyRequestedOffset()
        scheduleRequestedOffset()
    }

    private fun scheduleRequestedOffset() {
        if (!isAttachedToWindow || offsetScheduled) return
        offsetScheduled = true
        post(applyOffsetRunnable)
    }

    private fun dispatchViewport(scrollX: Int, scrollY: Int) {
        val density = resources.displayMetrics.density
        if (pointerDown && !dragging && scrollPhase != null) {
            dragging = true
            emitPhase(SCROLL_PHASE_BEGIN_DRAG, 0f, 0f)
        }
        viewportChanged?.invoke(scrollX / density, scrollY / density)
        offsetChanged?.invoke(scrollX / density, scrollY / density)
    }

    /**
     * RN scroll lifecycle on the UI thread: begin drag, end drag (with
     * release velocity in dp/s) and momentum end once the offset has been
     * stable for [MOMENTUM_STABLE_FRAMES] frames at a place a release rests
     * (a page or snap point when paging or snapping, see [pamMomentumEnded]).
     */
    fun setOnScrollPhase(listener: ((Int, Float, Float, Float, Float) -> Unit)?) {
        scrollPhase = listener
        if (listener == null) {
            stopMomentumWatch()
            velocity?.recycle()
            velocity = null
        }
    }

    /** Scrolled content size in px (RN `contentSize`), paddings included. */
    fun contentSizePx(): IntArray = intArrayOf(
        content.width + activeScroll.paddingLeft + activeScroll.paddingRight,
        content.height + activeScroll.paddingTop + activeScroll.paddingBottom,
    )

    /** Page index along the primary axis using the paging/snap extent. */
    fun pageIndex(): Int {
        val extent = when {
            snapIntervalPx > 0 -> snapIntervalPx
            horizontal -> activeScroll.width - activeScroll.paddingLeft - activeScroll.paddingRight
            else -> activeScroll.height - activeScroll.paddingTop - activeScroll.paddingBottom
        }
        if (extent <= 0) return 0
        val offset = if (horizontal) activeScroll.scrollX else activeScroll.scrollY
        return (offset.toFloat() / extent).roundToInt()
    }

    override fun dispatchTouchEvent(event: MotionEvent): Boolean {
        if (event.actionMasked == MotionEvent.ACTION_DOWN && scrollPhase == null) {
            finishOffsetAnimation(jump = true)
        }
        if (scrollPhase != null) observeScrollTouch(event)
        if (keyboardTaps?.observe(event) == true) {
            // keyboardShouldPersistTaps="never": the tap only dismissed the
            // keyboard; children see the gesture cancelled, not clicked.
            val action = event.action
            event.action = MotionEvent.ACTION_CANCEL
            try {
                super.dispatchTouchEvent(event)
            } finally {
                event.action = action
            }
            return true
        }
        return super.dispatchTouchEvent(event)
    }

    /** RN `keyboardShouldPersistTaps`; no tracker for absent or `always`. */
    fun setKeyboardPersistTaps(value: Int) {
        val mode = KeyboardPersistTaps.normalize(value)
        if (keyboardTaps?.mode == mode) return
        keyboardTaps = if (KeyboardPersistTaps.tracks(mode)) KeyboardTapTracker(this, mode) else null
    }

    private fun observeScrollTouch(event: MotionEvent) {
        when (event.actionMasked) {
            MotionEvent.ACTION_DOWN -> {
                touchHeldMomentum = momentumWatching
                stopMomentumWatch()
                finishOffsetAnimation(jump = true)
                pointerDown = true
                dragging = false
                velocity?.recycle()
                velocity = VelocityTracker.obtain().also { it.addMovement(event) }
            }
            MotionEvent.ACTION_MOVE -> velocity?.addMovement(event)
            MotionEvent.ACTION_UP,
            MotionEvent.ACTION_CANCEL,
            -> {
                pointerDown = false
                velocity?.addMovement(event)
                velocity?.computeCurrentVelocity(1_000)
                val density = resources.displayMetrics.density.coerceAtLeast(0.01f)
                val vx = -(velocity?.xVelocity ?: 0f) / density
                val vy = -(velocity?.yVelocity ?: 0f) / density
                velocity?.recycle()
                velocity = null
                if (dragging) {
                    dragging = false
                    emitPhase(SCROLL_PHASE_END_DRAG, vx, vy)
                    startMomentumWatch()
                } else if (touchHeldMomentum) {
                    // A tap over content still moving only stopped it: the
                    // momentum that began still has to end once.
                    startMomentumWatch()
                }
                touchHeldMomentum = false
            }
        }
    }

    private fun emitPhase(phase: Int, vx: Float, vy: Float) {
        val density = resources.displayMetrics.density.coerceAtLeast(0.01f)
        scrollPhase?.invoke(
            phase,
            activeScroll.scrollX / density,
            activeScroll.scrollY / density,
            vx,
            vy,
        )
    }

    private val momentumFrame = object : Choreographer.FrameCallback {
        override fun doFrame(frameTimeNanos: Long) {
            if (!momentumWatching) return
            val x = activeScroll.scrollX
            val y = activeScroll.scrollY
            if (x == momentumLastX && y == momentumLastY) {
                momentumStableFrames += 1
            } else {
                momentumStableFrames = 0
                momentumLastX = x
                momentumLastY = y
            }
            if (
                pamMomentumEnded(
                    momentumStableFrames,
                    configurable().restsAt(if (horizontal) x else y),
                )
            ) {
                momentumWatching = false
                emitPhase(SCROLL_PHASE_MOMENTUM_END, 0f, 0f)
                return
            }
            Choreographer.getInstance().postFrameCallback(this)
        }
    }

    private fun startMomentumWatch() {
        stopMomentumWatch()
        momentumWatching = true
        momentumStableFrames = 0
        momentumLastX = activeScroll.scrollX
        momentumLastY = activeScroll.scrollY
        Choreographer.getInstance().postFrameCallback(momentumFrame)
    }

    private fun stopMomentumWatch() {
        if (!momentumWatching) return
        momentumWatching = false
        Choreographer.getInstance().removeFrameCallback(momentumFrame)
    }

    private fun dismissKeyboard() {
        val focused = rootView.findFocus() ?: return
        (context.getSystemService(Context.INPUT_METHOD_SERVICE) as InputMethodManager)
            .hideSoftInputFromWindow(focused.windowToken, 0)
        focused.clearFocus()
    }

    private fun isDescendantOfContent(target: View): Boolean {
        var current: View? = target
        while (current != null) {
            if (current === content) return true
            current = current.parent as? View
        }
        return false
    }

    private fun configurable(): ConfigurableScroll =
        activeScroll as ConfigurableScroll

    private fun matchParentLayout(): LayoutParams =
        LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.MATCH_PARENT,
        )

    private fun contentLayout(): ViewGroup.LayoutParams =
        ViewGroup.LayoutParams(
            if (horizontal) {
                ViewGroup.LayoutParams.WRAP_CONTENT
            } else {
                ViewGroup.LayoutParams.MATCH_PARENT
            },
            if (horizontal) {
                ViewGroup.LayoutParams.MATCH_PARENT
            } else {
                ViewGroup.LayoutParams.WRAP_CONTENT
            },
        )

    private fun scrollXOf(view: View): Int = view.scrollX.coerceAtLeast(0)
    private fun scrollYOf(view: View): Int = view.scrollY.coerceAtLeast(0)

    private fun primaryMaxOffset(): Int =
        if (horizontal) {
            (content.width - activeScroll.width).coerceAtLeast(0)
        } else {
            (content.height - activeScroll.height).coerceAtLeast(0)
        }

    private fun primaryCurrentOffset(): Int =
        if (horizontal) scrollXOf(activeScroll) else scrollYOf(activeScroll)

    private fun scrollToPrimary(offset: Int) {
        val bounded = offset.coerceIn(0, primaryMaxOffset())
        if (bounded == primaryCurrentOffset()) return
        if (horizontal) {
            activeScroll.scrollTo(bounded, scrollYOf(activeScroll))
        } else {
            activeScroll.scrollTo(scrollXOf(activeScroll), bounded)
        }
    }

    private fun findDescendantByTestId(root: View, testId: String): View? {
        if (root.transitionName == testId) return root
        if (root !is ViewGroup) return null
        for (index in 0 until root.childCount) {
            findDescendantByTestId(root.getChildAt(index), testId)?.let {
                return it
            }
        }
        return null
    }

    private fun dp(value: Float): Int =
        (value * resources.displayMetrics.density + 0.5f).toInt()

    private interface ConfigurableScroll {
        var scrollingEnabled: Boolean
        var pagingEnabled: Boolean
        var snapIntervalPx: Int
        var decelerationRate: Float
        var dismissKeyboardOnDrag: Boolean

        /**
         * Ends a fling in progress now. `fling(0)` is not enough: the
         * scroller finishes on its next frame at the fling's start position
         * and computeScroll() moves the view back, undoing a jump made in
         * between. A synthetic down/cancel aborts it like a finger would.
         */
        fun stopFling()

        /** Whether a release can rest at [offset] on the scroll axis ([pamRestsOnSnap]). */
        fun restsAt(offset: Int): Boolean
    }

    private class PamVerticalScrollView(
        context: Context,
        private val dismissKeyboard: () -> Unit,
        private val scheduleSnap: (View, Runnable) -> Unit,
    ) : ScrollView(context), ConfigurableScroll, PamDragOwner {
        override var scrollingEnabled = true
        override var pagingEnabled = false
        override var snapIntervalPx = 0
        override var decelerationRate = NORMAL_DECELERATION_RATE
        override var dismissKeyboardOnDrag = false
        private var flingStarted = false
        private var gestureStartScroll = 0
        private var gestureActive = false
        private var nestedGestureList: PamRecyclerList? = null
        private var nestedGestureDownY = 0f
        private var staleGesture = false
        private val touch = ScrollTouchTracker(context)

        override fun stopFling() {
            val now = android.os.SystemClock.uptimeMillis()
            val down = MotionEvent.obtain(now, now, MotionEvent.ACTION_DOWN, 0f, 0f, 0)
            val cancel = MotionEvent.obtain(now, now, MotionEvent.ACTION_CANCEL, 0f, 0f, 0)
            try {
                super.onTouchEvent(down)
                super.onTouchEvent(cancel)
            } finally {
                down.recycle()
                cancel.recycle()
            }
            flingStarted = false
            stopNestedScroll()
            parent?.requestDisallowInterceptTouchEvent(false)
        }

        override fun onInterceptTouchEvent(event: MotionEvent): Boolean {
            if (event.actionMasked == MotionEvent.ACTION_DOWN) staleGesture = false
            if (!scrollingEnabled || staleGesture) return false
            // A child that consumes ACTION_DOWN hides it from onTouchEvent:
            // the paging start offset is recorded here too.
            when (event.actionMasked) {
                MotionEvent.ACTION_DOWN -> {
                    flingStarted = false
                    gestureStartScroll = scrollY
                    gestureActive = true
                }
                MotionEvent.ACTION_UP, MotionEvent.ACTION_CANCEL -> gestureActive = false
            }
            if (event.actionMasked == MotionEvent.ACTION_DOWN) {
                nestedGestureList = overflowingListAt(event)
                nestedGestureDownY = event.y
            }
            if (event.actionMasked == MotionEvent.ACTION_MOVE) {
                nestedGestureList?.let { list ->
                    val direction = if (event.y - nestedGestureDownY < 0f) 1 else -1
                    if (list.canScrollInDirection(direction)) return false
                    nestedGestureList = null
                }
            }
            val intercepted = try {
                super.onInterceptTouchEvent(event)
            } catch (error: IllegalArgumentException) {
                abandonStaleGesture(error, event, fromTouch = false)
                return false
            }
            if (nestedGestureList != null) {
                if (
                    event.actionMasked == MotionEvent.ACTION_UP ||
                    event.actionMasked == MotionEvent.ACTION_CANCEL
                ) {
                    nestedGestureList = null
                }
                return false
            }
            if (
                intercepted &&
                event.actionMasked == MotionEvent.ACTION_MOVE &&
                dismissKeyboardOnDrag
            ) {
                dismissKeyboard()
            }
            return intercepted
        }

        private fun overflowingListAt(event: MotionEvent): PamRecyclerList? {
            val screenX = event.rawX.toInt()
            val screenY = event.rawY.toInt()
            fun visit(view: View): PamRecyclerList? {
                val rect = Rect()
                if (!view.getGlobalVisibleRect(rect) || !rect.contains(screenX, screenY)) {
                    return null
                }
                if (view is PamRecyclerList && view.hasScrollableContent()) return view
                if (view !is ViewGroup) return null
                for (index in view.childCount - 1 downTo 0) {
                    visit(view.getChildAt(index))?.let { return it }
                }
                return null
            }
            return getChildAt(0)?.let(::visit)
        }

        override fun onTouchEvent(event: MotionEvent): Boolean {
            if (event.actionMasked == MotionEvent.ACTION_DOWN) staleGesture = false
            if (!scrollingEnabled) return false
            if (staleGesture) return true
            if (event.actionMasked == MotionEvent.ACTION_DOWN) {
                flingStarted = false
                gestureStartScroll = scrollY
                gestureActive = true
            }
            touch.observe(event)
            val handled = try {
                super.onTouchEvent(event)
            } catch (error: IllegalArgumentException) {
                abandonStaleGesture(error, event, fromTouch = true)
                return true
            }
            if (handled && event.actionMasked == MotionEvent.ACTION_UP) {
                if (!touch.moved) performClick()
                if (!flingStarted) scheduleSnap(this, Runnable(::snapToNearest))
            }
            touch.finish(event)
            if (
                event.actionMasked == MotionEvent.ACTION_UP ||
                event.actionMasked == MotionEvent.ACTION_CANCEL
            ) {
                gestureActive = false
            }
            return handled
        }

        /**
         * Platform bug (every API level): on ACTION_POINTER_UP,
         * HorizontalScrollView.onInterceptTouchEvent and ScrollView.onTouchEvent
         * read the position of their active pointer without checking that it
         * is still in the event. When it is not (a multi-touch gesture whose
         * pointers the view did not all see), MotionEvent.getX(-1) throws
         * IllegalArgumentException and the app dies. The other two callbacks
         * are guarded too, for vendor builds of the same code. Like React
         * Native, the exception is swallowed; the
         * platform scroll and this view then drop the gesture as on
         * ACTION_CANCEL and ignore its remaining events until the next
         * ACTION_DOWN, so a later move or release neither scrolls from a
         * stale pointer nor clicks. A drag that had moved the content still
         * rests on a page or snap point.
         */
        private fun abandonStaleGesture(
            error: IllegalArgumentException,
            event: MotionEvent,
            fromTouch: Boolean,
        ) {
            if (event.actionMasked != MotionEvent.ACTION_POINTER_UP) throw error
            staleGesture = true
            nestedGestureList = null
            gestureActive = false
            val cancel = MotionEvent.obtain(event).apply { action = MotionEvent.ACTION_CANCEL }
            try {
                if (fromTouch) super.onTouchEvent(cancel) else super.onInterceptTouchEvent(cancel)
                touch.finish(cancel)
            } finally {
                cancel.recycle()
            }
            if (fromTouch && !flingStarted) scheduleSnap(this, Runnable(::snapToNearest))
        }

        override fun performClick(): Boolean = super.performClick()

        override val scrollsContent: Boolean get() = true

        override fun dragOwnership(horizontal: Boolean, fingerSign: Int): Int =
            if (scrollingEnabled && !horizontal && canScrollVertically(-fingerSign)) {
                PamGestureArbiter.DIRECTIONAL
            } else {
                PamGestureArbiter.NONE
            }

        override fun fling(velocityY: Int) {
            flingStarted = true
            val velocity = adjustedVelocity(velocityY, decelerationRate)
            if (snapExtent() > 0) {
                val start = if (gestureActive) gestureStartScroll else scrollY
                snapOnePage(start, scrollY, velocity, snapExtent(), maxScroll()) {
                    smoothScrollTo(0, it)
                }
            } else {
                super.fling(velocity)
            }
        }

        private fun snapToNearest() {
            val extent = snapExtent()
            if (extent > 0) {
                smoothScrollTo(
                    0,
                    pamOnePageTarget(gestureStartScroll, scrollY, 0, extent, maxScroll()),
                )
            }
        }

        override fun restsAt(offset: Int): Boolean = pamRestsOnSnap(offset, snapExtent(), maxScroll())

        private fun snapExtent(): Int =
            when {
                snapIntervalPx > 0 -> snapIntervalPx
                pagingEnabled -> height - paddingTop - paddingBottom
                else -> 0
            }.coerceAtLeast(0)

        private fun maxScroll(): Int =
            max(
                0,
                (getChildAt(0)?.height ?: 0) -
                    height +
                    paddingTop +
                    paddingBottom,
            )
    }

    private class PamHorizontalScrollView(
        context: Context,
        private val dismissKeyboard: () -> Unit,
        private val scheduleSnap: (View, Runnable) -> Unit,
    ) : HorizontalScrollView(context), ConfigurableScroll, PamDragOwner {
        override var scrollingEnabled = true
        override var pagingEnabled = false
        override var snapIntervalPx = 0
        override var decelerationRate = NORMAL_DECELERATION_RATE
        override var dismissKeyboardOnDrag = false
        private var flingStarted = false
        private var gestureStartScroll = 0
        private var gestureActive = false
        private var staleGesture = false
        private val touch = ScrollTouchTracker(context)

        override fun stopFling() {
            val now = android.os.SystemClock.uptimeMillis()
            val down = MotionEvent.obtain(now, now, MotionEvent.ACTION_DOWN, 0f, 0f, 0)
            val cancel = MotionEvent.obtain(now, now, MotionEvent.ACTION_CANCEL, 0f, 0f, 0)
            try {
                super.onTouchEvent(down)
                super.onTouchEvent(cancel)
            } finally {
                down.recycle()
                cancel.recycle()
            }
            flingStarted = false
            stopNestedScroll()
            parent?.requestDisallowInterceptTouchEvent(false)
        }

        override fun onInterceptTouchEvent(event: MotionEvent): Boolean {
            if (event.actionMasked == MotionEvent.ACTION_DOWN) staleGesture = false
            if (!scrollingEnabled || staleGesture) return false
            // Pressable pages consume ACTION_DOWN, so onTouchEvent first sees
            // the gesture at the intercepted MOVE: the page it started on is
            // only known here (else a fling pages from the dragged offset).
            trackInterceptedGesture(event)
            val intercepted = try {
                super.onInterceptTouchEvent(event)
            } catch (error: IllegalArgumentException) {
                abandonStaleGesture(error, event, fromTouch = false)
                return false
            }
            if (
                intercepted &&
                event.actionMasked == MotionEvent.ACTION_MOVE &&
                dismissKeyboardOnDrag
            ) {
                dismissKeyboard()
            }
            return intercepted
        }

        private fun trackInterceptedGesture(event: MotionEvent) {
            when (event.actionMasked) {
                MotionEvent.ACTION_DOWN -> {
                    flingStarted = false
                    gestureStartScroll = scrollX
                    gestureActive = true
                }
                MotionEvent.ACTION_UP, MotionEvent.ACTION_CANCEL -> gestureActive = false
            }
        }

        override fun onTouchEvent(event: MotionEvent): Boolean {
            if (event.actionMasked == MotionEvent.ACTION_DOWN) staleGesture = false
            if (!scrollingEnabled) return false
            if (staleGesture) return true
            if (event.actionMasked == MotionEvent.ACTION_DOWN) {
                flingStarted = false
                gestureStartScroll = scrollX
                gestureActive = true
            }
            touch.observe(event)
            val handled = try {
                super.onTouchEvent(event)
            } catch (error: IllegalArgumentException) {
                abandonStaleGesture(error, event, fromTouch = true)
                return true
            }
            if (handled && event.actionMasked == MotionEvent.ACTION_UP) {
                if (!touch.moved) performClick()
                if (!flingStarted) scheduleSnap(this, Runnable(::snapToNearest))
            }
            touch.finish(event)
            if (
                event.actionMasked == MotionEvent.ACTION_UP ||
                event.actionMasked == MotionEvent.ACTION_CANCEL
            ) {
                gestureActive = false
            }
            return handled
        }

        /** See [PamVerticalScrollView.abandonStaleGesture]. */
        private fun abandonStaleGesture(
            error: IllegalArgumentException,
            event: MotionEvent,
            fromTouch: Boolean,
        ) {
            if (event.actionMasked != MotionEvent.ACTION_POINTER_UP) throw error
            staleGesture = true
            gestureActive = false
            val cancel = MotionEvent.obtain(event).apply { action = MotionEvent.ACTION_CANCEL }
            try {
                if (fromTouch) super.onTouchEvent(cancel) else super.onInterceptTouchEvent(cancel)
                touch.finish(cancel)
            } finally {
                cancel.recycle()
            }
            if (fromTouch && !flingStarted) scheduleSnap(this, Runnable(::snapToNearest))
        }

        override fun performClick(): Boolean = super.performClick()

        override val scrollsContent: Boolean get() = true

        override fun dragOwnership(horizontal: Boolean, fingerSign: Int): Int =
            if (scrollingEnabled && horizontal && canScrollHorizontally(-fingerSign)) {
                PamGestureArbiter.DIRECTIONAL
            } else {
                PamGestureArbiter.NONE
            }

        override fun fling(velocityX: Int) {
            flingStarted = true
            val velocity = adjustedVelocity(velocityX, decelerationRate)
            if (snapExtent() > 0) {
                val start = if (gestureActive) gestureStartScroll else scrollX
                snapOnePage(start, scrollX, velocity, snapExtent(), maxScroll()) {
                    smoothScrollTo(it, 0)
                }
            } else {
                super.fling(velocity)
            }
        }

        private fun snapToNearest() {
            val extent = snapExtent()
            if (extent > 0) {
                smoothScrollTo(
                    pamOnePageTarget(gestureStartScroll, scrollX, 0, extent, maxScroll()),
                    0,
                )
            }
        }

        override fun restsAt(offset: Int): Boolean = pamRestsOnSnap(offset, snapExtent(), maxScroll())

        private fun snapExtent(): Int =
            when {
                snapIntervalPx > 0 -> snapIntervalPx
                pagingEnabled -> width - paddingLeft - paddingRight
                else -> 0
            }.coerceAtLeast(0)

        private fun maxScroll(): Int =
            max(
                0,
                (getChildAt(0)?.width ?: 0) -
                    width +
                    paddingLeft +
                    paddingRight,
            )
    }

    private class ScrollTouchTracker(context: Context) {
        private val slop = ViewConfiguration.get(context).scaledTouchSlop
        private var downX = 0f
        private var downY = 0f
        var moved = false
            private set

        fun observe(event: MotionEvent) {
            when (event.actionMasked) {
                MotionEvent.ACTION_DOWN -> {
                    downX = event.x
                    downY = event.y
                    moved = false
                }
                MotionEvent.ACTION_MOVE -> {
                    if (
                        abs(event.x - downX) > slop ||
                        abs(event.y - downY) > slop
                    ) {
                        moved = true
                    }
                }
            }
        }

        fun finish(event: MotionEvent) {
            if (
                event.actionMasked == MotionEvent.ACTION_UP ||
                event.actionMasked == MotionEvent.ACTION_CANCEL
            ) {
                moved = false
            }
        }
    }

    internal companion object {
        const val SCROLL_PHASE_BEGIN_DRAG = 1
        const val SCROLL_PHASE_END_DRAG = 2
        const val SCROLL_PHASE_MOMENTUM_END = 3
        const val MOMENTUM_STABLE_FRAMES = 3
        /** Stable frames after which a paging scroll ends its momentum off a snap point (no snap came). */
        const val MOMENTUM_SNAP_WAIT_FRAMES = 30
        const val SCROLL_TARGET_START = 1
        const val SCROLL_TARGET_CENTER = 2
        const val SCROLL_TARGET_END = 3
        const val OVER_SCROLL_ALWAYS_VALUE = 2
        const val OVER_SCROLL_NEVER_VALUE = 3
        const val KEYBOARD_DISMISS_NONE = 1
        const val KEYBOARD_DISMISS_INTERACTIVE = 3
        const val NORMAL_DECELERATION_RATE = 0.985f
        const val MAX_OFFSET_ANIMATION_MS = 2_000L
        // Material supporting text (helper/error/counter) occupies 20dp with a
        // 4dp top gap. Keeping this full strip visible prevents focused fields
        // from touching the IME and hiding their validation state.
        const val KEYBOARD_TARGET_CLEARANCE_DP = 24f

        fun alignedTargetOffset(
            targetStart: Int,
            targetExtent: Int,
            viewportExtent: Int,
            alignment: Int,
        ): Int {
            val available = (viewportExtent - targetExtent).coerceAtLeast(0)
            val adjustment = when (alignment) {
                SCROLL_TARGET_CENTER -> available / 2
                SCROLL_TARGET_END -> available
                else -> 0
            }
            return (targetStart - adjustment).coerceAtLeast(0)
        }

        fun adjustedVelocity(velocity: Int, rate: Float): Int =
            (velocity * (rate / NORMAL_DECELERATION_RATE)).roundToInt()

        fun nearestSnap(position: Int, extent: Int): Int =
            (position.toFloat() / extent).roundToInt() * extent

        fun snapOnePage(
            startPosition: Int,
            position: Int,
            velocity: Int,
            extent: Int,
            maxScroll: Int,
            scroll: (Int) -> Unit,
        ) {
            scroll(pamOnePageTarget(startPosition, position, velocity, extent, maxScroll))
        }
    }
}

/**
 * Whether a released paging or snapping scroll can rest at [offset]: on a
 * multiple of [extent] or at either end, the only targets of
 * [pamOnePageTarget]. Without paging or snapping ([extent] 0) any offset is.
 */
internal fun pamRestsOnSnap(offset: Int, extent: Int, maxScroll: Int): Boolean =
    extent <= 0 || offset <= 0 || offset >= maxScroll || offset % extent == 0

/**
 * Momentum end after a release: the offset has not moved for
 * [PamScrollContainer.MOMENTUM_STABLE_FRAMES] frames and rests where a release
 * can rest. A paging release without a fling posts its snap, and a busy main
 * thread can run frames before it starts (its first step can round to no
 * pixel): those stable frames sit at the dragged offset, between pages, and
 * reporting them would give PHP the page the scroll is leaving. Off a snap
 * point the end waits for the snap, up to
 * [PamScrollContainer.MOMENTUM_SNAP_WAIT_FRAMES] stable frames (a layout or a
 * contentOffset can leave the offset there with no snap to come).
 */
internal fun pamMomentumEnded(stableFrames: Int, restsHere: Boolean): Boolean =
    stableFrames >= PamScrollContainer.MOMENTUM_STABLE_FRAMES &&
        (restsHere || stableFrames >= PamScrollContainer.MOMENTUM_SNAP_WAIT_FRAMES)

/**
 * Where a paging gesture that began at [startPosition] and let go at
 * [position] comes to rest. A fast fling or a drag beyond 18% of a page moves
 * one page past the page nearest to where it began, in its direction, but
 * never past the page the finger let go on; anything else rests on the page
 * boundary (or the end of a partial final page) nearest to [position].
 *
 * A gesture usually begins at rest on a page, so this is one page forward,
 * one back, or the same page. A touch that caught the pager while it was
 * still settling begins between two pages: a tap (no displacement) then
 * rests on the nearest page, as on iOS and with AndroidX ViewPager, rather
 * than one page away from the page nearest to where it was caught (a tap at
 * 60% of the way to page 1 used to send the pager back to page 0), and a
 * second swipe that caught it near page 1 still goes on to page 2.
 */
internal fun pamOnePageTarget(
    startPosition: Int,
    position: Int,
    velocity: Int,
    extent: Int,
    maxScroll: Int,
): Int {
    if (extent <= 0) return position.coerceIn(0, maxScroll)
    val displacement = position - startPosition
    val direction = when {
        velocity > 350 -> 1
        velocity < -350 -> -1
        displacement > extent * 0.18f -> 1
        displacement < -extent * 0.18f -> -1
        else -> 0
    }
    val startPage = (startPosition.toFloat() / extent).roundToInt()
    return when (direction) {
        1 -> (minOf(Math.floorDiv(position, extent), startPage) + 1) * extent
        -1 -> (maxOf(-Math.floorDiv(-position, extent), startPage) - 1) * extent
        else -> {
            // The end of a partial final page is a resting place too.
            val clamped = position.coerceIn(0, maxScroll)
            val before = Math.floorDiv(clamped, extent) * extent
            val after = minOf(before + extent, maxScroll)
            if (clamped - before < after - clamped) before else after
        }
    }.coerceIn(0, maxScroll)
}

/**
 * Translation of a sticky ScrollView child whose margin box starts at [top]
 * and spans [extent]: pinned at the viewport top once scrolled past, pushed
 * away by the next sticky margin box at [nextTop].
 */
/** Offset at [fraction] of a glide from [from] to [to], rounded to whole pixels. */
/** True when a pending offset request matches the running glide's target. */
internal fun pamRequestKeepsGlide(
    hasX: Boolean,
    requestedX: Int,
    hasY: Boolean,
    requestedY: Int,
    targetX: Int,
    targetY: Int,
): Boolean = (!hasX || requestedX == targetX) && (!hasY || requestedY == targetY)

internal fun pamLerpOffset(from: Int, to: Int, fraction: Float): Int =
    (from + (to - from) * fraction.coerceIn(0f, 1f)).roundToInt()

internal fun stickyPinOffset(
    scrollOffset: Int,
    top: Int,
    extent: Int,
    nextTop: Int?,
    horizontal: Boolean,
): Int {
    if (horizontal || scrollOffset <= top) return 0
    val limit = nextTop?.let { (it - top - extent).coerceAtLeast(0) } ?: Int.MAX_VALUE
    return minOf(scrollOffset - top, limit)
}

/**
 * Where an animated scroll from [current] to [target] starts gliding: more
 * than two viewports away it first jumps to one viewport short of the target
 * (Instagram/RN-like scroll-to-top), so the animation crosses one screen of
 * rows instead of every row in between.
 */
internal fun longGlideStart(current: Int, target: Int, viewport: Int): Int {
    if (viewport <= 0) return current
    val distance = target - current
    if (kotlin.math.abs(distance) <= 2 * viewport) return current
    return if (distance < 0) target + viewport else target - viewport
}
