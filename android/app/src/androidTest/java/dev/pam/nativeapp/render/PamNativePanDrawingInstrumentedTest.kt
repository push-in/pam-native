package dev.pam.nativeapp.render

import android.content.Intent
import android.graphics.Bitmap
import android.graphics.Color
import android.os.Handler
import android.os.HandlerThread
import android.os.SystemClock
import android.view.MotionEvent
import android.view.PixelCopy
import android.view.View
import android.widget.FrameLayout
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.PamTestActivity
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Test
import org.junit.runner.RunWith

/** What a native pan paints is the view's own transform, during the drag and after it. */
@RunWith(AndroidJUnit4::class)
class PamNativePanDrawingInstrumentedTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()

    @Test
    fun aPannedChildIsPaintedWhereItsTransformPutsIt() {
        assumeTrue("PixelCopy is API 26+", android.os.Build.VERSION.SDK_INT >= 26)
        val activity = instrumentation.startActivitySync(
            Intent(instrumentation.targetContext, PamTestActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        ) as PamTestActivity
        try {
            lateinit var surface: PamPressable
            lateinit var child: View
            instrumentation.runOnMainSync {
                activity.host.setBackgroundColor(Color.WHITE)
                child = View(activity).apply { setBackgroundColor(Color.RED) }
                surface = PamPressable(activity).apply {
                    addView(child, FrameLayout.LayoutParams(100, 100))
                    configureGesture(PamGestureConfig(2, true, 1, 1, 1, 1, 4f, 0L), callback = {}, nativeTransform = true)
                }
                activity.host.addView(surface, FrameLayout.LayoutParams(400, 400))
                surface.measure(exactly(400), exactly(400))
                surface.layout(0, 0, 400, 400)
                child.layout(0, 0, 100, 100)
            }
            val down = SystemClock.uptimeMillis()
            touch(surface, down, MotionEvent.ACTION_DOWN, 50f)
            for (y in listOf(80f, 120f, 160f, 200f)) touch(surface, down, MotionEvent.ACTION_MOVE, y)
            // A render of the app during the drag redraws the surface.
            instrumentation.runOnMainSync { surface.invalidate() }
            instrumentation.runOnMainSync { assertEquals(150f, child.translationY, 2f) }
            assertEquals("the dragged child follows the finger", Color.RED, pixel(activity, surface, 200))
            assertEquals("and is not painted further ahead", Color.WHITE, pixel(activity, surface, 350))
            touch(surface, down, MotionEvent.ACTION_UP, 200f)
            // The app animates or resets the same view once the gesture is over.
            instrumentation.runOnMainSync { child.translationY = 0f }
            assertEquals("the drag leaves no offset behind", Color.RED, pixel(activity, surface, 50))
            assertEquals(Color.WHITE, pixel(activity, surface, 200))
        } finally {
            instrumentation.runOnMainSync { activity.finish() }
        }
    }

    private fun exactly(size: Int) = View.MeasureSpec.makeMeasureSpec(size, View.MeasureSpec.EXACTLY)

    private fun touch(view: View, downAt: Long, action: Int, y: Float) {
        instrumentation.runOnMainSync {
            val origin = IntArray(2)
            view.getLocationOnScreen(origin)
            val event = MotionEvent.obtain(downAt, SystemClock.uptimeMillis(), action, origin[0] + 50f, origin[1] + y, 0)
            event.offsetLocation(-origin[0].toFloat(), -origin[1].toFloat())
            try { view.dispatchTouchEvent(event) } finally { event.recycle() }
        }
        Thread.sleep(32)
        instrumentation.waitForIdleSync()
    }

    private fun pixel(activity: PamTestActivity, view: View, y: Int): Int {
        instrumentation.waitForIdleSync()
        Thread.sleep(100)
        lateinit var bitmap: Bitmap
        val origin = IntArray(2)
        instrumentation.runOnMainSync {
            val decor = activity.window.decorView
            bitmap = Bitmap.createBitmap(decor.width, decor.height, Bitmap.Config.ARGB_8888)
            view.getLocationInWindow(origin)
        }
        val thread = HandlerThread("pam-native-pan-pixel").apply { start() }
        try {
            val done = CountDownLatch(1)
            var status = -1
            PixelCopy.request(activity.window, bitmap, { status = it; done.countDown() }, Handler(thread.looper))
            assertTrue("PixelCopy completed", done.await(5, TimeUnit.SECONDS))
            assertEquals(PixelCopy.SUCCESS, status)
            return bitmap.getPixel(origin[0] + 50, origin[1] + y)
        } finally {
            bitmap.recycle()
            thread.quitSafely()
        }
    }
}
