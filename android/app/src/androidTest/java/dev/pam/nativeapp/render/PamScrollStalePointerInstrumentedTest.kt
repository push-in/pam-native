package dev.pam.nativeapp.render

import android.app.Instrumentation
import android.content.Intent
import android.os.SystemClock
import android.view.InputDevice
import android.view.MotionEvent
import android.view.View
import android.view.ViewGroup
import android.widget.FrameLayout
import android.widget.LinearLayout
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.PamTestActivity
import org.junit.Assert.assertEquals
import org.junit.Test
import org.junit.runner.RunWith

/**
 * On ACTION_POINTER_UP, HorizontalScrollView.onInterceptTouchEvent and
 * ScrollView.onTouchEvent read their active pointer's position without
 * checking that it is in the event, so a multi-touch release whose pointers
 * the view never saw threw `IllegalArgumentException: invalid pointerIndex -1`
 * and killed the app. The scroll now drops that gesture (no crash, no scroll
 * from the stale pointer, no click) and the next gesture scrolls normally.
 *
 * [horizontalInterceptSurvivesPointerUpOfUnseenPointer] (the reported crash
 * stack) and [verticalDragSurvivesPointerUpOfUnseenPointer] crash without the
 * guard; the other two cover the callbacks that AOSP does not crash in.
 */
@RunWith(AndroidJUnit4::class)
class PamScrollStalePointerInstrumentedTest {
    @Test
    fun horizontalInterceptSurvivesPointerUpOfUnseenPointer() = run(horizontal = true, pressablePages = true)

    @Test
    fun horizontalDragSurvivesPointerUpOfUnseenPointer() = run(horizontal = true, pressablePages = false)

    @Test
    fun verticalInterceptSurvivesPointerUpOfUnseenPointer() = run(horizontal = false, pressablePages = true)

    @Test
    fun verticalDragSurvivesPointerUpOfUnseenPointer() = run(horizontal = false, pressablePages = false)

    /**
     * [pressablePages]: the pages consume ACTION_DOWN, so the stale release
     * reaches onInterceptTouchEvent (the reported crash stack). Otherwise the scroll
     * view owns the gesture, drags, and the release reaches onTouchEvent.
     */
    private fun run(horizontal: Boolean, pressablePages: Boolean) {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        lateinit var scroll: PamScrollContainer
        lateinit var native: ViewGroup
        var clicks = 0
        try {
            instrumentation.runOnMainSync {
                scroll = PamScrollContainer(activity).apply {
                    setHorizontal(horizontal)
                    setPagingEnabled(true)
                    insert(LinearLayout(activity).apply {
                        orientation = if (horizontal) LinearLayout.HORIZONTAL else LinearLayout.VERTICAL
                        repeat(PAGES) {
                            addView(View(activity).apply {
                                if (pressablePages) {
                                    isClickable = true
                                    setOnClickListener { clicks++ }
                                }
                            }, LinearLayout.LayoutParams(PAGE, PAGE))
                        }
                    })
                }
                activity.host.addView(scroll, FrameLayout.LayoutParams(PAGE, PAGE))
                relayout(activity.host)
                native = scroll.getChildAt(0) as ViewGroup
                native.setOnClickListener { clicks++ }
            }
            instrumentation.waitForIdleSync()

            val start = SystemClock.uptimeMillis()
            var time = start
            fun send(action: Int, ids: IntArray, along: FloatArray) {
                time += FRAME_MS
                val event = touch(start, time, action, ids, along, horizontal)
                try {
                    native.dispatchTouchEvent(event)
                } finally {
                    event.recycle()
                }
            }
            instrumentation.runOnMainSync {
                send(MotionEvent.ACTION_DOWN, intArrayOf(0), floatArrayOf(250f))
                if (!pressablePages) {
                    // A real drag: the platform scroll is dragging when the
                    // stale release arrives.
                    for (at in floatArrayOf(220f, 180f, 130f)) {
                        send(MotionEvent.ACTION_MOVE, intArrayOf(0), floatArrayOf(at))
                    }
                }
                // The crash: POINTER_UP(0), id[0]=2, pointerCount=3, while the
                // view's active pointer is 0, which the event does not carry.
                send(
                    MotionEvent.ACTION_POINTER_UP,
                    intArrayOf(2, 3, 4),
                    floatArrayOf(130f, 140f, 150f),
                )
                // The rest of that gesture moves back past the start; it must
                // neither scroll nor click.
                for (at in floatArrayOf(160f, 220f, 290f)) {
                    send(MotionEvent.ACTION_MOVE, intArrayOf(3, 4), floatArrayOf(at, at + 10f))
                }
                send(MotionEvent.ACTION_POINTER_UP or (1 shl MotionEvent.ACTION_POINTER_INDEX_SHIFT), intArrayOf(3, 4), floatArrayOf(290f, 300f))
                send(MotionEvent.ACTION_UP, intArrayOf(3), floatArrayOf(290f))
            }
            // The abandoned drag rests on the page it had moved toward (past
            // 18 % of a page); the abandoned intercept never moved.
            val rested = if (pressablePages) 0 else PAGE
            assertEquals(rested, settledOffset(instrumentation, scroll, horizontal, rested))
            assertEquals(0, clicks)

            // The next gesture is not affected by the abandoned one.
            instrumentation.runOnMainSync {
                val next = SystemClock.uptimeMillis()
                time = next
                val positions = floatArrayOf(280f, 262f, 226f, 172f, 118f, 64f, 40f)
                positions.forEachIndexed { index, at ->
                    val action = if (index == 0) MotionEvent.ACTION_DOWN else MotionEvent.ACTION_MOVE
                    time += FRAME_MS
                    touch(next, time, action, intArrayOf(0), floatArrayOf(at), horizontal).also {
                        native.dispatchTouchEvent(it)
                        it.recycle()
                    }
                }
                time += FRAME_MS
                touch(next, time, MotionEvent.ACTION_UP, intArrayOf(0), floatArrayOf(24f), horizontal).also {
                    native.dispatchTouchEvent(it)
                    it.recycle()
                }
            }
            assertEquals(rested + PAGE, settledOffset(instrumentation, scroll, horizontal, rested + PAGE))
            assertEquals(0, clicks)
        } finally {
            activity.finish()
        }
    }

