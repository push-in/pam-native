package dev.pam.nativeapp.render

import android.content.Intent
import android.os.Build
import android.os.SystemClock
import android.view.MotionEvent
import android.view.View
import android.view.ViewGroup
import android.view.WindowManager
import android.widget.EditText
import android.widget.FrameLayout
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.PamTestActivity
import dev.pam.nativeapp.modules.WindowModule
import dev.pam.nativeapp.protocol.EventKind
import dev.pam.nativeapp.protocol.Frame
import dev.pam.nativeapp.protocol.Mutation
import dev.pam.nativeapp.protocol.NodeKind
import dev.pam.nativeapp.protocol.NodeSpec
import dev.pam.nativeapp.protocol.PropKey
import dev.pam.nativeapp.protocol.PropValue
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

/**
 * Secure mode (Route::secure(), Screen::secure()) and the `sensitive`
 * property: FLAG_SECURE on every window the activity owns, touches through
 * another app's window dropped, and (API 34+) the content hidden from
 * accessibility services that are not accessibility tools.
 */
@RunWith(AndroidJUnit4::class)
class PamSecureContentInstrumentedTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()
    private val dataSensitivity = Build.VERSION.SDK_INT >= Build.VERSION_CODES.UPSIDE_DOWN_CAKE

    @Test
    fun secureModeProtectsTheScreenAndDropsObscuredTouches() = withRenderer { activity, renderer, presses ->
        mount(renderer, pressable(PAY, SCREEN, 0, "pay", Frame(20f, 100f, 320f, 64f)))
        val decor = activity.window.decorView

        // Without secure mode an obscured touch still lands: the drop below is the protection.
        assertFalse(decor.filterTouchesWhenObscured)
        assertEquals(listOf(PAY), tap(activity, "pay", obscured = true, presses))
        if (dataSensitivity) assertFalse(view(activity, "pay").isAccessibilityDataSensitive)

        secure(activity, true)
        assertTrue(activity.window.attributes.flags and WindowManager.LayoutParams.FLAG_SECURE != 0)
        assertTrue(decor.filterTouchesWhenObscured)
        assertEquals(emptyList<Long>(), tap(activity, "pay", obscured = true, presses))
        assertEquals(listOf(PAY), tap(activity, "pay", obscured = false, presses))
        if (dataSensitivity) {
            val pay = view(activity, "pay")
            assertTrue(pay.isAccessibilityDataSensitive)
            // Accessibility tools (TalkBack) still get the node; Android withholds
            // it only from services without isAccessibilityTool.
            instrumentation.runOnMainSync {
                val info = pay.createAccessibilityNodeInfo()
                assertNotNull(info)
                assertTrue(info.isAccessibilityDataSensitive)
            }
        }

        secure(activity, false)
        assertFalse(activity.window.attributes.flags and WindowManager.LayoutParams.FLAG_SECURE != 0)
        assertFalse(decor.filterTouchesWhenObscured)
        assertEquals(listOf(PAY), tap(activity, "pay", obscured = true, presses))
        if (dataSensitivity) assertFalse(view(activity, "pay").isAccessibilityDataSensitive)
    }

    @Test
    fun aViewResolvedOutsideTheSecureScreenIsHiddenWhenAttachedToIt() = withRenderer { activity, _, _ ->
        if (!dataSensitivity) return@withRenderer
        val late = View(activity)
        instrumentation.runOnMainSync {
            activity.host.addView(late, FrameLayout.LayoutParams(10, 10))
            // Android caches the inherited value: this one is "not sensitive".
            assertFalse(late.isAccessibilityDataSensitive)
            activity.host.removeView(late)
        }
        secure(activity, true)
        instrumentation.runOnMainSync { activity.host.addView(late, FrameLayout.LayoutParams(10, 10)) }
        instrumentation.waitForIdleSync()
        instrumentation.runOnMainSync { assertTrue(late.isAccessibilityDataSensitive) }
        secure(activity, false)
        instrumentation.runOnMainSync { assertFalse(late.isAccessibilityDataSensitive) }
    }

    @Test
    fun modalWindowsFollowSecureMode() = withRenderer { activity, renderer, presses ->
        secure(activity, true)
        mount(
            renderer,
            listOf(
                Mutation.Create(
                    spec(
                        MODAL, SCREEN, 0, NodeKind.MODAL,
                        mapOf(
                            PropKey.VISIBLE to PropValue.Flag(true),
                            PropKey.MODAL_PRESENTATION to PropValue.Integer(1),
                        ),
                    ),
                ),
                Mutation.Layout(MODAL, Frame(0f, 0f, 360f, 720f)),
            ) + pressable(PIN, MODAL, 0, "pin", Frame(20f, 200f, 320f, 64f)),
        )
        val pin = view(activity, "pin")
        val modalRoot = pin.rootView
        assertTrue("the Modal has its own window", modalRoot !== activity.window.decorView)
        assertTrue(windowFlags(modalRoot) and WindowManager.LayoutParams.FLAG_SECURE != 0)
        assertTrue(modalRoot.filterTouchesWhenObscured)
        assertEquals(emptyList<Long>(), tap(activity, "pin", obscured = true, presses))
        assertEquals(listOf(PIN), tap(activity, "pin", obscured = false, presses))
        if (dataSensitivity) assertTrue(pin.isAccessibilityDataSensitive)

        // Turned off and on again while the Modal is open.
        secure(activity, false)
        assertFalse(windowFlags(modalRoot) and WindowManager.LayoutParams.FLAG_SECURE != 0)
        assertFalse(modalRoot.filterTouchesWhenObscured)
        assertEquals(listOf(PIN), tap(activity, "pin", obscured = true, presses))
        secure(activity, true)
        assertTrue(windowFlags(modalRoot) and WindowManager.LayoutParams.FLAG_SECURE != 0)
        secure(activity, false)
    }

    @Test
    fun sensitiveNodesAndPasswordFieldsAreProtected() = withRenderer { activity, renderer, presses ->
        mount(
            renderer,
            listOf(
                Mutation.Create(spec(PASSWORD, SCREEN, 0, NodeKind.INPUT, mapOf(PropKey.SECURE to PropValue.Flag(true), PropKey.TEST_ID to PropValue.Text("password")))),
                Mutation.Layout(PASSWORD, Frame(20f, 40f, 320f, 48f)),
                Mutation.Create(spec(CARD_NUMBER, SCREEN, 1, NodeKind.INPUT, mapOf(PropKey.SENSITIVE to PropValue.Flag(true), PropKey.TEST_ID to PropValue.Text("card-number")))),
                Mutation.Layout(CARD_NUMBER, Frame(20f, 100f, 320f, 48f)),
                Mutation.Create(spec(PLAIN_INPUT, SCREEN, 2, NodeKind.INPUT, mapOf(PropKey.TEST_ID to PropValue.Text("name")))),
                Mutation.Layout(PLAIN_INPUT, Frame(20f, 160f, 320f, 48f)),
                Mutation.Create(spec(BALANCE, SCREEN, 3, NodeKind.TEXT, mapOf(PropKey.TEXT to PropValue.Text("R$ 1.234,56"), PropKey.SENSITIVE to PropValue.Flag(true), PropKey.TEST_ID to PropValue.Text("balance")))),
                Mutation.Layout(BALANCE, Frame(20f, 220f, 320f, 24f)),
                Mutation.Create(spec(PLAIN_TEXT, SCREEN, 4, NodeKind.TEXT, mapOf(PropKey.TEXT to PropValue.Text("Hello"), PropKey.TEST_ID to PropValue.Text("hello")))),
                Mutation.Layout(PLAIN_TEXT, Frame(20f, 250f, 320f, 24f)),
                // A sensitive container keeps its own view, and protects what is inside it.
                Mutation.Create(spec(CARD, SCREEN, 5, NodeKind.COLUMN, mapOf(PropKey.SENSITIVE to PropValue.Flag(true)))),
                Mutation.Layout(CARD, Frame(20f, 300f, 320f, 120f)),
            ) + pressable(CARD_ACTION, CARD, 0, "card-action", Frame(20f, 300f, 320f, 64f)),
        )
        val password = view(activity, "password")
        assertTrue(password is EditText)
        for (protected in listOf(password, view(activity, "card-number"), view(activity, "balance"))) {
            assertTrue(protected.filterTouchesWhenObscured)
            if (dataSensitivity) assertTrue(protected.isAccessibilityDataSensitive)
        }
        for (plain in listOf(view(activity, "name"), view(activity, "hello"))) {
            assertFalse(plain.filterTouchesWhenObscured)
            if (dataSensitivity) assertFalse(plain.isAccessibilityDataSensitive)
        }
        val action = view(activity, "card-action")
        val card = action.parent as View
        assertTrue("the sensitive Column is not flattened", card.filterTouchesWhenObscured)
        if (dataSensitivity) assertTrue(action.isAccessibilityDataSensitive)
        assertEquals(emptyList<Long>(), tap(activity, "card-action", obscured = true, presses))
        assertEquals(listOf(CARD_ACTION), tap(activity, "card-action", obscured = false, presses))

        // Removing the property, or the password mode, removes the protection.
        commit(
            renderer,
            listOf(
                Mutation.Update(CARD_NUMBER, PropKey.SENSITIVE, null),
                Mutation.Update(BALANCE, PropKey.SENSITIVE, PropValue.Flag(false)),
                Mutation.Update(PASSWORD, PropKey.SECURE, PropValue.Flag(false)),
            ),
        )
        for (id in listOf("password", "card-number", "balance")) {
            val plain = view(activity, id)
            assertFalse(id, plain.filterTouchesWhenObscured)
            if (dataSensitivity) assertFalse(id, plain.isAccessibilityDataSensitive)
        }
        // A multiline secure input is not a password field (no masking), so not protected by default.
        commit(renderer, listOf(Mutation.Update(PASSWORD, PropKey.SECURE, PropValue.Flag(true))))
        assertTrue(view(activity, "password").filterTouchesWhenObscured)
        commit(renderer, listOf(Mutation.Update(PASSWORD, PropKey.MULTILINE, PropValue.Flag(true))))
        assertFalse(view(activity, "password").filterTouchesWhenObscured)
    }

    private fun withRenderer(body: (PamTestActivity, PamRenderer, MutableList<Long>) -> Unit) {
        val activity = instrumentation.startActivitySync(
            Intent(instrumentation.targetContext, PamTestActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        ) as PamTestActivity
        val presses = mutableListOf<Long>()
        lateinit var renderer: PamRenderer
        try {
            instrumentation.runOnMainSync {
                renderer = PamRenderer(activity, activity.host) { id, kind, _ ->
                    if (kind == EventKind.PRESS.value) presses += id
                }
            }
            body(activity, renderer, presses)
        } finally {
            instrumentation.runOnMainSync {
                PamSecureContent.setSecure(activity, false)
                renderer.close()
                activity.finish()
            }
        }
    }

    private fun secure(activity: PamTestActivity, enabled: Boolean) {
        val done = CountDownLatch(1)
        var result: Map<String, WireValue> = emptyMap()
        WindowModule(activity).invoke("secure", WireMap.encode(mapOf("enabled" to WireValue.Flag(enabled)))) { _, bytes ->
            result = WireMap.decode(bytes)
            done.countDown()
        }
        assertTrue(done.await(5, TimeUnit.SECONDS))
        assertEquals(WireValue.Flag(enabled), result["enabled"])
        instrumentation.waitForIdleSync()
    }

    private fun commit(renderer: PamRenderer, mutations: List<Mutation>) {
        instrumentation.runOnMainSync { renderer.commit(listOf(mutations)) }
        instrumentation.waitForIdleSync()
        // Modal windows and hit-slop delegates settle after layout (posted).
        SystemClock.sleep(150)
        instrumentation.waitForIdleSync()
    }

    /**
     * Taps the centre of the view tagged [testId] through its window root.
     * [obscured] marks the touch as one that passed through another app's
     * window, as InputDispatcher does (MotionEvent.FLAG_WINDOW_IS_OBSCURED).
     * Returns the presses it produced.
     */
    private fun tap(activity: PamTestActivity, testId: String, obscured: Boolean, presses: MutableList<Long>): List<Long> {
        val target = view(activity, testId)
        presses.clear()
        instrumentation.runOnMainSync {
            val root = target.rootView
            val location = IntArray(2)
            target.getLocationInWindow(location)
            val x = location[0] + target.width / 2f
            val y = location[1] + target.height / 2f
            val flags = if (obscured) MotionEvent.FLAG_WINDOW_IS_OBSCURED else 0
            val downAt = SystemClock.uptimeMillis()
            val down = touch(downAt, downAt, MotionEvent.ACTION_DOWN, x, y, flags)
            val up = touch(downAt, downAt + 40, MotionEvent.ACTION_UP, x, y, flags)
            root.dispatchTouchEvent(down)
            root.dispatchTouchEvent(up)
            down.recycle()
            up.recycle()
        }
        instrumentation.waitForIdleSync()
        return presses.toList()
    }

    private fun touch(downAt: Long, at: Long, action: Int, x: Float, y: Float, flags: Int): MotionEvent {
        val properties = arrayOf(MotionEvent.PointerProperties().apply { id = 0; toolType = MotionEvent.TOOL_TYPE_FINGER })
        val coords = arrayOf(MotionEvent.PointerCoords().apply { this.x = x; this.y = y; pressure = 1f; size = 1f })
        return MotionEvent.obtain(
            downAt, at, action, 1, properties, coords,
            0, 0, 1f, 1f, 0, 0, android.view.InputDevice.SOURCE_TOUCHSCREEN, flags,
        )
    }

    private fun windowFlags(root: View): Int = (root.layoutParams as WindowManager.LayoutParams).flags

    private fun view(activity: PamTestActivity, testId: String): View {
        var found: View? = null
        instrumentation.runOnMainSync {
            found = activity.window.decorView.findTagged(testId) ?: run {
                val global = Class.forName("android.view.WindowManagerGlobal")
                val instance = global.getMethod("getInstance").invoke(null)
                @Suppress("UNCHECKED_CAST")
                val roots = global.getDeclaredField("mViews").apply { isAccessible = true }.get(instance) as List<View>
                roots.asReversed().firstNotNullOfOrNull { it.findTagged(testId) }
            }
        }
        return checkNotNull(found) { "no view tagged $testId" }
    }

    private fun View.findTagged(testId: String): View? {
        if (transitionName == testId) return this
        if (this is ViewGroup) {
            for (index in 0 until childCount) getChildAt(index).findTagged(testId)?.let { return it }
        }
        return null
    }

    /** A screen with [children], mounted as the root. */
    private fun mount(renderer: PamRenderer, children: List<Mutation>) = commit(
        renderer,
        listOf(
            Mutation.Create(spec(SCREEN, 0, 0, NodeKind.SCREEN)),
            Mutation.Layout(SCREEN, Frame(0f, 0f, 360f, 720f)),
        ) + children + Mutation.SetRoot(SCREEN),
    )

    private fun pressable(id: Long, parent: Long, index: Int, testId: String, frame: Frame): List<Mutation> = listOf(
        Mutation.Create(
            spec(
                id, parent, index, NodeKind.PRESSABLE,
                mapOf(PropKey.ON_PRESS to PropValue.Flag(true), PropKey.TEST_ID to PropValue.Text(testId)),
            ),
        ),
        Mutation.Layout(id, frame),
    )

    private fun spec(
        id: Long,
        parent: Long,
        index: Int,
        kind: NodeKind,
        properties: Map<PropKey, PropValue> = emptyMap(),
    ) = NodeSpec(id = id, parent = parent, index = index, kind = kind, properties = properties)

    private companion object {
        const val SCREEN = 1L
        const val PAY = 2L
        const val MODAL = 3L
        const val PIN = 4L
        const val PASSWORD = 5L
        const val CARD_NUMBER = 6L
        const val PLAIN_INPUT = 7L
        const val BALANCE = 8L
        const val PLAIN_TEXT = 9L
        const val CARD = 10L
        const val CARD_ACTION = 11L
    }
}
