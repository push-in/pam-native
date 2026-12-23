package dev.pam.nativeapp.render

import android.content.Intent
import android.os.Handler
import android.os.Looper
import android.view.Choreographer
import android.view.ViewTreeObserver
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.PamTestActivity
import dev.pam.nativeapp.RuntimeDeliveries
import dev.pam.nativeapp.postRuntimeDelivery
import dev.pam.nativeapp.protocol.Mutation
import dev.pam.nativeapp.protocol.NodeKind
import dev.pam.nativeapp.protocol.NodeSpec
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class PamRuntimeBatchOrderInstrumentedTest {
    @Test
    fun dependentPatchesWaitForTheirParentsWhileTheMainThreadIsBusy() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = instrumentation.startActivitySync(
            Intent(instrumentation.targetContext, PamTestActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        ) as PamTestActivity
        val main = Handler(Looper.getMainLooper())
        val delivered = CopyOnWriteArrayList<Int>()
        val failures = CopyOnWriteArrayList<Throwable>()
        lateinit var renderer: PamRenderer
        fun deliver(sequence: Int, mutations: List<Mutation>) = Runnable {
            try {
                renderer.commit(listOf(mutations))
                delivered.add(sequence)
            } catch (failure: Throwable) {
                failures.add(failure)
            }
        }
        fun create(id: Long, parent: Long, kind: NodeKind) =
            Mutation.Create(NodeSpec(id, parent, 0, kind, emptyMap()))
        try {
            instrumentation.runOnMainSync {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                // A preceding plain post: with no barrier up, runtime deliveries keep its order.
                main.post(deliver(1, listOf(create(1, 0, NodeKind.SCREEN), Mutation.SetRoot(1))))
                // Both arrive before the main thread can drain either one.
                main.postRuntimeDelivery(deliver(2, listOf(create(2, 1, NodeKind.ROW))))
                main.postRuntimeDelivery(deliver(3, listOf(create(3, 2, NodeKind.TEXT))))
            }
            instrumentation.waitForIdleSync()
            assertNull(failures.firstOrNull()?.stackTraceToString(), failures.firstOrNull())
            assertEquals(listOf(1, 2, 3), delivered.toList())
        } finally {
            instrumentation.runOnMainSync { renderer.close(); activity.finish() }
        }
    }

    /**
     * Board #924: once a view asked for a traversal, the window holds
     * synchronous messages behind a barrier until that traversal ran. A batch
     * delivered behind it could only ask for the frame after, so the frame
     * already on its way drew without a state that was decoded in time.
     */
    @Test
    fun aBatchThatArrivesWithATraversalPendingMountsInThatFrame() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = instrumentation.startActivitySync(
            Intent(instrumentation.targetContext, PamTestActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        ) as PamTestActivity
        val main = Handler(Looper.getMainLooper())
        val order = CopyOnWriteArrayList<String>()
        val done = CountDownLatch(1)
        try {
            instrumentation.waitForIdleSync()
            instrumentation.runOnMainSync {
                val decor = activity.window.decorView
                decor.viewTreeObserver.addOnPreDrawListener(
                    object : ViewTreeObserver.OnPreDrawListener {
                        override fun onPreDraw(): Boolean {
                            decor.viewTreeObserver.removeOnPreDrawListener(this)
                            order.add("traversal")
                            return true
                        }
                    },
                )
                // The traversal is scheduled (and the barrier up) before the
                // batch arrives, as when a view invalidated in the last frame.
                decor.requestLayout()
                main.postRuntimeDelivery {
                    order.add("delivery")
                    // What PamRuntime does with a non-interactive batch.
                    Choreographer.getInstance().postFrameCallback { order.add("mount") }
                }
                // Control: a plain post waits for the traversal, so the
                // barrier was really up when the batch was delivered.
                main.post {
                    order.add("synchronous")
                    done.countDown()
                }
            }
            assertTrue("the traversal never ran: $order", done.await(5, TimeUnit.SECONDS))
            assertEquals(listOf("delivery", "mount", "traversal", "synchronous"), order.toList())
        } finally {
            instrumentation.runOnMainSync { activity.finish() }
        }
    }

    /**
     * Board #1057: a batch decoded while the UI thread is inside a long frame
     * must show in the next frame. When the long frame ends, the vsync of the
     * next one is dispatched with its (earlier) vsync timestamp, ahead of the
     * delivery message, so only a frame callback that the worker registered
     * itself mounts the batch before that frame's traversal.
     */
    @Test
    fun aBatchDecodedDuringALongFrameMountsInTheNextFrame() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = instrumentation.startActivitySync(
            Intent(instrumentation.targetContext, PamTestActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        ) as PamTestActivity
        val main = Handler(Looper.getMainLooper())
        val order = CopyOnWriteArrayList<String>()
        val done = CountDownLatch(1)
        val posted = CountDownLatch(1)
        var created: RuntimeDeliveries? = null
        try {
            instrumentation.waitForIdleSync()
            instrumentation.runOnMainSync {
                val deliveries = RuntimeDeliveries(main, Choreographer.getInstance())
                created = deliveries
                deliveries.onDrainedInFrame = { order.add("mount") }
                val decor = activity.window.decorView
                decor.viewTreeObserver.addOnPreDrawListener(
                    object : ViewTreeObserver.OnPreDrawListener {
                        var frames = 0
                        override fun onPreDraw(): Boolean {
                            frames++
                            if (frames == 1) {
                                // Asks for the next frame: its vsync arrives
                                // (and is timestamped) while this one blocks.
                                decor.requestLayout()
                                Thread({
                                    Thread.sleep(LONG_FRAME_MS / 2)
                                    // What PamRuntime.onNativeBatch does on the worker.
                                    deliveries.post(beforeNextFrame = true) { order.add("delivery") }
                                    // Control: a plain message from the worker at the same time.
                                    main.postRuntimeDelivery { order.add("message") }
                                    posted.countDown()
                                }, "pam-test-worker").start()
                                posted.await(5, TimeUnit.SECONDS)
                                Thread.sleep(LONG_FRAME_MS / 2)
                            } else {
                                decor.viewTreeObserver.removeOnPreDrawListener(this)
                                order.add("traversal")
                                main.postRuntimeDelivery { done.countDown() }
                            }
                            return true
                        }
                    },
                )
                decor.requestLayout()
            }
            assertTrue("the next frame never ran: $order", done.await(5, TimeUnit.SECONDS))
            instrumentation.waitForIdleSync()
            // The control lands after the traversal: the race was reproduced.
            assertEquals(listOf("delivery", "mount", "traversal", "message"), order.toList())
        } finally {
            instrumentation.runOnMainSync {
                created?.clear()
                activity.finish()
            }
        }
    }

    private companion object {
        /** Several vsync periods at 60 Hz. */
        const val LONG_FRAME_MS = 80L
    }
}