    private fun settledOffset(
        instrumentation: Instrumentation,
        scroll: PamScrollContainer,
        horizontal: Boolean,
        expected: Int,
    ): Int {
        val deadline = SystemClock.uptimeMillis() + 2_000L
        var offset = -1
        while (SystemClock.uptimeMillis() < deadline) {
            instrumentation.waitForIdleSync()
            instrumentation.runOnMainSync {
                val (x, y) = scroll.snapshotOffsetPixels()
                offset = if (horizontal) x else y
            }
            if (offset == expected) break
            SystemClock.sleep(50)
        }
        return offset
    }

    /** A finger event; [along] is each pointer's position on the scroll axis. */
    private fun touch(
        downTime: Long,
        time: Long,
        action: Int,
        ids: IntArray,
        along: FloatArray,
        horizontal: Boolean,
    ): MotionEvent {
        val properties = Array(ids.size) { index ->
            MotionEvent.PointerProperties().apply {
                id = ids[index]
                toolType = MotionEvent.TOOL_TYPE_FINGER
            }
        }
        val coords = Array(ids.size) { index ->
            MotionEvent.PointerCoords().apply {
                x = if (horizontal) along[index] else CROSS
                y = if (horizontal) CROSS else along[index]
                pressure = 1f
                size = 1f
            }
        }
        return MotionEvent.obtain(
            downTime, time, action, ids.size, properties, coords,
            0, 0, 1f, 1f, 0, 0, InputDevice.SOURCE_TOUCHSCREEN, 0,
        )
    }

    private fun launchActivity(instrumentation: Instrumentation): PamTestActivity {
        val intent = Intent(
            instrumentation.targetContext,
            PamTestActivity::class.java,
        ).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
        return instrumentation.startActivitySync(intent) as PamTestActivity
    }

    private fun relayout(host: View) {
        val spec = View.MeasureSpec.makeMeasureSpec(PAGE, View.MeasureSpec.EXACTLY)
        host.measure(spec, spec)
        host.layout(0, 0, PAGE, PAGE)
    }

    private companion object {
        const val PAGE = 300
        const val PAGES = 5
        const val CROSS = 150f
        const val FRAME_MS = 8L
    }
}
