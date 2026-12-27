package dev.pam.nativeapp.render

import android.app.Instrumentation
import android.content.Intent
import android.content.pm.ActivityInfo
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Rect
import android.graphics.drawable.ColorDrawable
import android.graphics.drawable.RippleDrawable
import android.os.Build
import android.os.SystemClock
import android.text.Editable
import android.text.TextWatcher
import android.view.Gravity
import android.view.KeyEvent
import android.view.View
import android.view.ViewGroup
import android.view.MotionEvent
import android.view.TextureView
import android.view.WindowInsetsController
import android.view.WindowInsets
import android.view.accessibility.AccessibilityNodeInfo
import android.widget.Button
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.TextView
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.PamTestActivity
import dev.pam.nativeapp.R
import dev.pam.nativeapp.protocol.Frame
import dev.pam.nativeapp.protocol.EventKind
import dev.pam.nativeapp.protocol.Mutation
import dev.pam.nativeapp.protocol.NodeKind
import dev.pam.nativeapp.protocol.NodeSpec
import dev.pam.nativeapp.protocol.PropKey
import dev.pam.nativeapp.protocol.PropValue
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import kotlin.math.roundToInt
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit

@RunWith(AndroidJUnit4::class)
class PamRendererInstrumentedTest {
    @Test
    fun nestedRichListOwnsCellsAcrossScrollRecycleAndVisibility() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        lateinit var renderer: PamRenderer
        lateinit var outer: PamRecyclerList
        lateinit var originalInner: PamRecyclerList
        lateinit var views: android.util.LongSparseArray<View>
        try {
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                val mutations = mutableListOf<Mutation>(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                    Mutation.Create(node(2, 1, NodeKind.VIRTUAL_LIST)),
                    Mutation.Create(node(3, 2, NodeKind.COLUMN)),
                    Mutation.Create(node(4, 3, NodeKind.VIRTUAL_LIST, mapOf(
                        PropKey.LIST_HORIZONTAL to PropValue.Flag(true),
                        PropKey.LIST_ROW_HEIGHT to PropValue.Decimal(120.0),
                        PropKey.LIST_PREFETCH to PropValue.Integer(1),
                    ))),
                    Mutation.Layout(1, Frame(0f, 0f, 300f, 400f)),
                    Mutation.Layout(2, Frame(0f, 0f, 300f, 400f)),
                    Mutation.Layout(3, Frame(0f, 0f, 300f, 160f)),
                    Mutation.Layout(4, Frame(0f, 0f, 300f, 140f)),
                )
                for (index in 0 until 100) {
                    val id = 1000L + index
                    mutations += Mutation.Create(node(id, 4, NodeKind.TEXT, mapOf(
                        PropKey.TEXT to PropValue.Text("Suggested $index"),
                    ), index))
                    mutations += Mutation.Layout(id, Frame(index * 120f, 0f, 120f, 140f))
                }
                for (index in 0 until 40) {
                    val id = 2000L + index
                    mutations += Mutation.Create(node(id, 2, NodeKind.TEXT, mapOf(
                        PropKey.TEXT to PropValue.Text("Feed $index"),
                    ), index + 1))
                    mutations += Mutation.Layout(id, Frame(0f, 160f + index * 120f, 300f, 120f))
                }
                mutations += Mutation.SetRoot(1)
                renderer.commit(listOf(mutations))
                val field = PamRenderer::class.java.getDeclaredField("views").apply { isAccessible = true }
                @Suppress("UNCHECKED_CAST")
                val rendered = field.get(renderer) as android.util.LongSparseArray<View>
                views = rendered
                outer = views[2] as PamRecyclerList
                // Force actual recycle rather than retaining the header in
                // RecyclerView's bounded detached-item cache.
                outer.setItemViewCacheSize(0)
            }
            awaitFrames(instrumentation, 4)
            onMain(instrumentation) {
                originalInner = views[4] as PamRecyclerList
                assertEquals(100, originalInner.adapter?.itemCount)
                assertTrue("Only a bounded horizontal viewport may materialize", (1000L..1099L).count { views[it] != null } in 1..12)
                originalInner.scrollToLogicalOffset(1800f)
            }
            awaitFrames(instrumentation, 4)
            onMain(instrumentation) {
                assertNotNull("Inner adapter owns its scrolled cell", originalInner.findViewHolderForAdapterPosition(15))
                assertTrue((1000L..1099L).count { views[it] != null } <= 12)
                outer.scrollToLogicalOffset(3500f)
            }
            awaitFrames(instrumentation, 4)
            onMain(instrumentation) {
                assertNull("Recycling the outer header releases its nested list", views[4])
                assertEquals(0, (1000L..1099L).count { views[it] != null })
                outer.scrollToLogicalOffset(0f)
            }
            awaitFrames(instrumentation, 4)
            onMain(instrumentation) {
                val rebound = views[4] as PamRecyclerList
                assertFalse(originalInner === rebound)
                assertEquals(100, rebound.adapter?.itemCount)
                assertTrue((1000L..1099L).count { views[it] != null } in 1..12)
                outer.visibility = View.GONE
                assertFalse(rebound.isShown)
                outer.visibility = View.VISIBLE
            }
            awaitFrames(instrumentation, 3)
            onMain(instrumentation) {
                val shown = views[4] as PamRecyclerList
                assertTrue(shown.isShown)
                assertEquals(100, shown.adapter?.itemCount)
                assertTrue((1000L..1099L).count { views[it] != null } in 1..12)
            }
        } finally {
            onMain(instrumentation) {
                renderer.close()
                activity.finish()
            }
        }
    }

    @Test
    fun unrelatedTextPatchDoesNotResubmitRichVirtualList() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                try {
                    renderer.commit(listOf(listOf(
                        Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                        Mutation.Create(node(2, 1, NodeKind.VIRTUAL_LIST)),
                        Mutation.Create(node(3, 2, NodeKind.TEXT, mapOf(
                            PropKey.TEXT to PropValue.Text("Row"),
                        ))),
                        Mutation.Create(node(4, 1, NodeKind.TEXT, mapOf(
                            PropKey.TEXT to PropValue.Text("Before"),
                        ))),
                        Mutation.Layout(1, Frame(0f, 0f, 300f, 400f)),
                        Mutation.Layout(2, Frame(0f, 0f, 300f, 200f)),
                        Mutation.Layout(3, Frame(0f, 0f, 300f, 48f)),
                        Mutation.Layout(4, Frame(0f, 220f, 300f, 48f)),
                        Mutation.SetRoot(1),
                    )))
                    val viewsField = PamRenderer::class.java.getDeclaredField("views").apply {
                        isAccessible = true
                    }
                    @Suppress("UNCHECKED_CAST")
                    val views = viewsField.get(renderer) as android.util.LongSparseArray<View>
                    val list = views[2] as PamRecyclerList
                    val idsField = PamRecyclerList::class.java.getDeclaredField("richIds").apply {
                        isAccessible = true
                    }
                    val retainedIds = idsField.get(list)

                    renderer.commit(listOf(listOf(
                        Mutation.Update(4, PropKey.TEXT, PropValue.Text("After")),
                    )))

                    assertSame(retainedIds, idsField.get(list))
                    assertEquals(1, list.adapter?.itemCount)
                } finally {
                    renderer.close()
                }
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun richVirtualListRearmsEndReachedWhenItsItemsChange() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        var endReached = 0
        lateinit var renderer: PamRenderer
        lateinit var list: PamRecyclerList
        try {
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, kind, _ ->
                    if (kind == EventKind.END_REACHED.value) endReached++
                }
                val mutations = mutableListOf<Mutation>(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                    Mutation.Create(node(2, 1, NodeKind.VIRTUAL_LIST, mapOf(
                        PropKey.ON_END_REACHED to PropValue.Flag(true),
                        PropKey.END_REACHED_THRESHOLD to PropValue.Decimal(0.1),
                    ))),
                    Mutation.Layout(1, Frame(0f, 0f, 300f, 400f)),
                    Mutation.Layout(2, Frame(0f, 0f, 300f, 144f)),
                )
                repeat(8) { index ->
                    val id = index.toLong() + 3
                    mutations += Mutation.Create(node(id, 2, NodeKind.TEXT, mapOf(
                        PropKey.TEXT to PropValue.Text("Record $index"),
                    )))
                    mutations += Mutation.Layout(id, Frame(0f, index * 48f, 300f, 48f))
                }
                mutations += Mutation.SetRoot(1)
                renderer.commit(listOf(mutations))
                val field = PamRenderer::class.java.getDeclaredField("views").apply { isAccessible = true }
                @Suppress("UNCHECKED_CAST")
                val views = field.get(renderer) as android.util.LongSparseArray<View>
                list = views[2] as PamRecyclerList
                list.measure(
                    View.MeasureSpec.makeMeasureSpec(dp(list, 300f), View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(dp(list, 144f), View.MeasureSpec.EXACTLY),
                )
                list.layout(0, 0, dp(list, 300f), dp(list, 144f))
                list.scrollBy(0, dp(list, 10_000f))
            }
            instrumentation.waitForIdleSync()
            onMain(instrumentation) {
                // RecyclerView applies its first layout before scroll events can use the viewport.
                list.scrollBy(0, dp(list, 10_000f))
                assertEquals(1, endReached)
                val additions = mutableListOf<Mutation>()
                repeat(8) { offset ->
                    val index = offset + 8
                    val id = index.toLong() + 3
                    additions += Mutation.Create(node(id, 2, NodeKind.TEXT, mapOf(
                        PropKey.TEXT to PropValue.Text("Record $index"),
                    )))
                    additions += Mutation.Layout(id, Frame(0f, index * 48f, 300f, 48f))
                }
                renderer.commit(listOf(additions))
                list.scrollBy(0, dp(list, 10_000f))
            }
            instrumentation.waitForIdleSync()
            onMain(instrumentation) {
                list.scrollBy(0, dp(list, 10_000f))
                assertEquals(2, endReached)
            }
        } finally {
            onMain(instrumentation) {
                renderer.close()
                activity.finish()
            }
        }
    }

    @Test
    fun decimalKeyboardAcceptsSignedValuesButDigitKeyboardDoesNot() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                try {
                    renderer.commit(listOf(listOf(
                        Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                        Mutation.Create(node(2, 1, NodeKind.INPUT, mapOf(
                            PropKey.TEST_ID to PropValue.Text("signed-decimal"),
                            PropKey.KEYBOARD_TYPE to PropValue.Integer(5),
                        ))),
                        Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                        Mutation.Layout(2, Frame(16f, 40f, 200f, 56f)),
                        Mutation.SetRoot(1),
                    )))
                    val input = requireNotNull(activity.host.findByTransitionName("signed-decimal")) as EditText
                    input.text.replace(0, input.text.length, "-7.5")
                    assertEquals("-7.5", input.text.toString())
                    renderer.commit(listOf(listOf(Mutation.Update(2, PropKey.KEYBOARD_TYPE, PropValue.Integer(3)))))
                    input.text.clear()
                    input.text.replace(0, 0, "-75")
                    assertEquals("75", input.text.toString())
                } finally {
                    renderer.close()
                }
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun deferredAuthoredValueAppliesOnBlurWithoutOverwritingNewerTyping() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                try {
                    renderer.commit(listOf(listOf(
                        Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                        Mutation.Create(node(2, 1, NodeKind.INPUT, mapOf(
                            PropKey.TEST_ID to PropValue.Text("deferred-value"),
                            PropKey.VALUE to PropValue.Text("8"),
                        ))),
                        Mutation.Create(node(3, 1, NodeKind.INPUT, mapOf(
                            PropKey.TEST_ID to PropValue.Text("sibling-value"),
                            PropKey.VALUE to PropValue.Text("3"),
                        ))),
                        Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                        Mutation.Layout(2, Frame(16f, 40f, 200f, 56f)),
                        Mutation.Layout(3, Frame(16f, 112f, 200f, 56f)),
                        Mutation.SetRoot(1),
                    )))
                    val input = requireNotNull(activity.host.findByTransitionName("deferred-value")) as EditText
                    val sibling = requireNotNull(activity.host.findByTransitionName("sibling-value")) as EditText
                    assertTrue(input.requestFocus())
                    input.setText("731")
                    input.setSelection(1)
                    renderer.commit(listOf(listOf(Mutation.Update(2, PropKey.VALUE, PropValue.Text("20")))))
                    assertEquals("731", input.text.toString())
                    assertEquals(1, input.selectionStart)
                    assertTrue(sibling.requestFocus())
                    assertEquals("20", input.text.toString())
                    assertEquals("3", sibling.text.toString())

                    assertTrue(input.requestFocus())
                    input.setText("732")
                    renderer.commit(listOf(listOf(Mutation.Update(2, PropKey.VALUE, PropValue.Text("21")))))
                    input.setText("12")
                    assertTrue(sibling.requestFocus())
                    assertEquals("12", input.text.toString())
                } finally {
                    renderer.close()
                }
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun virtualListRolesPreserveNativeAccessibilityScrollActions() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        lateinit var renderer: PamRenderer
        lateinit var list: PamRecyclerList
        try {
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                val mutations = mutableListOf<Mutation>(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                    Mutation.Create(node(2, 1, NodeKind.VIRTUAL_LIST, mapOf(
                        PropKey.ACCESSIBILITY_ROLE to PropValue.Integer(31),
                    ))),
                    Mutation.Layout(1, Frame(0f, 0f, 300f, 400f)),
                    Mutation.Layout(2, Frame(0f, 0f, 300f, 144f)),
                )
                repeat(20) { index ->
                    val id = index.toLong() + 3
                    mutations += Mutation.Create(node(id, 2, NodeKind.TEXT, mapOf(
                        PropKey.TEXT to PropValue.Text("Record $index"),
                    )))
                    mutations += Mutation.Layout(id, Frame(0f, index * 48f, 300f, 48f))
                }
                mutations += Mutation.SetRoot(1)
                renderer.commit(listOf(mutations))
                val field = PamRenderer::class.java.getDeclaredField("views").apply { isAccessible = true }
                @Suppress("UNCHECKED_CAST")
                val views = field.get(renderer) as android.util.LongSparseArray<View>
                list = views[2] as PamRecyclerList
                list.measure(
                    View.MeasureSpec.makeMeasureSpec(dp(list, 300f), View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(dp(list, 144f), View.MeasureSpec.EXACTLY),
                )
                list.layout(0, 0, dp(list, 300f), dp(list, 144f))
                val info = list.createAccessibilityNodeInfo()
                assertTrue(info.isScrollable)
                assertTrue(info.actionList.any { it.id == AccessibilityNodeInfo.ACTION_SCROLL_FORWARD })
                assertTrue(list.performAccessibilityAction(AccessibilityNodeInfo.ACTION_SCROLL_FORWARD, null))
            }
            instrumentation.waitForIdleSync()
            SystemClock.sleep(600)
            onMain(instrumentation) {
                val manager = list.layoutManager as androidx.recyclerview.widget.LinearLayoutManager
                assertTrue(manager.findFirstVisibleItemPosition() > 0)
            }
        } finally {
            onMain(instrumentation) { renderer.close(); activity.finish() }
        }
    }

    @Test
    fun partiallyVisibleVirtualRowsRemainAccessible() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val list = PamRecyclerList(activity)
                activity.host.addView(list)
                list.setRichItems(listOf(1L, 2L), mapOf(1L to 48f, 2L to 48f),
                    { id, holder -> holder.addView(TextView(activity).apply { text = "Row $id" }) },
                    { _, holder -> holder.removeAllViews() },
                )
                list.measure(
                    View.MeasureSpec.makeMeasureSpec(dp(list, 300f), View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(dp(list, 72f), View.MeasureSpec.EXACTLY),
                )
                list.layout(0, 0, dp(list, 300f), dp(list, 72f))
                val second = requireNotNull(list.findViewHolderForAdapterPosition(1)).itemView
                assertTrue(second.bottom > list.height)
                assertTrue(second.top < list.height)
                assertFalse(second.importantForAccessibility == View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS)
                // A row larger than the entire viewport must remain reachable too.
                list.measure(
                    View.MeasureSpec.makeMeasureSpec(dp(list, 300f), View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(dp(list, 24f), View.MeasureSpec.EXACTLY),
                )
                list.layout(0, 0, dp(list, 300f), dp(list, 24f))
                val first = requireNotNull(list.findViewHolderForAdapterPosition(0)).itemView
                assertTrue(first.height > list.height)
                assertFalse(first.importantForAccessibility == View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS)
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun richVirtualCellMountsInsertedChildrenWithoutChangingRowExtent() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                try {
                    renderer.commit(listOf(listOf(
                        Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                        Mutation.Create(node(2, 1, NodeKind.VIRTUAL_LIST)),
                        Mutation.Create(node(3, 2, NodeKind.PRESSABLE)),
                        Mutation.Layout(1, Frame(0f, 0f, 300f, 400f)),
                        Mutation.Layout(2, Frame(0f, 0f, 300f, 400f)),
                        Mutation.Layout(3, Frame(0f, 0f, 300f, 48f)),
                        Mutation.SetRoot(1),
                    )))
                    val field = PamRenderer::class.java.getDeclaredField("views")
                    field.isAccessible = true
                    @Suppress("UNCHECKED_CAST")
                    val views = field.get(renderer) as android.util.LongSparseArray<View>
                    val list = views[2] as PamRecyclerList
                    list.measure(
                        View.MeasureSpec.makeMeasureSpec(dp(list, 300f), View.MeasureSpec.EXACTLY),
                        View.MeasureSpec.makeMeasureSpec(dp(list, 400f), View.MeasureSpec.EXACTLY),
                    )
                    list.layout(0, 0, dp(list, 300f), dp(list, 400f))
                    val row = requireNotNull(views[3]) as ViewGroup
                    val holder = requireNotNull(list.findViewHolderForAdapterPosition(0)).itemView
                    repeat(2) {
                        renderer.commit(listOf(listOf(
                            Mutation.Create(node(4, 3, NodeKind.TEXT, mapOf(
                                PropKey.TEXT to PropValue.Text("Selected"),
                            ))),
                            Mutation.Layout(4, Frame(8f, 8f, 80f, 24f)),
                        )))
                        val inserted = requireNotNull(views[4]) as TextView
                        assertSame(row, inserted.parent)
                        assertEquals("Selected", inserted.text.toString())
                        assertEquals(dp(list, 24f), inserted.layoutParams.height)
                        assertSame(holder, list.findViewHolderForAdapterPosition(0)?.itemView)
                        assertEquals(1, row.childCount)
                        renderer.commit(listOf(listOf(Mutation.Remove(4))))
                        assertNull(views[4])
                        assertEquals(0, row.childCount)
                    }
                } finally {
                    renderer.close()
                }
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun flattenedRowButtonsKeepHeightWhenColumnViewportShrinks() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                try {
                    renderer.commit(listOf(listOf(
                        Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                        Mutation.Create(node(2, 1, NodeKind.COLUMN, mapOf(
                            PropKey.BACKGROUND_COLOR to PropValue.Integer(0xFFFFFFFFL),
                        ))),
                        Mutation.Create(node(3, 2, NodeKind.ROW)),
                        Mutation.Create(node(4, 3, NodeKind.PRESSABLE)),
                        Mutation.Layout(1, Frame(0f, 0f, 360f, 760f)),
                        Mutation.Layout(2, Frame(0f, 0f, 360f, 760f)),
                        Mutation.Layout(3, Frame(0f, 100f, 360f, 48f)),
                        Mutation.Layout(4, Frame(0f, 100f, 112f, 48f)),
                        Mutation.SetRoot(1),
                    )))
                    val field = PamRenderer::class.java.getDeclaredField("views")
                    field.isAccessible = true
                    @Suppress("UNCHECKED_CAST")
                    val views = field.get(renderer) as android.util.LongSparseArray<View>
                    assertNull("row must be flattened for this regression", views[3])
                    val host = requireNotNull(views[2])
                    val button = requireNotNull(views[4])
                    val density = activity.resources.displayMetrics.density
                    val width = (360 * density).roundToInt()
                    val height = (640 * density).roundToInt()
                    host.layoutParams.height = height
                    host.measure(
                        View.MeasureSpec.makeMeasureSpec(width, View.MeasureSpec.EXACTLY),
                        View.MeasureSpec.makeMeasureSpec(height, View.MeasureSpec.EXACTLY),
                    )
                    host.layout(0, 0, width, height)
                    renderer.commit(listOf(listOf(
                        Mutation.Layout(4, Frame(0f, 100f, 112f, 48f)),
                    )))
                    assertEquals((48 * density).roundToInt(), button.layoutParams.height)
                } finally {
                    renderer.close()
                }
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun fullWindowModalChildIgnoresStaleActivityFrameAfterViewportResize() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                try {
                    renderer.commit(listOf(listOf(
                        Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                        Mutation.Create(node(2, 1, NodeKind.MODAL, mapOf(
                            PropKey.VISIBLE to PropValue.Flag(false),
                            PropKey.MODAL_PRESENTATION to PropValue.Integer(1),
                        ))),
                        Mutation.Create(node(3, 2, NodeKind.VIEW, mapOf(
                            PropKey.BACKGROUND_COLOR to PropValue.Integer(0xFFFFFFFFL),
                        ))),
                        Mutation.Layout(1, Frame(0f, 0f, 360f, 760f)),
                        Mutation.Layout(2, Frame(0f, 0f, 360f, 760f)),
                        Mutation.Layout(3, Frame(0f, 0f, 360f, 760f)),
                        Mutation.SetRoot(1),
                    )))
                    // The closed modal is not in the activity view tree. Inspect
                    // its actual renderer-owned child without exposing a public API.
                    val field = PamRenderer::class.java.getDeclaredField("views")
                    field.isAccessible = true
                    @Suppress("UNCHECKED_CAST")
                    val views = field.get(renderer) as android.util.LongSparseArray<View>
                    val child = requireNotNull(views[3])
                    val content = child.parent as ViewGroup
                    for (viewportHeight in listOf(1930, 1177, 1930)) {
                        renderer.commit(listOf(listOf(
                            Mutation.Layout(3, Frame(0f, 0f, 360f, 760f)),
                        )))
                        assertEquals(ViewGroup.LayoutParams.MATCH_PARENT, child.layoutParams.height)
                        content.measure(
                            View.MeasureSpec.makeMeasureSpec(1080, View.MeasureSpec.EXACTLY),
                            View.MeasureSpec.makeMeasureSpec(viewportHeight, View.MeasureSpec.EXACTLY),
                        )
                        content.layout(0, 0, 1080, viewportHeight)
                        assertEquals(viewportHeight, child.height)
                        assertEquals(0, child.top)
                        assertEquals(1080, child.width)
                    }
                } finally {
                    renderer.close()
                }
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun physicalCellFrameIsNotMirroredAgainByAnRtlHolder() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        onMain(instrumentation) {
            for (direction in listOf(View.LAYOUT_DIRECTION_LTR, View.LAYOUT_DIRECTION_RTL)) {
                val holder = FrameLayout(instrumentation.targetContext).apply {
                    layoutDirection = direction
                    setPadding(21, 13, 21, 13)
                }
                val child = View(instrumentation.targetContext)
                holder.addView(child, FrameLayout.LayoutParams(100, 40).apply {
                    gravity = PAM_PHYSICAL_FRAME_GRAVITY
                    leftMargin = engineFrameMargin(51, holder.paddingLeft)
                    topMargin = engineFrameMargin(23, holder.paddingTop)
                })
                holder.measure(
                    View.MeasureSpec.makeMeasureSpec(300, View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(100, View.MeasureSpec.EXACTLY),
                )
                holder.layout(0, 0, 300, 100)
                assertEquals("physical x in direction $direction", 51, child.left)
                assertEquals("physical y in direction $direction", 23, child.top)
                assertEquals(151, child.right)
            }
        }
    }

    @Test
    fun engineChildCoordinatesSurviveCustomFrameLayoutPadding() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        onMain(instrumentation) {
            val host = FrameLayout(instrumentation.targetContext)
            host.setPadding(21, 13, 21, 13)
            val child = View(instrumentation.targetContext)
            host.addView(child, FrameLayout.LayoutParams(258, 54).apply {
                gravity = Gravity.TOP or Gravity.LEFT
                leftMargin = engineFrameMargin(21, host.paddingLeft)
                topMargin = engineFrameMargin(13, host.paddingTop)
            })
            host.measure(
                View.MeasureSpec.makeMeasureSpec(300, View.MeasureSpec.EXACTLY),
                View.MeasureSpec.makeMeasureSpec(80, View.MeasureSpec.EXACTLY),
            )
            host.layout(0, 0, 300, 80)
            assertEquals(21, child.left)
            assertEquals(13, child.top)
            assertEquals(21, host.width - child.right)
            assertEquals(13, host.height - child.bottom)
            assertEquals(21, host.paddingLeft)
        }
    }

    @Test
    fun passwordVisibilityPreservesCursorAndSelectionUnlessExplicitlyControlled() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(listOf(listOf(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                    Mutation.Create(node(2, 1, NodeKind.INPUT, mapOf(
                        PropKey.SECURE to PropValue.Flag(true),
                        PropKey.TEST_ID to PropValue.Text("password-selection"),
                    ))),
                    Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                    Mutation.Layout(2, Frame(16f, 40f, 328f, 56f)),
                    Mutation.SetRoot(1),
                )))
                val input = requireNotNull(activity.host.findByTransitionName("password-selection")) as EditText
                input.requestFocus()
                input.setText("PAM_AUDIT_2026")
                for ((start, end) in listOf(13 to 13, 4 to 9)) {
                    input.setSelection(start, end)
                    for (secure in listOf(false, true)) {
                        renderer.commit(listOf(listOf(Mutation.Update(2, PropKey.SECURE, PropValue.Flag(secure)))))
                        assertEquals("PAM_AUDIT_2026", input.text.toString())
                        assertEquals(start, input.selectionStart)
                        assertEquals(end, input.selectionEnd)
                    }
                }
                renderer.commit(listOf(listOf(
                    Mutation.Update(2, PropKey.INPUT_SELECTION_START, PropValue.Integer(2)),
                    Mutation.Update(2, PropKey.INPUT_SELECTION_END, PropValue.Integer(5)),
                    Mutation.Update(2, PropKey.SECURE, PropValue.Flag(false)),
                )))
                assertEquals(2, input.selectionStart)
                assertEquals(5, input.selectionEnd)
                renderer.close()
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun inactiveInputStartsAtLeadingTextAndHonorsControlledSelection() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(listOf(listOf(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                    Mutation.Create(node(2, 1, NodeKind.INPUT, mapOf(
                        PropKey.TEST_ID to PropValue.Text("inactive-value"),
                    ))),
                    Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                    Mutation.Layout(2, Frame(16f, 40f, 200f, 56f)),
                    Mutation.SetRoot(1),
                )))
                val input = requireNotNull(activity.host.findByTransitionName("inactive-value")) as EditText
                input.isFocusable = false
                renderer.commit(listOf(listOf(Mutation.Update(2, PropKey.VALUE,
                    PropValue.Text("Search invoices, customers and documents across all workspaces")))))
                assertEquals(0, input.selectionStart)
                assertEquals(0, input.selectionEnd)
                input.isFocusableInTouchMode = true
                assertTrue(input.requestFocus())
                renderer.commit(listOf(listOf(Mutation.Update(2, PropKey.VALUE, PropValue.Text("Edited query")))))
                assertEquals(input.text.length, input.selectionStart)
                renderer.commit(listOf(listOf(
                    Mutation.Update(2, PropKey.INPUT_SELECTION_START, PropValue.Integer(2)),
                    Mutation.Update(2, PropKey.INPUT_SELECTION_END, PropValue.Integer(5)),
                    Mutation.Update(2, PropKey.VALUE, PropValue.Text("Controlled query")),
                )))
                assertEquals(2, input.selectionStart)
                assertEquals(5, input.selectionEnd)
                renderer.close()
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun secureInputRetainsAuthoredTypefaceAcrossConfigurationUpdates() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(listOf(listOf(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                    Mutation.Create(node(2, 1, NodeKind.INPUT, mapOf(
                        PropKey.TEST_ID to PropValue.Text("secure-font"),
                        PropKey.FONT_FAMILY to PropValue.Text("serif"),
                        PropKey.FONT_WEIGHT to PropValue.Integer(700),
                        PropKey.FONT_STYLE to PropValue.Integer(2),
                        PropKey.VALUE to PropValue.Text("sample-secret"),
                        PropKey.SECURE to PropValue.Flag(true),
                    ))),
                    Mutation.Create(node(3, 1, NodeKind.INPUT, mapOf(
                        PropKey.TEST_ID to PropValue.Text("default-secure-font"),
                        PropKey.SECURE to PropValue.Flag(true),
                    ))),
                    Mutation.SetRoot(1),
                )))
                val input = activity.host.findByTransitionName("secure-font") as EditText
                val defaultInput = activity.host.findByTransitionName("default-secure-font") as EditText
                val expected = if (Build.VERSION.SDK_INT >= 28) {
                    android.graphics.Typeface.create(android.graphics.Typeface.create("serif", 0), 700, true)
                } else android.graphics.Typeface.create("serif", android.graphics.Typeface.BOLD_ITALIC)
                assertEquals("Initial secure field keeps authored serif bold italic", expected, input.typeface)
                assertFalse("Default secure field must not become monospace", defaultInput.typeface == android.graphics.Typeface.MONOSPACE)
                input.setSelection(2, 5)
                for ((key, value) in listOf(
                    PropKey.SECURE to PropValue.Flag(false),
                    PropKey.SECURE to PropValue.Flag(true),
                    PropKey.INPUT_AUTO_CORRECT to PropValue.Flag(false),
                    PropKey.TEXT_ALIGN to PropValue.Integer(2),
                    PropKey.KEYBOARD_TYPE to PropValue.Integer(3),
                    PropKey.KEYBOARD_TYPE to PropValue.Integer(1),
                )) {
                    renderer.commit(listOf(listOf(Mutation.Update(2, key, value))))
                    assertEquals("Configuration $key keeps authored typeface", expected, input.typeface)
                    assertEquals("sample-secret", input.text.toString())
                    assertEquals(2, input.selectionStart)
                    assertEquals(5, input.selectionEnd)
                }
                renderer.commit(listOf(listOf(Mutation.Update(2, PropKey.FONT_FAMILY, PropValue.Text("sans-serif")))))
                assertFalse("Font updates apply while secure", expected == input.typeface)
                renderer.close()
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun currencyInputKeepsNumericTypingAtTheTrailingMinorUnit() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        lateinit var renderer: PamRenderer
        try {
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(listOf(listOf(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                    Mutation.Create(node(2, 1, NodeKind.INPUT, mapOf(
                        PropKey.INPUT_FORMAT to PropValue.Integer(3),
                        PropKey.INPUT_FORMAT_DECIMAL_DIGITS to PropValue.Integer(2),
                        PropKey.INPUT_FORMAT_LOCALE to PropValue.Text("pt-BR"),
                        PropKey.ON_CHANGE to PropValue.Flag(true),
                        PropKey.TEST_ID to PropValue.Text("currency-input"),
                    ))),
                    Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                    Mutation.Layout(2, Frame(16f, 40f, 328f, 56f)),
                    Mutation.SetRoot(1),
                )))
            }
            instrumentation.waitForIdleSync()
            onMain(instrumentation) {
                val input = requireNotNull(
                    activity.host.findByTransitionName("currency-input"),
                ) as EditText
                input.requestFocus()
                "123456".forEach { digit -> input.append(digit.toString()) }
                assertEquals("1.234,56", input.text.toString())
                assertEquals(input.text.length, input.selectionStart)
                assertEquals(input.text.length, input.selectionEnd)
                renderer.close()
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun formattedInputsRetainRapidKeyboardEvents() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        lateinit var renderer: PamRenderer
        try {
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(listOf(listOf(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                    Mutation.Create(node(2, 1, NodeKind.INPUT, mapOf(
                        PropKey.INPUT_FORMAT to PropValue.Integer(3),
                        PropKey.INPUT_FORMAT_DECIMAL_DIGITS to PropValue.Integer(2),
                        PropKey.INPUT_FORMAT_LOCALE to PropValue.Text("pt-BR"),
                        PropKey.TEST_ID to PropValue.Text("rapid-currency-input"),
                    ))),
                    Mutation.Create(node(3, 1, NodeKind.INPUT, mapOf(
                        PropKey.INPUT_FORMAT to PropValue.Integer(2),
                        PropKey.INPUT_FORMAT_PATTERN to PropValue.Text("(##) #####-####"),
                        PropKey.TEST_ID to PropValue.Text("rapid-mask-input"),
                    ))),
                    Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                    Mutation.Layout(2, Frame(16f, 40f, 328f, 56f)),
                    Mutation.Layout(3, Frame(16f, 112f, 328f, 56f)),
                    Mutation.SetRoot(1),
                )))
            }
            instrumentation.waitForIdleSync()

            lateinit var currency: EditText
            onMain(instrumentation) {
                currency = requireNotNull(
                    activity.host.findByTransitionName("rapid-currency-input"),
                ) as EditText
                // The IME must not compose over text the formatter rewrites.
                assertTrue(currency.inputType and android.text.InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS != 0)
                currency.setText("128450")
                currency.setSelection(currency.text.length)
                currency.requestFocus()
            }
            awaitInputConnection(instrumentation, currency)
            repeat(24) { instrumentation.sendKeyDownUpSync(KeyEvent.KEYCODE_DEL) }
            instrumentation.sendStringSync("73125")
            instrumentation.waitForIdleSync()
            assertInputTextArrives(instrumentation, currency, "731,25")

            lateinit var mask: EditText
            onMain(instrumentation) {
                mask = requireNotNull(
                    activity.host.findByTransitionName("rapid-mask-input"),
                ) as EditText
                assertTrue(mask.inputType and android.text.InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS != 0)
                mask.setText("11987654321")
                mask.setSelection(mask.text.length)
                mask.requestFocus()
            }
            awaitInputConnection(instrumentation, mask)
            repeat(24) { instrumentation.sendKeyDownUpSync(KeyEvent.KEYCODE_DEL) }
            instrumentation.sendStringSync("21912345678")
            instrumentation.waitForIdleSync()
            assertInputTextArrives(instrumentation, mask, "(21) 91234-5678")
            onMain(instrumentation) { renderer.close() }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun openDrawerDispatchesTapToDestinationPressable() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        val events = ArrayList<Pair<Long, Int>>()
        lateinit var renderer: PamRenderer
        try {
            org.junit.Assume.assumeTrue("Optional drawer plugin host", dev.pam.nativeapp.views.GeneratedPamViews.create(activity).containsKey("drawer"))
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { id, kind, _ ->
                    events += id to kind
                }
                renderer.commit(listOf(listOf(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                    Mutation.Create(node(7, 1, NodeKind.SCROLL)),
                    Mutation.Create(node(2, 7, NodeKind.DRAWER_LAYOUT, mapOf(
                        PropKey.DRAWER_OPEN to PropValue.Flag(true),
                        PropKey.DRAWER_WIDTH to PropValue.Decimal(304.0),
                    ))),
                    Mutation.Create(NodeSpec(3, 2, 0, NodeKind.VIEW, emptyMap())),
                    Mutation.Create(NodeSpec(4, 2, 1, NodeKind.SAFE_AREA_VIEW, emptyMap())),
                    Mutation.Create(node(8, 4, NodeKind.COLUMN)),
                    Mutation.Create(node(5, 8, NodeKind.PRESSABLE, mapOf(
                        PropKey.ON_PRESS to PropValue.Flag(true),
                        PropKey.TEST_ID to PropValue.Text("drawer-destination"),
                    ))),
                    Mutation.Create(node(6, 5, NodeKind.TEXT)),
                    Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                    Mutation.Layout(7, Frame(0f, 0f, 360f, 720f)),
                    Mutation.Layout(2, Frame(0f, 0f, 360f, 720f)),
                    Mutation.Layout(3, Frame(0f, 0f, 360f, 720f)),
                    Mutation.Layout(4, Frame(0f, 0f, 304f, 720f)),
                    Mutation.Layout(8, Frame(0f, 0f, 304f, 720f)),
                    Mutation.Layout(5, Frame(16f, 100f, 272f, 52f)),
                    Mutation.Layout(6, Frame(16f, 14f, 120f, 24f)),
                    Mutation.SetRoot(1),
                )))
            }
            instrumentation.waitForIdleSync()
            onMain(instrumentation) {
                val target = requireNotNull(activity.host.findByTransitionName("drawer-destination"))
                var ancestor = target.parent
                while (ancestor != null && ancestor !is dev.pam.nativeapp.views.NativePropertyView) {
                    ancestor = ancestor.parent
                }
                requireNotNull(ancestor as? dev.pam.nativeapp.views.NativePropertyView)
                val targetLocation = IntArray(2)
                val hostLocation = IntArray(2)
                target.getLocationOnScreen(targetLocation)
                activity.host.getLocationOnScreen(hostLocation)
                val x = targetLocation[0] - hostLocation[0] + target.width / 2f
                val y = targetLocation[1] - hostLocation[1] + target.height / 2f
                val downAt = SystemClock.uptimeMillis()
                val down = MotionEvent.obtain(downAt, downAt, MotionEvent.ACTION_DOWN, x, y, 0)
                val up = MotionEvent.obtain(downAt, downAt + 16, MotionEvent.ACTION_UP, x, y, 0)
                assertTrue(activity.host.dispatchTouchEvent(down))
                assertTrue(activity.host.dispatchTouchEvent(up))
                down.recycle()
                up.recycle()
                assertEquals(listOf(5L to EventKind.PRESS.value), events)
                renderer.close()
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun rendererKeepsNativePanTransformOnAComposedSwipeForeground() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            instrumentation.waitForIdleSync()
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(listOf(listOf(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                    Mutation.Create(node(2, 1, NodeKind.VIEW)),
                    Mutation.Create(node(3, 2, NodeKind.ROW)),
                    Mutation.Create(node(4, 2, NodeKind.PRESSABLE, mapOf(
                        PropKey.TEST_ID to PropValue.Text("swipe-gesture"),
                        PropKey.GESTURE_TYPE to PropValue.Integer(2),
                        PropKey.GESTURE_ENABLED to PropValue.Flag(true),
                        PropKey.GESTURE_MIN_POINTERS to PropValue.Integer(1),
                        PropKey.GESTURE_MAX_POINTERS to PropValue.Integer(1),
                        PropKey.GESTURE_DIRECTION to PropValue.Integer(2),
                        PropKey.GESTURE_COMPOSITION to PropValue.Integer(1),
                        PropKey.GESTURE_MIN_DISTANCE to PropValue.Decimal(24.0),
                        PropKey.GESTURE_NATIVE_TRANSFORM to PropValue.Flag(true),
                        PropKey.GESTURE_NATIVE_TRANSLATION_LIMIT_X to PropValue.Decimal(96.0),
                    ))),
                    Mutation.Create(node(5, 4, NodeKind.ROW)),
                    Mutation.Create(node(6, 5, NodeKind.TEXT)),
                    Mutation.Layout(1, Frame(0f, 0f, 360f, 120f)),
                    Mutation.Layout(2, Frame(0f, 0f, 360f, 64f)),
                    Mutation.Layout(3, Frame(0f, 0f, 360f, 64f)),
                    Mutation.Layout(4, Frame(0f, 0f, 360f, 64f)),
                    Mutation.Layout(5, Frame(0f, 0f, 360f, 64f)),
                    Mutation.Layout(6, Frame(16f, 20f, 160f, 24f)),
                )))
                val gesture = requireNotNull(
                    activity.host.findByTransitionName("swipe-gesture"),
                ) as PamPressable
                val foreground = gesture.getChildAt(0)
                val downTime = SystemClock.uptimeMillis()
                gesture.dispatchTouchEvent(MotionEvent.obtain(
                    downTime, downTime, MotionEvent.ACTION_DOWN, 320f, 32f, 0,
                ))
                gesture.dispatchTouchEvent(MotionEvent.obtain(
                    downTime, downTime + 32L, MotionEvent.ACTION_MOVE, 0f, 32f, 0,
                ))
                assertEquals(
                    -96f * activity.resources.displayMetrics.density,
                    foreground.translationX,
                    0.5f,
                )
                gesture.dispatchTouchEvent(MotionEvent.obtain(
                    downTime, downTime + 48L, MotionEvent.ACTION_UP, 0f, 32f, 0,
                ))
                renderer.close()
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    @Test
    fun nestedRowKeepsExplicitCrossAxisHeightWhileItsNativeRelayoutIsPending() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        lateinit var renderer: PamRenderer
        try {
            instrumentation.waitForIdleSync()
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(node(
                                2,
                                1,
                                NodeKind.VIEW,
                                mapOf(PropKey.TEST_ID to PropValue.Text("number-field")),
                            )),
                            Mutation.Create(node(3, 2, NodeKind.ROW)),
                            Mutation.Create(node(
                                4,
                                3,
                                NodeKind.INPUT,
                                mapOf(PropKey.TEST_ID to PropValue.Text("stacked-input")),
                            )),
                            Mutation.Create(node(
                                5,
                                3,
                                NodeKind.COLUMN,
                                mapOf(PropKey.TEST_ID to PropValue.Text("stacked-controls")),
                            )),
                            Mutation.Create(node(
                                6,
                                5,
                                NodeKind.PRESSABLE,
                                mapOf(PropKey.TEST_ID to PropValue.Text("stacked-increase")),
                            )),
                            Mutation.Create(node(
                                7,
                                5,
                                NodeKind.PRESSABLE,
                                mapOf(PropKey.TEST_ID to PropValue.Text("stacked-decrease")),
                            )),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 640f)),
                            Mutation.Layout(2, Frame(16f, 32f, 328f, 64f)),
                            Mutation.Layout(3, Frame(16f, 48f, 328f, 48f)),
                            Mutation.Layout(4, Frame(16f, 48f, 276f, 48f)),
                            Mutation.Layout(5, Frame(296f, 48f, 48f, 48f)),
                            Mutation.Layout(6, Frame(296f, 48f, 48f, 24f)),
                            Mutation.Layout(7, Frame(296f, 72f, 48f, 24f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
            }
            instrumentation.waitForIdleSync()

            onMain(instrumentation) {
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Layout(4, Frame(16f, 48f, 276f, 96f)),
                            Mutation.Layout(5, Frame(296f, 48f, 48f, 96f)),
                            Mutation.Layout(6, Frame(296f, 48f, 48f, 48f)),
                            Mutation.Layout(7, Frame(296f, 96f, 48f, 48f)),
                            // The engine may emit flattened descendants before their
                            // materialized host. Host relayout must reconcile them.
                            Mutation.Layout(3, Frame(16f, 48f, 328f, 96f)),
                            Mutation.Layout(2, Frame(16f, 32f, 328f, 112f)),
                        ),
                    ),
                )

                val density = activity.host.resources.displayMetrics.density
                val field = requireNotNull(activity.host.findByTransitionName("number-field"))
                val input = requireNotNull(activity.host.findByTransitionName("stacked-input"))
                val controls = requireNotNull(
                    activity.host.findByTransitionName("stacked-controls"),
                )
                val increase = requireNotNull(
                    activity.host.findByTransitionName("stacked-increase"),
                )
                val decrease = requireNotNull(
                    activity.host.findByTransitionName("stacked-decrease"),
                )

                assertEquals((112f * density).roundToInt(), field.layoutParams.height)
                assertEquals((96f * density).roundToInt(), input.layoutParams.height)
                assertEquals((96f * density).roundToInt(), controls.layoutParams.height)
                assertEquals((48f * density).roundToInt(), increase.layoutParams.height)
                assertEquals((48f * density).roundToInt(), decrease.layoutParams.height)
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun safeAreaRestoresTheBottomNavigationInsetAfterLandscapeRoundTrip() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        lateinit var renderer: PamRenderer
        try {
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                val density = activity.host.resources.displayMetrics.density
                val width = activity.host.width / density
                val height = activity.host.height / density
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(node(
                                2,
                                1,
                                NodeKind.SAFE_AREA_VIEW,
                                mapOf(
                                    PropKey.TEST_ID to PropValue.Text("rotation-safe-area"),
                                ),
                            )),
                            Mutation.Layout(1, Frame(0f, 0f, width, height)),
                            Mutation.Layout(2, Frame(0f, 0f, width, height)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                activity.requestedOrientation = ActivityInfo.SCREEN_ORIENTATION_LANDSCAPE
            }
            waitForOrientation(instrumentation, activity, landscape = true)
            resizeRootToActivity(instrumentation, activity, renderer)

            onMain(instrumentation) {
                activity.requestedOrientation = ActivityInfo.SCREEN_ORIENTATION_PORTRAIT
            }
            waitForOrientation(instrumentation, activity, landscape = false)
            resizeRootToActivity(instrumentation, activity, renderer)
            instrumentation.waitForIdleSync()
            Thread.sleep(250)

            onMain(instrumentation) {
                val safeArea = activity.host.findByTransitionName("rotation-safe-area")
                assertTrue(safeArea is ViewGroup)
                val expectedBottom = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                    activity.host.rootWindowInsets
                        ?.getInsetsIgnoringVisibility(
                            WindowInsets.Type.systemBars() or
                                WindowInsets.Type.displayCutout(),
                        )
                        ?.bottom ?: 0
                } else {
                    @Suppress("DEPRECATION")
                    activity.host.rootWindowInsets?.systemWindowInsetBottom ?: 0
                }
                assertTrue("Portrait device must expose a bottom navigation inset", expectedBottom > 0)
                assertEquals(expectedBottom, requireNotNull(safeArea).paddingBottom)
                renderer.close()
            }
        } finally {
            onMain(instrumentation) {
                activity.requestedOrientation = ActivityInfo.SCREEN_ORIENTATION_UNSPECIFIED
                activity.finish()
            }
        }
    }

    @Test
    fun transparentInputUnderlineRemovesOnlyThePlatformBackground() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val input = PamEditText(activity)
                val platformBackground = input.background
                assertTrue(platformBackground != null)

                input.setUnderlineColor(Color.TRANSPARENT)
                assertNull(input.background)

                input.setUnderlineColor(null)
                assertSame(platformBackground, input.background)

                val customBackground = ColorDrawable(Color.BLUE)
                input.background = customBackground
                input.setUnderlineColor(Color.TRANSPARENT)
                assertSame(customBackground, input.background)
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun keyboardFocusUsesVisibleSystemHighlightAndSkipsDisabledControls() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val pressable = PamPressable(activity)
                var activated = false
                pressable.setOnClickListener { activated = true }
                assertTrue(pressable.isFocusable)
                assertFalse(pressable.isFocusableInTouchMode)
                if (Build.VERSION.SDK_INT >= 26) assertTrue(pressable.defaultFocusHighlightEnabled)
                assertTrue(pressable.onKeyDown(KeyEvent.KEYCODE_ENTER, KeyEvent(
                    KeyEvent.ACTION_DOWN,
                    KeyEvent.KEYCODE_ENTER,
                )))
                assertTrue(pressable.onKeyUp(KeyEvent.KEYCODE_ENTER, KeyEvent(
                    KeyEvent.ACTION_UP,
                    KeyEvent.KEYCODE_ENTER,
                )))
                assertTrue(activated)

                pressable.isEnabled = false
                assertFalse(pressable.isEnabled)
                assertFalse(pressable.isFocusable)

                val input = PamEditText(activity)
                assertTrue(input.isFocusable)
                assertTrue(input.isFocusableInTouchMode)
                input.isEnabled = false
                assertFalse(input.isEnabled)
                assertFalse(input.isFocusable)
                assertFalse(input.isFocusableInTouchMode)
                input.isEnabled = true
                assertTrue(input.isFocusable)
                assertTrue(input.isFocusableInTouchMode)
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun compactInteractiveControlsKeepPlatformMinimumTouchTargets() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                assertTrue(requiresMinimumTouchTarget(PamPressable(activity)))
                assertTrue(requiresMinimumTouchTarget(Button(activity)))
                assertFalse(requiresMinimumTouchTarget(TextView(activity)))

                val parent = FrameLayout(activity)
                var lowerActivations = 0
                var upperActivations = 0
                val lower = recordingButton(activity) { lowerActivations++ }
                val upper = recordingButton(activity) { upperActivations++ }.apply { z = 1f }
                parent.addView(lower)
                parent.addView(upper)
                activity.host.addView(parent, FrameLayout.LayoutParams(120, 100))
                parent.layout(0, 0, 120, 100)
                lower.layout(40, 40, 60, 60)
                upper.layout(70, 40, 90, 60)
                val delegates = PamTouchDelegateGroup(parent).apply {
                    update(lower, Rect(26, 26, 74, 74))
                    update(upper, Rect(56, 26, 104, 74))
                }
                val firstDownAt = SystemClock.uptimeMillis()
                val down = MotionEvent.obtain(
                    firstDownAt,
                    firstDownAt,
                    MotionEvent.ACTION_DOWN,
                    60f,
                    50f,
                    0,
                )
                val up = MotionEvent.obtain(
                    firstDownAt,
                    firstDownAt + 1,
                    MotionEvent.ACTION_UP,
                    60f,
                    50f,
                    0,
                )
                assertTrue(delegates.onTouchEvent(down))
                assertTrue(delegates.onTouchEvent(up))
                down.recycle()
                up.recycle()
                assertEquals(0, lowerActivations)
                assertEquals(1, upperActivations)

                upper.isEnabled = false
                val fallbackDownAt = SystemClock.uptimeMillis()
                val fallbackDown = MotionEvent.obtain(
                    fallbackDownAt,
                    fallbackDownAt,
                    MotionEvent.ACTION_DOWN,
                    60f,
                    50f,
                    0,
                )
                val fallbackUp = MotionEvent.obtain(
                    fallbackDownAt,
                    fallbackDownAt + 1,
                    MotionEvent.ACTION_UP,
                    60f,
                    50f,
                    0,
                )
                assertTrue(delegates.onTouchEvent(fallbackDown))
                assertTrue(delegates.onTouchEvent(fallbackUp))
                fallbackDown.recycle()
                fallbackUp.recycle()
                assertEquals(1, lowerActivations)
                assertEquals(1, upperActivations)
            }
        } finally {
            activity.finish()
        }

        val compact = minimumTouchTargetInsets(20, 30, 48)
        assertEquals(48, 20 + compact.left + compact.right)
        assertEquals(48, 30 + compact.top + compact.bottom)

        val alreadyLarge = minimumTouchTargetInsets(64, 52, 48)
        assertEquals(0, alreadyLarge.left + alreadyLarge.right)
        assertEquals(0, alreadyLarge.top + alreadyLarge.bottom)
    }

    @Test
    fun rendererRoutesExpandedMinimumTouchTargetBeforeNormalChildHitTesting() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        val events = ArrayList<Pair<Long, Int>>()
        lateinit var renderer: PamRenderer
        try {
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { id, kind, _ ->
                    events += id to kind
                }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(node(
                                2,
                                1,
                                NodeKind.PRESSABLE,
                                mapOf(
                                    PropKey.ON_PRESS to PropValue.Flag(true),
                                    PropKey.TEST_ID to PropValue.Text("minimum-target"),
                                ),
                            )),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(100f, 100f, 40f, 40f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
            }
            instrumentation.waitForIdleSync()

            onMain(instrumentation) {
                val target = requireNotNull(
                    activity.host.findByTransitionName("minimum-target"),
                )
                val parent = target.parent as ViewGroup
                assertEquals(dp(activity.host, 40f), target.width)
                assertEquals(dp(activity.host, 40f), target.height)

                val targetLocation = IntArray(2)
                val parentLocation = IntArray(2)
                target.getLocationOnScreen(targetLocation)
                parent.getLocationOnScreen(parentLocation)
                val x = targetLocation[0] - parentLocation[0] - dp(activity.host, 3f)
                val y = targetLocation[1] - parentLocation[1] + target.height / 2
                val downAt = SystemClock.uptimeMillis()
                val down = MotionEvent.obtain(
                    downAt,
                    downAt,
                    MotionEvent.ACTION_DOWN,
                    x.toFloat(),
                    y.toFloat(),
                    0,
                )
                val up = MotionEvent.obtain(
                    downAt,
                    downAt + 16,
                    MotionEvent.ACTION_UP,
                    x.toFloat(),
                    y.toFloat(),
                    0,
                )
                assertTrue(parent.dispatchTouchEvent(down))
                assertTrue(parent.dispatchTouchEvent(up))
                down.recycle()
                up.recycle()

                assertEquals(listOf(2L to 1), events)
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    private fun recordingButton(activity: PamTestActivity, onUp: () -> Unit): Button =
        object : Button(activity) {
            override fun dispatchTouchEvent(event: MotionEvent): Boolean {
                if (event.actionMasked == MotionEvent.ACTION_UP) onUp()
                return true
            }
        }

    @Test
    fun semanticTextColorsReachLabelsButtonsAndInputsWithoutLoss() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        val color = 0xFF4ADE80.toInt()
        try {
            onMain(instrumentation) {
                val controls = listOf(
                    TextView(activity),
                    Button(activity),
                    EditText(activity),
                )
                controls.forEach { control ->
                    applySemanticTextColor(control, color)
                    assertEquals(color, control.currentTextColor)
                }
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun buttonHasOnlyTheElevationItsStyleGives() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN, emptyMap())),
                            Mutation.Create(node(2, 1, NodeKind.BUTTON, mapOf(
                                PropKey.TEXT to PropValue.Text("Start"),
                            ))),
                            Mutation.Create(node(3, 1, NodeKind.BUTTON, mapOf(
                                PropKey.TEXT to PropValue.Text("Raised"),
                                PropKey.ELEVATION to PropValue.Decimal(6.0),
                            ))),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(24f, 48f, 312f, 52f)),
                            Mutation.Layout(3, Frame(24f, 124f, 312f, 52f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                activity.host.measure(
                    View.MeasureSpec.makeMeasureSpec(360, View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(720, View.MeasureSpec.EXACTLY),
                )
                activity.host.layout(0, 0, 360, 720)
                val screen = activity.host.getChildAt(0) as ViewGroup
                val plain = screen.getChildAt(0) as Button
                val raised = screen.getChildAt(1) as Button
                // The renderer rounds dp to whole pixels (6 dp is 16 px at 2.625x).
                val authored = roundedDp(raised, 6f).toFloat()

                // Theme.Material's state list animator would give the plain
                // button 2 dp (and 4 dp more while pressed) and reset the
                // authored elevation on every state change.
                for (button in listOf(plain, raised)) {
                    assertNull(button.stateListAnimator)
                    button.isPressed = true
                    button.jumpDrawablesToCurrentState()
                    button.isPressed = false
                    button.isEnabled = false
                    button.isEnabled = true
                }
                assertEquals(0f, plain.elevation, 0f)
                assertEquals(0f, plain.translationZ, 0f)
                assertEquals(authored, raised.elevation, 0f)
                assertEquals(0f, raised.translationZ, 0f)
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun themedStarterPaintsAVisibleNonUniformFirstFrame() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        val surface = 0xFF0F172A.toInt()
        val foreground = 0xFFF8FAFC.toInt()
        val accent = 0xFF4ADE80.toInt()
        val onAccent = 0xFF052E16.toInt()
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN, mapOf(
                                PropKey.BACKGROUND_COLOR to PropValue.Integer(surface.toLong()),
                            ))),
                            Mutation.Create(node(2, 1, NodeKind.TEXT, mapOf(
                                PropKey.TEXT to PropValue.Text("Visible PAM Native"),
                                PropKey.TEXT_COLOR to PropValue.Integer(foreground.toLong()),
                            ))),
                            Mutation.Create(node(3, 1, NodeKind.BUTTON, mapOf(
                                PropKey.TEXT to PropValue.Text("Continue"),
                                PropKey.BACKGROUND_COLOR to PropValue.Integer(accent.toLong()),
                                PropKey.TEXT_COLOR to PropValue.Integer(onAccent.toLong()),
                            ))),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(24f, 48f, 312f, 64f)),
                            Mutation.Layout(3, Frame(24f, 136f, 312f, 56f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                activity.host.measure(
                    View.MeasureSpec.makeMeasureSpec(360, View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(720, View.MeasureSpec.EXACTLY),
                )
                activity.host.layout(0, 0, 360, 720)

                val text = activity.host.getChildAt(0)
                    .let { it as ViewGroup }
                    .getChildAt(0) as TextView
                val button = (text.parent as ViewGroup).getChildAt(1) as Button
                assertEquals(foreground, text.currentTextColor)
                assertEquals(onAccent, button.currentTextColor)

                val bitmap = Bitmap.createBitmap(360, 720, Bitmap.Config.ARGB_8888)
                activity.host.draw(Canvas(bitmap))
                assertEquals(surface, bitmap.getPixel(350, 700))
                assertTrue(
                    "A mounted starter must paint more than one visible color",
                    (0 until bitmap.height step 24)
                        .flatMap { y -> (0 until bitmap.width step 24).map { x -> bitmap.getPixel(x, y) } }
                        .toSet()
                        .size >= 3,
                )
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun largeAccessibilityScaleHonorsOptOutAndMaximumMultiplier() {
        assertEquals(1f, resolvedFontScale(false, 3f, 1.5f), 0.0001f)
        assertEquals(1.5f, resolvedFontScale(true, 3f, 1.5f), 0.0001f)
        assertEquals(3f, resolvedFontScale(true, 3f, 0f), 0.0001f)
        assertEquals(1f, resolvedFontScale(true, 3f, 0.5f), 0.0001f)
        assertEquals(0.85f, resolvedFontScale(true, 0.85f, 1.5f), 0.0001f)
    }

    @Test
    fun exposesSemanticTalkBackRoleStateRangeAndImportance() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    2,
                                    1,
                                    NodeKind.TEXT,
                                    mapOf(
                                        PropKey.TEXT to PropValue.Text("Upload"),
                                        PropKey.ACCESSIBILITY_LABEL to PropValue.Text("Upload progress"),
                                        PropKey.ACCESSIBILITY_ROLE to PropValue.Integer(8),
                                        PropKey.ACCESSIBILITY_IMPORTANCE to PropValue.Integer(2),
                                        PropKey.ACCESSIBILITY_LIVE_REGION to PropValue.Integer(3),
                                        PropKey.ACCESSIBILITY_CHECKED_STATE to PropValue.Integer(3),
                                        PropKey.ACCESSIBILITY_EXPANDED to PropValue.Flag(false),
                                        PropKey.ACCESSIBILITY_BUSY to PropValue.Flag(true),
                                        PropKey.ACCESSIBILITY_VALUE_MIN to PropValue.Decimal(0.0),
                                        PropKey.ACCESSIBILITY_VALUE_MAX to PropValue.Decimal(100.0),
                                        PropKey.ACCESSIBILITY_VALUE_NOW to PropValue.Decimal(40.0),
                                        PropKey.ACCESSIBILITY_VALUE_TEXT to PropValue.Text("40 percent"),
                                        PropKey.SELECTED to PropValue.Flag(true),
                                        PropKey.ENABLED to PropValue.Flag(false),
                                        PropKey.TEST_ID to PropValue.Text("accessible-state"),
                                    ),
                                ),
                            ),
                            Mutation.Create(
                                node(
                                    3,
                                    1,
                                    NodeKind.TEXT,
                                    mapOf(
                                        PropKey.TEXT to PropValue.Text("Decorative"),
                                        PropKey.ACCESSIBILITY_IMPORTANCE to PropValue.Integer(4),
                                        PropKey.TEST_ID to PropValue.Text("hidden-state"),
                                    ),
                                ),
                            ),
                            Mutation.Create(
                                node(
                                    4,
                                    1,
                                    NodeKind.TEXT,
                                    mapOf(
                                        PropKey.TEXT to PropValue.Text("Chip"),
                                        PropKey.ACCESSIBILITY_SELECTED to PropValue.Flag(true),
                                        PropKey.TEST_ID to PropValue.Text("announced-selected"),
                                    ),
                                ),
                            ),
                            Mutation.Create(
                                node(
                                    5,
                                    1,
                                    NodeKind.TEXT,
                                    mapOf(
                                        PropKey.TEXT to PropValue.Text("Visual"),
                                        PropKey.SELECTED to PropValue.Flag(true),
                                        PropKey.ACCESSIBILITY_SELECTED to PropValue.Flag(false),
                                        PropKey.TEST_ID to PropValue.Text("announced-unselected"),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(16f, 16f, 200f, 48f)),
                            Mutation.Layout(3, Frame(16f, 72f, 200f, 48f)),
                            Mutation.Layout(4, Frame(16f, 128f, 200f, 48f)),
                            Mutation.Layout(5, Frame(16f, 184f, 200f, 48f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )

                val view = requireNotNull(activity.host.findByTransitionName("accessible-state"))
                val info = view.createAccessibilityNodeInfo()
                assertEquals("Upload progress", view.contentDescription)
                assertEquals("android.widget.CheckBox", info.className.toString())
                assertTrue(info.isCheckable)
                assertTrue(info.isSelected)
                assertFalse(info.isEnabled)
                assertEquals(0f, info.rangeInfo?.min)
                assertEquals(100f, info.rangeInfo?.max)
                assertEquals(40f, info.rangeInfo?.current)
                assertEquals(View.ACCESSIBILITY_LIVE_REGION_ASSERTIVE, view.accessibilityLiveRegion)
                assertEquals(View.IMPORTANT_FOR_ACCESSIBILITY_YES, view.importantForAccessibility)
                assertTrue(
                    info.actionList.any {
                        it.id == AccessibilityNodeInfo.AccessibilityAction.ACTION_EXPAND.id
                    },
                )
                val stateDescription = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
                    info.stateDescription
                } else {
                    info.extras.getCharSequence(
                        "androidx.view.accessibility.AccessibilityNodeInfoCompat.STATE_DESCRIPTION_KEY",
                    )
                }
                assertTrue(stateDescription?.contains(activity.getString(R.string.pam_accessibility_mixed)) == true)
                assertTrue(stateDescription?.contains(activity.getString(R.string.pam_accessibility_busy)) == true)
                assertTrue(stateDescription?.contains(activity.getString(R.string.pam_accessibility_collapsed)) == true)
                assertTrue(stateDescription?.contains("40 percent") == true)

                val announced = requireNotNull(activity.host.findByTransitionName("announced-selected"))
                assertTrue(announced.createAccessibilityNodeInfo().isSelected)
                assertFalse(announced.isSelected)
                val unannounced = requireNotNull(activity.host.findByTransitionName("announced-unselected"))
                assertFalse(unannounced.createAccessibilityNodeInfo().isSelected)
                assertTrue(unannounced.isSelected)

                val hidden = requireNotNull(activity.host.findByTransitionName("hidden-state"))
                assertEquals(
                    View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS,
                    hidden.importantForAccessibility,
                )
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun exposesAndDispatchesBoundedTalkBackCustomActions() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val events = mutableListOf<Triple<Long, Int, ByteArray>>()
                val renderer = PamRenderer(activity, activity.host) { id, kind, payload ->
                    events += Triple(id, kind, payload)
                }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    2,
                                    1,
                                    NodeKind.TEXT,
                                    mapOf(
                                        PropKey.TEXT to PropValue.Text("Message"),
                                        PropKey.ACCESSIBILITY_ACTIONS to PropValue.Text(
                                            """[{"name":"archive","label":"Archive message"}]""",
                                        ),
                                        PropKey.ON_ACCESSIBILITY_ACTION to PropValue.Flag(true),
                                        PropKey.TEST_ID to PropValue.Text("message-actions"),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(16f, 16f, 200f, 48f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                val view = requireNotNull(activity.host.findByTransitionName("message-actions"))
                val custom = requireNotNull(
                    view.createAccessibilityNodeInfo().actionList.firstOrNull {
                        it.label?.toString() == "Archive message"
                    },
                )
                assertTrue(view.performAccessibilityAction(custom.id, null))
                assertEquals(1, events.size)
                assertEquals(2L, events.single().first)
                assertEquals(EventKind.ACCESSIBILITY_ACTION.value, events.single().second)
                assertEquals("archive", events.single().third.toString(Charsets.UTF_8))
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun adjustableNodeTakesTalkBackSliderActionsAsIncrementAndDecrement() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val events = mutableListOf<Triple<Long, Int, ByteArray>>()
                val renderer = PamRenderer(activity, activity.host) { id, kind, payload ->
                    events += Triple(id, kind, payload)
                }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    2,
                                    1,
                                    NodeKind.PRESSABLE,
                                    mapOf(
                                        PropKey.ACCESSIBILITY_LABEL to PropValue.Text("Video position"),
                                        PropKey.ACCESSIBILITY_ROLE to PropValue.Integer(6),
                                        PropKey.ON_ACCESSIBILITY_ACTION to PropValue.Flag(true),
                                        PropKey.TEST_ID to PropValue.Text("adjustable"),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(16f, 16f, 200f, 48f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                val view = requireNotNull(activity.host.findByTransitionName("adjustable"))
                val info = view.createAccessibilityNodeInfo()
                assertEquals("android.widget.SeekBar", info.className.toString())
                assertTrue(info.actionList.any { it.id == AccessibilityNodeInfo.ACTION_SCROLL_FORWARD })
                assertTrue(info.actionList.any { it.id == AccessibilityNodeInfo.ACTION_SCROLL_BACKWARD })
                assertTrue(view.performAccessibilityAction(AccessibilityNodeInfo.ACTION_SCROLL_FORWARD, null))
                assertTrue(view.performAccessibilityAction(AccessibilityNodeInfo.ACTION_SCROLL_BACKWARD, null))
                assertEquals(listOf(2L, 2L), events.map { it.first })
                assertEquals(
                    listOf("increment", "decrement"),
                    events.map { it.third.toString(Charsets.UTF_8) },
                )
                assertTrue(events.all { it.second == EventKind.ACCESSIBILITY_ACTION.value })
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun autoFocusInputWaitsUntilItsReactiveScreenIsAttached() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            lateinit var renderer: PamRenderer
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(node(3, 0, NodeKind.SCREEN)),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(3, Frame(0f, 0f, 360f, 720f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(
                                node(
                                    2,
                                    3,
                                    NodeKind.INPUT,
                                    mapOf(
                                        PropKey.AUTO_FOCUS to PropValue.Flag(true),
                                        PropKey.TEST_ID to PropValue.Text("dynamic-search"),
                                    ),
                                ),
                            ),
                            Mutation.Layout(2, Frame(16f, 24f, 328f, 48f)),
                        ),
                    ),
                )
            }
            instrumentation.waitForIdleSync()
            onMain(instrumentation) {
                renderer.commit(listOf(listOf(Mutation.SetRoot(3))))
            }
            instrumentation.waitForIdleSync()
            Thread.sleep(150)
            onMain(instrumentation) {
                val input = activity.host.findByTransitionName("dynamic-search")
                assertTrue(input is PamEditText)
                assertTrue("The dynamically inserted input must retain autofocus.", input?.hasFocus() == true)
                assertTrue((input as PamEditText).showSoftInputOnFocus)
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun autoFocusInputRetriesWhenRetainedAncestorBecomesVisible() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            lateinit var renderer: PamRenderer
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    2,
                                    1,
                                    NodeKind.VIEW,
                                    mapOf(PropKey.VISIBLE to PropValue.Flag(false)),
                                ),
                            ),
                            Mutation.Create(
                                node(
                                    3,
                                    2,
                                    NodeKind.INPUT,
                                    mapOf(
                                        PropKey.AUTO_FOCUS to PropValue.Flag(true),
                                        PropKey.TEST_ID to PropValue.Text("retained-search"),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(0f, 0f, 360f, 96f)),
                            Mutation.Layout(3, Frame(16f, 24f, 328f, 48f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
            }
            instrumentation.waitForIdleSync()
            Thread.sleep(1_150)
            onMain(instrumentation) {
                val input = activity.host.findByTransitionName("retained-search")
                assertTrue(input is PamEditText)
                input?.clearFocus()
                assertFalse("The stale hidden focus must be cleared for the regression.", input?.hasFocus() == true)
                renderer.commit(
                    listOf(
                        listOf(Mutation.Update(2, PropKey.VISIBLE, PropValue.Flag(true))),
                    ),
                )
            }
            instrumentation.waitForIdleSync()
            onMain(instrumentation) {
                val input = activity.host.findByTransitionName("retained-search")
                assertTrue(input is PamEditText)
                assertTrue("Visible retained input must recover autofocus.", input?.hasFocus() == true)
                assertTrue((input as PamEditText).showSoftInputOnFocus)
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun reactiveScrollRequestIsNotOverwrittenByRetainedViewport() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            lateinit var renderer: PamRenderer
            lateinit var scroll: PamScrollContainer
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    2,
                                    1,
                                    NodeKind.SCROLL,
                                    mapOf(PropKey.TEST_ID to PropValue.Text("timeline")),
                                ),
                            ),
                            Mutation.Create(node(3, 2, NodeKind.COLUMN)),
                            Mutation.Create(
                                node(
                                    4,
                                    3,
                                    NodeKind.VIEW,
                                    mapOf(PropKey.TEST_ID to PropValue.Text("timeline-end")),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(0f, 0f, 360f, 400f)),
                            Mutation.Layout(3, Frame(0f, 0f, 360f, 1_400f)),
                            Mutation.Layout(4, Frame(0f, 1_200f, 1f, 1f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                scroll = activity.host.findByTransitionName("timeline") as PamScrollContainer
                scroll.restoreOffsetPixels(0, dp(activity.host, 200f))
            }
            instrumentation.waitForIdleSync()
            onMain(instrumentation) {
                assertEquals(dp(activity.host, 200f), scroll.snapshotOffsetPixels().second)
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Update(
                                2,
                                PropKey.SCROLL_TARGET_TEST_ID,
                                PropValue.Text("timeline-end"),
                            ),
                            Mutation.Update(2, PropKey.SCROLL_REQUEST, PropValue.Integer(1)),
                        ),
                    ),
                )
            }
            instrumentation.waitForIdleSync()
            onMain(instrumentation) {
                assertTrue(
                    "Expected reactive target scroll, offset=${scroll.snapshotOffsetPixels().second}",
                    scroll.snapshotOffsetPixels().second > dp(activity.host, 600f),
                )
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun rendererKeepsPersistentHorizontalIndicatorVisibleBelowContent() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        lateinit var renderer: PamRenderer
        lateinit var scroll: PamScrollContainer
        var initialWindow: Bitmap? = null
        try {
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(listOf(listOf(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN, mapOf(
                        // Keep the canvas distinct from the gray child. The
                        // renderer otherwise inherits its first descendant's
                        // background, making the child-pixel check vacuous.
                        PropKey.BACKGROUND_COLOR to PropValue.Integer(Color.WHITE.toLong()),
                    ))),
                    Mutation.Create(node(5, 1, NodeKind.SCROLL, mapOf(
                        PropKey.TEST_ID to PropValue.Text("indicator-parent-scroll"),
                    ))),
                    Mutation.Create(node(6, 5, NodeKind.COLUMN)),
                    Mutation.Create(node(2, 6, NodeKind.SCROLL, mapOf(
                        PropKey.TEST_ID to PropValue.Text("indicator-scroll"),
                        PropKey.SHOWS_SCROLL_INDICATOR to PropValue.Flag(true),
                        PropKey.SCROLL_HORIZONTAL to PropValue.Flag(true),
                        PropKey.SCROLL_FILL_VIEWPORT to PropValue.Flag(true),
                        PropKey.SCROLL_NESTED_ENABLED to PropValue.Flag(true),
                        PropKey.SCROLL_FADING_EDGE_LENGTH to PropValue.Decimal(12.0),
                        PropKey.SCROLL_PERSISTENT_SCROLLBAR to PropValue.Flag(true),
                        PropKey.SCROLL_INDICATOR_STYLE to PropValue.Integer(ScrollIndicatorStyle.DARK.wireValue.toLong()),
                    ))),
                    Mutation.Create(node(3, 2, NodeKind.ROW)),
                    Mutation.Create(node(4, 3, NodeKind.VIEW, mapOf(
                        PropKey.BACKGROUND_COLOR to PropValue.Integer(Color.LTGRAY.toLong()),
                    ))),
                    Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                    Mutation.Layout(5, Frame(0f, 0f, 360f, 720f)),
                    Mutation.Layout(6, Frame(0f, 0f, 360f, 1400f)),
                    Mutation.Layout(2, Frame(16f, 980f, 300f, 52f)),
                    Mutation.Layout(3, Frame(16f, 980f, 900f, 52f)),
                    Mutation.Layout(4, Frame(16f, 980f, 900f, 48f)),
                    Mutation.SetRoot(1),
                )))
                scroll = activity.host.findByTransitionName("indicator-scroll") as PamScrollContainer
            }
            instrumentation.waitForIdleSync()
            // Showcase samples start outside the vertical viewport. Reveal the
            // row without ever touching its horizontal scroll or drawing it in
            // software first.
            // A persistent indicator must remain available when users reach a
            // later showcase sample: it never starts the platform fade.
            onMain(instrumentation) {
                assertFalse(
                    "Persistent indicator must not fade",
                    scroll.getChildAt(0).isScrollbarFadingEnabled,
                )
            }
            onMain(instrumentation) {
                val parent = activity.host.findByTransitionName("indicator-parent-scroll") as PamScrollContainer
                parent.setContentOffsetY(500f)
            }
            instrumentation.waitForIdleSync()
            // Idle on the UI thread does not guarantee that the compositor has
            // presented the newly revealed content. Wait for the gray child,
            // never for the indicator itself, without drawing/toggling the view.
            // Keep the final frame on timeout so the existing content assertion
            // still fails with captured evidence if rendering never happens.
            val initialFrameDeadline = SystemClock.uptimeMillis() + 10_000L
            val initialLocation = IntArray(2)
            do {
                onMain(instrumentation) { scroll.getLocationOnScreen(initialLocation) }
                initialWindow?.recycle()
                val frame = windowCapture(instrumentation)
                initialWindow = frame
                val x = initialLocation[0] + 10
                val y = initialLocation[1] + 10
                if (x in 0 until frame.width && y in 0 until frame.height
                    && frame.getPixel(x, y) == Color.LTGRAY) break
                awaitFrames(instrumentation)
            } while (SystemClock.uptimeMillis() < initialFrameDeadline)
            onMain(instrumentation) {
                assertTrue("Renderer fixture must overflow", scroll.getChildAt(0).canScrollHorizontally(1))
                val shown = Bitmap.createBitmap(scroll.width, scroll.height, Bitmap.Config.ARGB_8888)
                val hidden = Bitmap.createBitmap(scroll.width, scroll.height, Bitmap.Config.ARGB_8888)
                try {
                    shown.eraseColor(Color.WHITE)
                    hidden.eraseColor(Color.WHITE)
                    scroll.draw(Canvas(shown))
                    scroll.setShowsScrollIndicator(false)
                    scroll.draw(Canvas(hidden))
                    var difference = 0
                    for (y in dp(scroll, 48f) until scroll.height) {
                        for (x in 0 until scroll.width) {
                            if (shown.getPixel(x, y) != hidden.getPixel(x, y)) difference++
                        }
                    }
                    assertTrue("Persistent indicator must occupy the reserved strip", difference > 0)
                } finally {
                    shown.recycle()
                    hidden.recycle()
                }
            }
            val location = IntArray(2)
            var width = 0
            var height = 0
            var trackTop = 0
            onMain(instrumentation) {
                scroll.setShowsScrollIndicator(true)
                scroll.getLocationOnScreen(location)
                width = scroll.width
                height = scroll.height
                trackTop = dp(scroll, 48f)
            }
            val screenShown = stableWindowCapture(instrumentation)
            onMain(instrumentation) { scroll.setShowsScrollIndicator(false) }
            val screenHidden = stableWindowCapture(instrumentation)
            try {
                // Gradle collects this directory before uninstalling test APKs.
                // Keep all three frames even on success so collection itself
                // can be verified without intentionally breaking the renderer.
                // External storage can be unavailable or not creatable (fresh
                // emulator, no media mount). The test runs in the target app's
                // process, so its private cache is always writable.
                val directory = listOfNotNull(
                    InstrumentationRegistry.getArguments()
                        .getString("additionalTestOutputDir")
                        ?.takeIf { it.isNotBlank() }
                        ?.let { java.io.File(it) },
                    instrumentation.targetContext.getExternalFilesDir("renderer-evidence"),
                    java.io.File(instrumentation.targetContext.cacheDir, "renderer-evidence"),
                ).first { it.isDirectory || it.mkdirs() }
                mapOf(
                    "indicator-initial.png" to requireNotNull(initialWindow),
                    "indicator-shown.png" to screenShown,
                    "indicator-hidden.png" to screenHidden,
                ).forEach { (name, bitmap) ->
                    java.io.File(directory, name).outputStream().use { output ->
                        check(bitmap.compress(Bitmap.CompressFormat.PNG, 100, output))
                    }
                }
                assertEquals(
                    "Window capture must include the rendered fixture",
                    Color.LTGRAY,
                    screenShown.getPixel(location[0] + 10, location[1] + 10),
                )
                var difference = 0
                var initialDifference = 0
                val initial = requireNotNull(initialWindow)
                assertEquals("Fixture canvas must be distinct from the child", Color.WHITE,
                    initial.getPixel(location[0] - 1, location[1] + 10))
                assertEquals(Color.LTGRAY, initial.getPixel(location[0] + 10, location[1] + 10))
                for (y in location[1] + trackTop until location[1] + height) {
                    for (x in location[0] until location[0] + width) {
                        if (screenShown.getPixel(x, y) != screenHidden.getPixel(x, y)) difference++
                        if (initial.getPixel(x, y) != screenHidden.getPixel(x, y)) initialDifference++
                    }
                }
                assertTrue("Indicator must also appear in the actual window capture", difference > 0)
                assertTrue("Indicator must appear before any software draw or toggle", initialDifference > 0)
                var contrastingPixels = 0
                for (y in location[1] + trackTop until location[1] + height) {
                    for (x in location[0] until location[0] + width) {
                        val pixel = initial.getPixel(x, y)
                        if (Color.red(pixel) < 128 && Color.green(pixel) < 128 && Color.blue(pixel) < 128) {
                            contrastingPixels++
                        }
                    }
                }
                assertTrue("Dark indicator must have visible contrast, not just a pixel difference", contrastingPixels > width)
            } catch (failure: AssertionError) {
                throw AssertionError(
                    "${failure.message}; fixture=${location.contentToString()} " +
                        "size=${width}x$height trackTop=$trackTop " +
                        "capture=${screenShown.width}x${screenShown.height}",
                    failure,
                )
            } finally {
                screenShown.recycle()
                screenHidden.recycle()
                onMain(instrumentation) { renderer.close() }
            }
        } finally {
            initialWindow?.recycle()
            activity.finish()
        }
    }

    @Suppress("DEPRECATION")
    @Test
    fun statusBarConfigurationFollowsTheActiveRetainedRoute() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            lateinit var renderer: PamRenderer
            onMain(instrumentation) {
                renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(
                                node(
                                    1,
                                    0,
                                    NodeKind.NAVIGATION_HOST,
                                    mapOf(
                                        PropKey.NAVIGATION_DURATION_MS to PropValue.Integer(0),
                                    ),
                                ),
                            ),
                            Mutation.Create(node(2, 1, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    3,
                                    2,
                                    NodeKind.STATUS_BAR,
                                    mapOf(
                                        PropKey.STATUS_BAR_COLOR to
                                            PropValue.Integer(Color.RED.toLong()),
                                        PropKey.STATUS_BAR_STYLE to
                                            PropValue.Integer(1L),
                                    ),
                                ),
                            ),
                            Mutation.Create(node(4, 1, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    5,
                                    4,
                                    NodeKind.STATUS_BAR,
                                    mapOf(
                                        PropKey.STATUS_BAR_COLOR to
                                            PropValue.Integer(Color.BLUE.toLong()),
                                        PropKey.STATUS_BAR_STYLE to
                                            PropValue.Integer(2L),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(3, Frame(0f, 0f, 0f, 0f)),
                            Mutation.Layout(4, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(5, Frame(0f, 0f, 0f, 0f)),
                            Mutation.Update(
                                1,
                                PropKey.NAVIGATION_OPERATION,
                                PropValue.Integer(2),
                            ),
                            Mutation.Update(
                                1,
                                PropKey.NAVIGATION_REVISION,
                                PropValue.Integer(1),
                            ),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
            }
            // The push was committed before the host joined the window; its
            // transition (duration 0) runs on the next frame.
            awaitFrames(instrumentation)
            onMain(instrumentation) {
                assertEquals(
                    Color.BLUE,
                    if (Build.VERSION.SDK_INT >= 35) {
                        (activity.window.decorView.background as ColorDrawable).color
                    } else {
                        // The window's own bar stays transparent: the band paints it.
                        activity.host.statusBarSurfaceColor
                    },
                )
                assertStatusBarUsesDarkIcons(activity, false)

                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Update(
                                1,
                                PropKey.NAVIGATION_OPERATION,
                                PropValue.Integer(3),
                            ),
                            Mutation.Update(
                                1,
                                PropKey.NAVIGATION_REVISION,
                                PropValue.Integer(2),
                            ),
                        ),
                    ),
                )
            }
            awaitFrames(instrumentation)
            onMain(instrumentation) {
                assertEquals(
                    Color.RED,
                    if (Build.VERSION.SDK_INT >= 35) {
                        (activity.window.decorView.background as ColorDrawable).color
                    } else {
                        // The window's own bar stays transparent: the band paints it.
                        activity.host.statusBarSurfaceColor
                    },
                )
                assertStatusBarUsesDarkIcons(activity, true)
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Suppress("DEPRECATION")
    private fun assertStatusBarUsesDarkIcons(activity: PamTestActivity, expected: Boolean) {
        val enabled = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            val appearance = activity.window.insetsController?.systemBarsAppearance ?: 0
            appearance and WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS != 0
        } else {
            activity.window.decorView.systemUiVisibility and
                View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR != 0
        }
        assertEquals(expected, enabled)
    }

    @Suppress("DEPRECATION")
    @Test
    fun statusBarColorWinsOverADifferentRootBackgroundAfterCommit() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(
                                node(
                                    1,
                                    0,
                                    NodeKind.VIEW,
                                    mapOf(
                                        PropKey.BACKGROUND_COLOR to
                                            PropValue.Integer(Color.WHITE.toLong()),
                                    ),
                                ),
                            ),
                            Mutation.Create(
                                node(
                                    2,
                                    1,
                                    NodeKind.STATUS_BAR,
                                    mapOf(
                                        PropKey.STATUS_BAR_COLOR to
                                            PropValue.Integer(Color.BLACK.toLong()),
                                        PropKey.STATUS_BAR_STYLE to
                                            PropValue.Integer(2L),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(0f, 0f, 0f, 0f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                activity.host.viewTreeObserver.dispatchOnPreDraw()
                assertEquals(
                    Color.BLACK,
                    if (Build.VERSION.SDK_INT >= 35) {
                        (activity.window.decorView.background as ColorDrawable).color
                    } else {
                        activity.host.statusBarSurfaceColor
                    },
                )
                assertEquals(Color.BLACK, activity.host.statusBarSurfaceColor)
                if (activity.host.stableSafeAreaInsets.top > 0) {
                    val rendered = Bitmap.createBitmap(
                        activity.host.width,
                        activity.host.height,
                        Bitmap.Config.ARGB_8888,
                    )
                    activity.host.draw(Canvas(rendered))
                    assertEquals(Color.BLACK, rendered.getPixel(0, 0))
                }
                assertStatusBarUsesDarkIcons(activity, false)
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun hiddenStatusBarPaintsNoBandOverTheCutout() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(
                                node(
                                    1,
                                    0,
                                    NodeKind.VIEW,
                                    mapOf(
                                        PropKey.BACKGROUND_COLOR to
                                            PropValue.Integer(Color.WHITE.toLong()),
                                    ),
                                ),
                            ),
                            Mutation.Create(
                                node(
                                    2,
                                    1,
                                    NodeKind.STATUS_BAR,
                                    mapOf(
                                        PropKey.STATUS_BAR_COLOR to
                                            PropValue.Integer(Color.BLACK.toLong()),
                                        PropKey.STATUS_BAR_HIDDEN to PropValue.Flag(true),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(0f, 0f, 0f, 0f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                activity.host.viewTreeObserver.dispatchOnPreDraw()
                assertEquals(Color.TRANSPARENT, activity.host.statusBarSurfaceColor)
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun intrinsicTextFollowsTheParentsRelevantCenteringAxis() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    2,
                                    1,
                                    NodeKind.ROW,
                                    mapOf(PropKey.JUSTIFY_CONTENT to PropValue.Integer(2)),
                                ),
                            ),
                            Mutation.Create(
                                node(
                                    3,
                                    2,
                                    NodeKind.TEXT,
                                    mapOf(
                                        PropKey.TEXT to PropValue.Text("Centered"),
                                        PropKey.TEST_ID to PropValue.Text("intrinsic-centered"),
                                    ),
                                ),
                            ),
                            Mutation.Create(
                                node(
                                    4,
                                    2,
                                    NodeKind.TEXT,
                                    mapOf(
                                        PropKey.TEXT to PropValue.Text("Allocated"),
                                        PropKey.WIDTH to PropValue.Decimal(120.0),
                                        PropKey.HEIGHT to PropValue.Decimal(40.0),
                                        PropKey.TEST_ID to PropValue.Text("allocated-start"),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(0f, 0f, 360f, 80f)),
                            Mutation.Layout(3, Frame(70f, 0f, 100f, 40f)),
                            Mutation.Layout(4, Frame(170f, 0f, 120f, 40f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )

                val intrinsic = requireNotNull(
                    activity.host.findByTransitionName("intrinsic-centered"),
                ) as TextView
                val allocated = requireNotNull(
                    activity.host.findByTransitionName("allocated-start"),
                ) as TextView
                // The box is centered (RN shrink-wrap), its lines stay start-aligned.
                assertEquals(0.5f, (intrinsic as PamTextView).blockAlignment)
                assertEquals(
                    Gravity.START,
                    intrinsic.gravity and Gravity.RELATIVE_HORIZONTAL_GRAVITY_MASK,
                )
                assertEquals(
                    Gravity.START,
                    allocated.gravity and Gravity.RELATIVE_HORIZONTAL_GRAVITY_MASK,
                )
                assertEquals(Gravity.TOP, intrinsic.gravity and Gravity.VERTICAL_GRAVITY_MASK)
                assertEquals(Gravity.CENTER_VERTICAL, allocated.gravity and Gravity.VERTICAL_GRAVITY_MASK)
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun wrappedTextInACenteringColumnKeepsItsLinesStartAligned() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                val paragraph = "Quem escanear o código abre o seu perfil no Zé Chat e pode te seguir ou mandar mensagem."
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(node(2, 1, NodeKind.COLUMN, mapOf(PropKey.ALIGN_ITEMS to PropValue.Integer(2)))),
                            Mutation.Create(
                                node(
                                    3,
                                    2,
                                    NodeKind.TEXT,
                                    mapOf(
                                        PropKey.TEXT to PropValue.Text(paragraph),
                                        PropKey.TEST_ID to PropValue.Text("wrapped-note"),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(0f, 0f, 360f, 200f)),
                            Mutation.Layout(3, Frame(0f, 0f, 200f, 120f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                val text = requireNotNull(activity.host.findByTransitionName("wrapped-note")) as PamTextView
                text.measure(
                    android.view.View.MeasureSpec.makeMeasureSpec(text.width.coerceAtLeast(1), android.view.View.MeasureSpec.EXACTLY),
                    android.view.View.MeasureSpec.makeMeasureSpec(text.height.coerceAtLeast(1), android.view.View.MeasureSpec.EXACTLY),
                )
                text.layout(text.left, text.top, text.right, text.bottom)
                val layout = requireNotNull(text.layout)
                assertTrue(layout.lineCount > 1)
                assertEquals(Gravity.START, text.gravity and Gravity.RELATIVE_HORIZONTAL_GRAVITY_MASK)
                for (line in 0 until layout.lineCount) assertEquals(0f, layout.getLineLeft(line), 0.5f)
                var widest = 0f
                for (line in 0 until layout.lineCount) widest = maxOf(widest, layout.getLineWidth(line))
                assertEquals(((text.width - text.totalPaddingLeft - text.totalPaddingRight - widest) / 2f).coerceAtLeast(0f), text.blockOffset(), 0.5f)
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun mediaPlayerUsesTextureBackedVideoThatParticipatesInAncestorClipping() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        val cache = NativeMediaFileCache(activity)
        val imageLoader = NativeImageLoader(activity)
        try {
            onMain(instrumentation) {
                val media = PamMediaView(activity, cache, imageLoader)
                activity.host.addView(media, FrameLayout.LayoutParams(200, 120))

                assertTrue(media.getChildAt(0) is TextureView)
                assertTrue(media.getChildAt(1) is PamImageView)
            }
        } finally {
            imageLoader.close()
            cache.close()
            activity.finish()
        }
    }

    @Test
    fun richVirtualListUsesPerItemExtentsInsteadOfForcingItsEstimate() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val list = PamRecyclerList(activity)
                assertFalse(
                    "A bounded recycler must not pre-scroll its enclosing PamScrollContainer.",
                    list.isNestedScrollingEnabled,
                )
                activity.host.addView(
                    list,
                    FrameLayout.LayoutParams(
                        dp(activity.host, 300f),
                        dp(activity.host, 400f),
                    ),
                )
                list.setRowHeight(48f)
                list.setRichItems(
                    ids = listOf(101L, 102L),
                    extents = mapOf(101L to 100f, 102L to 180f),
                    mount = { id, holder ->
                        holder.addView(
                            View(activity).apply {
                                tag = id
                                background = ColorDrawable(Color.RED)
                            },
                            FrameLayout.LayoutParams(
                                FrameLayout.LayoutParams.MATCH_PARENT,
                                FrameLayout.LayoutParams.MATCH_PARENT,
                            ),
                        )
                    },
                    unmount = { _, holder -> holder.removeAllViews() },
                )
                list.measure(
                    View.MeasureSpec.makeMeasureSpec(
                        dp(activity.host, 300f),
                        View.MeasureSpec.EXACTLY,
                    ),
                    View.MeasureSpec.makeMeasureSpec(
                        dp(activity.host, 400f),
                        View.MeasureSpec.EXACTLY,
                    ),
                )
                list.layout(
                    0,
                    0,
                    dp(activity.host, 300f),
                    dp(activity.host, 400f),
                )

                assertEquals(
                    // Rows step like FlashList cells from the list's pixel origin.
                    listCellPixels(100f, activity.resources.displayMetrics.density, list.pixelOrigin),
                    requireNotNull(list.findViewHolderForAdapterPosition(0))
                        .itemView.layoutParams.height,
                )
                assertEquals(
                    // Rows step like FlashList cells from the list's pixel origin.
                    listCellPixels(180f, activity.resources.displayMetrics.density, list.pixelOrigin),
                    requireNotNull(list.findViewHolderForAdapterPosition(1))
                        .itemView.layoutParams.height,
                )
                // A row may draw the pixel Yoga rounds past its floored step
                // (like a React Native cell); the list's draw() still clips
                // everything to its own bounds.
                assertFalse(list.clipChildren)
                assertTrue(
                    requireNotNull(list.findViewHolderForAdapterPosition(0))
                        .itemView is RichCellContainer,
                )

                val retainedFirst = requireNotNull(
                    list.findViewHolderForAdapterPosition(0),
                ).itemView
                list.setRichItems(
                    ids = listOf(101L, 102L),
                    extents = mapOf(101L to 120f, 102L to 180f),
                    mount = { _, _ -> },
                    unmount = { _, _ -> },
                )
                list.measure(
                    View.MeasureSpec.makeMeasureSpec(
                        dp(activity.host, 300f),
                        View.MeasureSpec.EXACTLY,
                    ),
                    View.MeasureSpec.makeMeasureSpec(
                        dp(activity.host, 400f),
                        View.MeasureSpec.EXACTLY,
                    ),
                )
                list.layout(
                    0,
                    0,
                    dp(activity.host, 300f),
                    dp(activity.host, 400f),
                )
                val updatedFirst = requireNotNull(
                    list.findViewHolderForAdapterPosition(0),
                ).itemView
                assertSame(retainedFirst, updatedFirst)
                assertEquals(
                    roundedDp(activity.host, 120f),
                    updatedFirst.layoutParams.height,
                )
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun richVirtualListRemountsEmptyHoldersWhenRouteBecomesVisibleAgain() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        var mounts = 0
        lateinit var list: PamRecyclerList
        try {
            onMain(instrumentation) {
                list = PamRecyclerList(activity)
                activity.host.addView(
                    list,
                    FrameLayout.LayoutParams(
                        dp(activity.host, 300f),
                        dp(activity.host, 160f),
                    ),
                )
                list.setRichItems(
                    ids = listOf(101L),
                    extents = mapOf(101L to 72f),
                    mount = { id, holder ->
                        mounts += 1
                        holder.addView(View(activity).apply { tag = id })
                    },
                    unmount = { _, holder -> holder.removeAllViews() },
                )
                list.measure(
                    View.MeasureSpec.makeMeasureSpec(
                        dp(activity.host, 300f),
                        View.MeasureSpec.EXACTLY,
                    ),
                    View.MeasureSpec.makeMeasureSpec(
                        dp(activity.host, 160f),
                        View.MeasureSpec.EXACTLY,
                    ),
                )
                list.layout(
                    0,
                    0,
                    dp(activity.host, 300f),
                    dp(activity.host, 160f),
                )
                val holder = requireNotNull(list.findViewHolderForAdapterPosition(0))
                (holder.itemView as FrameLayout).removeAllViews()
                assertEquals(0, (holder.itemView as FrameLayout).childCount)
                list.onVisibilityAggregated(true)
            }
            // The repair rebinds the empty holder in the next layout pass.
            awaitFrames(instrumentation, 2)
            onMain(instrumentation) {
                val holder = requireNotNull(list.findViewHolderForAdapterPosition(0))
                assertEquals(1, (holder.itemView as FrameLayout).childCount)
                assertTrue(mounts >= 2)
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun richVirtualListClipsTranslatedDescendantsAtItsViewport() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val parent = FrameLayout(activity).apply {
                    setBackgroundColor(Color.TRANSPARENT)
                }
                val list = PamRecyclerList(activity)
                parent.addView(
                    list,
                    FrameLayout.LayoutParams(100, 100).apply {
                        topMargin = 50
                    },
                )
                list.setRowHeight(100f)
                list.setRichItems(
                    ids = listOf(101L),
                    extents = mapOf(101L to 100f),
                    mount = { _, holder ->
                        holder.addView(
                            View(activity).apply {
                                background = ColorDrawable(Color.RED)
                                translationY = -40f
                            },
                            FrameLayout.LayoutParams(100, 100),
                        )
                    },
                    unmount = { _, holder -> holder.removeAllViews() },
                )
                val overlayChild = View(activity).apply {
                    background = ColorDrawable(Color.RED)
                }
                list.overlay.add(overlayChild)
                overlayChild.layout(0, -40, 100, 60)
                parent.measure(
                    View.MeasureSpec.makeMeasureSpec(100, View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(200, View.MeasureSpec.EXACTLY),
                )
                parent.layout(0, 0, 100, 200)

                val bitmap = Bitmap.createBitmap(100, 200, Bitmap.Config.ARGB_8888)
                parent.draw(Canvas(bitmap))

                assertEquals(Color.TRANSPARENT, bitmap.getPixel(50, 30))
                assertEquals(Color.RED, bitmap.getPixel(50, 60))
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun overflowHiddenClipsChildrenToRoundedContainerAndCanBeDisabled() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val container = PamContainer(activity)
                val child = View(activity).apply {
                    background = ColorDrawable(Color.RED)
                }
                container.addView(
                    child,
                    FrameLayout.LayoutParams(100, 100),
                )
                container.measure(
                    View.MeasureSpec.makeMeasureSpec(100, View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(100, View.MeasureSpec.EXACTLY),
                )
                container.layout(0, 0, 100, 100)
                container.setOverflowClip(true, FloatArray(8) { 30f })

                val clipped = Bitmap.createBitmap(100, 100, Bitmap.Config.ARGB_8888)
                container.draw(Canvas(clipped))
                assertEquals(Color.TRANSPARENT, clipped.getPixel(0, 0))
                assertEquals(Color.RED, clipped.getPixel(50, 50))

                container.setOverflowClip(false, FloatArray(8))
                val visible = Bitmap.createBitmap(100, 100, Bitmap.Config.ARGB_8888)
                container.draw(Canvas(visible))
                assertEquals(Color.RED, visible.getPixel(0, 0))
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun rendererKeepsRoundedOverflowClipInSyncWithPropertyUpdates() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ -> }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    2,
                                    1,
                                    NodeKind.IMAGE_BACKGROUND,
                                    mapOf(
                                        PropKey.BORDER_RADIUS to PropValue.Decimal(30.0),
                                        PropKey.OVERFLOW to PropValue.Integer(2),
                                        PropKey.TEST_ID to PropValue.Text("rounded-overflow"),
                                    ),
                                ),
                            ),
                            Mutation.Create(
                                node(
                                    3,
                                    2,
                                    NodeKind.VIEW,
                                    mapOf(
                                        PropKey.BACKGROUND_COLOR to
                                            PropValue.Integer(Color.RED.toLong()),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(20f, 20f, 100f, 100f)),
                            Mutation.Layout(3, Frame(0f, 0f, 100f, 100f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                val container = requireNotNull(
                    activity.host.findByTransitionName("rounded-overflow"),
                ) as PamContainer
                activity.host.measure(
                    View.MeasureSpec.makeMeasureSpec(
                        dp(activity.host, 360f),
                        View.MeasureSpec.EXACTLY,
                    ),
                    View.MeasureSpec.makeMeasureSpec(
                        dp(activity.host, 720f),
                        View.MeasureSpec.EXACTLY,
                    ),
                )
                activity.host.layout(
                    0,
                    0,
                    dp(activity.host, 360f),
                    dp(activity.host, 720f),
                )
                val clipped = Bitmap.createBitmap(
                    container.width,
                    container.height,
                    Bitmap.Config.ARGB_8888,
                )
                container.draw(Canvas(clipped))
                assertEquals(Color.TRANSPARENT, clipped.getPixel(0, 0))

                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Update(2, PropKey.OVERFLOW, null),
                        ),
                    ),
                )
                val visible = Bitmap.createBitmap(
                    container.width,
                    container.height,
                    Bitmap.Config.ARGB_8888,
                )
                container.draw(Canvas(visible))
                assertEquals(Color.RED, visible.getPixel(0, 0))
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun imageUsesEngineFrameInsteadOfIntrinsicDrawableBounds() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val image = PamImageView(activity)
                assertFalse(image.adjustViewBounds)
                assertEquals(android.widget.ImageView.ScaleType.CENTER_CROP, image.scaleType)
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun rippleDirectiveUsesNativeDrawableWithoutPhpGestureRoundTrips() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val renderer = PamRenderer(activity, activity.host) { _, _, _ ->
                    throw AssertionError("Ripple must not dispatch an application event")
                }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    2,
                                    1,
                                    NodeKind.VIEW,
                                    mapOf(
                                        PropKey.RIPPLE_COLOR to PropValue.Integer(0x33000000),
                                        PropKey.RIPPLE_ALPHA to PropValue.Decimal(0.12),
                                        PropKey.TEST_ID to PropValue.Text("ripple-target"),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(20f, 20f, 120f, 48f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                val target = requireNotNull(
                    activity.host.findByTransitionName("ripple-target"),
                )
                assertTrue(target.background is RippleDrawable)
                assertFalse(target.isClickable)
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun clickOutsideObservesRootWithoutConsumingChildTouchesAndDetaches() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val events = ArrayList<Pair<Long, Int>>()
                val renderer = PamRenderer(activity, activity.host) { id, kind, _ ->
                    events += id to kind
                }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    2,
                                    1,
                                    NodeKind.VIEW,
                                    mapOf(
                                        PropKey.ON_CLICK_OUTSIDE to PropValue.Flag(true),
                                        PropKey.TEST_ID to PropValue.Text("outside-target"),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(20f, 20f, 100f, 100f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )
                fun tap(x: Float, y: Float) {
                    val now = android.os.SystemClock.uptimeMillis()
                    activity.host.dispatchTouchEvent(
                        MotionEvent.obtain(now, now, MotionEvent.ACTION_UP, x, y, 0),
                    )
                }
                val target = requireNotNull(
                    activity.host.findByTransitionName("outside-target"),
                )
                val hostWidth = activity.host.width.coerceAtLeast(dp(activity.host, 360f))
                val hostHeight = activity.host.height.coerceAtLeast(dp(activity.host, 720f))
                activity.host.measure(
                    View.MeasureSpec.makeMeasureSpec(hostWidth, View.MeasureSpec.EXACTLY),
                    View.MeasureSpec.makeMeasureSpec(hostHeight, View.MeasureSpec.EXACTLY),
                )
                activity.host.layout(0, 0, hostWidth, hostHeight)
                assertTrue(target.width > 0 && target.height > 0)
                val location = IntArray(2)
                val hostLocation = IntArray(2)
                target.getLocationOnScreen(location)
                activity.host.getLocationOnScreen(hostLocation)
                tap(
                    location[0] - hostLocation[0] + target.width / 2f,
                    location[1] - hostLocation[1] + target.height / 2f,
                )
                assertTrue(events.isEmpty())
                tap(
                    (location[0] - hostLocation[0] + target.width + dp(activity.host, 40f)).toFloat(),
                    (location[1] - hostLocation[1] + target.height + dp(activity.host, 40f)).toFloat(),
                )
                assertEquals(listOf(2L to 35), events)
                renderer.commit(listOf(listOf(Mutation.Remove(2))))
                tap(
                    (location[0] - hostLocation[0] + target.width + dp(activity.host, 40f)).toFloat(),
                    (location[1] - hostLocation[1] + target.height + dp(activity.host, 40f)).toFloat(),
                )
                assertEquals(1, events.size)
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun rendererRetainsNativeIdentityAcrossUpdatesAndRoutesPresses() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val events = ArrayList<Triple<Long, Int, ByteArray>>()
                val renderer = PamRenderer(activity, activity.host) { id, kind, payload ->
                    events += Triple(id, kind, payload)
                }
                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                            Mutation.Create(
                                node(
                                    id = 2,
                                    parent = 1,
                                    kind = NodeKind.BUTTON,
                                    properties = mapOf(
                                        PropKey.TEXT to PropValue.Text("Pay"),
                                        PropKey.ON_PRESS to PropValue.Flag(true),
                                        PropKey.TEST_ID to PropValue.Text("pay-button"),
                                    ),
                                ),
                            ),
                            Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                            Mutation.Layout(2, Frame(24f, 32f, 160f, 48f)),
                            Mutation.SetRoot(1),
                        ),
                    ),
                )

                val original = activity.host.findByTransitionName("pay-button")
                assertTrue(original is Button)
                assertEquals("Pay", (original as Button).text.toString())
                assertEquals(dp(activity.host, 160f), original.layoutParams.width)
                assertEquals(dp(activity.host, 48f), original.layoutParams.height)
                assertTrue(original.performClick())
                assertEquals(1, events.size)
                assertEquals(2L, events.single().first)
                assertEquals(1, events.single().second)
                assertTrue(events.single().third.isEmpty())

                renderer.commit(
                    listOf(
                        listOf(
                            Mutation.Update(2, PropKey.TEXT, PropValue.Text("Paid")),
                            Mutation.Layout(2, Frame(24f, 32f, 184f, 48f)),
                        ),
                    ),
                )
                val updated = activity.host.findByTransitionName("pay-button")
                assertSame(original, updated)
                assertEquals("Paid", (updated as Button).text.toString())
                assertEquals(dp(activity.host, 184f), updated.layoutParams.width)

                renderer.commit(listOf(listOf(Mutation.Remove(2))))
                assertNull(activity.host.findByTransitionName("pay-button"))
                renderer.close()
            }
        } finally {
            activity.finish()
        }
    }

    @Test
    fun textRendererPreservesFractionalMetricsWhenWeightChanges() {
        val instrumentation = InstrumentationRegistry.getInstrumentation()
        val activity = launchActivity(instrumentation)
        try {
            onMain(instrumentation) {
                val fontContext = object : android.content.ContextWrapper(activity) {
                    override fun getAssets() = instrumentation.context.assets
                }
                fontContext.assets.open("pam/fonts/Inter.ttf").close()
                val renderer = PamRenderer(fontContext, activity.host) { _, _, _ -> }
                renderer.commit(listOf(listOf(
                    Mutation.Create(node(1, 0, NodeKind.SCREEN)),
                    Mutation.Create(node(2, 1, NodeKind.TEXT, mapOf(
                        PropKey.TEXT to PropValue.Text("linkinpay"),
                        PropKey.FONT_FAMILY to PropValue.Text("asset://fonts/Inter.ttf"),
                        PropKey.FONT_SIZE to PropValue.Integer(22),
                        PropKey.FONT_WEIGHT to PropValue.Integer(400),
                    ))),
                    Mutation.Layout(1, Frame(0f, 0f, 360f, 720f)),
                    Mutation.Layout(2, Frame(24f, 24f, 120f, 40f)),
                    Mutation.SetRoot(1),
                )))
                val text = (activity.host.getChildAt(0) as ViewGroup).getChildAt(0) as TextView
                for ((weight, reference) in listOf(400L to 268.34375f, 600L to 279.34375f, 700L to 284.875f)) {
                    renderer.commit(listOf(listOf(Mutation.Update(2, PropKey.FONT_WEIGHT, PropValue.Integer(weight)))))
                    // Text nodes use React Native's paint (hinted advances); the
                    // engine measures them with the same PamTextLayout pipeline.
                    assertTrue(text.paintFlags and android.graphics.Paint.LINEAR_TEXT_FLAG == 0)
                    if (Build.VERSION.SDK_INT >= 28) assertEquals(weight.toInt(), text.typeface.weight)
                    val expected = reference / 64f * text.textSize
                    val drawn = text.paint.measureText(text.text.toString())
                    // Android 7.x synthesizes bold from the regular file (no wght axis):
                    // only the regular weight matches the engine there.
                    if (Build.VERSION.SDK_INT >= 26 || weight == 400L) {
                        assertTrue("drawn=$drawn expected=$expected weight=$weight", kotlin.math.abs(drawn - expected) <= 0.03f * expected)
                    }
                }
                renderer.close()
            }
        } finally {
            onMain(instrumentation) { activity.finish() }
        }
    }

    private fun node(
        id: Long,
        parent: Long,
        kind: NodeKind,
        properties: Map<PropKey, PropValue> = emptyMap(),
        index: Int = 0,
    ): NodeSpec = NodeSpec(
        id = id,
        parent = parent,
        index = index,
        kind = kind,
        properties = properties,
    )

    private fun launchActivity(instrumentation: Instrumentation): PamTestActivity =
        instrumentation.startActivitySync(
            Intent(instrumentation.targetContext, PamTestActivity::class.java).apply {
                addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
            },
        ) as PamTestActivity

    /**
     * Waits until the IME serves [input]. Keys injected while focus moves
     * reach the field partly through the IME (asynchronously) and partly
     * directly, which reorders or drops the first keys of a burst.
     */
    private fun awaitInputConnection(instrumentation: Instrumentation, input: EditText) {
        val manager = input.context.getSystemService(android.view.inputmethod.InputMethodManager::class.java)
        val deadline = SystemClock.uptimeMillis() + 10_000L
        while (true) {
            var served = false
            onMain(instrumentation) { served = input.hasFocus() && input.hasWindowFocus() && manager.isActive(input) }
            if (served) break
            check(SystemClock.uptimeMillis() < deadline) { "The IME never served the focused input" }
            awaitFrames(instrumentation)
        }
        // One more round trip lets the IME finish starting its session.
        awaitFrames(instrumentation, 2)
    }

    private fun assertInputTextArrives(
        instrumentation: Instrumentation,
        input: EditText,
        expected: String,
    ) {
        // Input injection completion and app queue idleness do not guarantee
        // that an IME has finished updating the editor. Observe the actual
        // value without slowing the key burst or reading Views off-main.
        val arrived = CountDownLatch(1)
        val watcher = object : TextWatcher {
            override fun beforeTextChanged(text: CharSequence?, start: Int, count: Int, after: Int) = Unit
            override fun onTextChanged(text: CharSequence?, start: Int, before: Int, count: Int) = Unit
            override fun afterTextChanged(text: Editable?) {
                if (text.toString() == expected) arrived.countDown()
            }
        }
        onMain(instrumentation) {
            input.addTextChangedListener(watcher)
            if (input.text.toString() == expected) arrived.countDown()
        }
        try {
            val completed = arrived.await(2, TimeUnit.SECONDS)
            onMain(instrumentation) {
                assertTrue("Input did not retain the complete burst: ${input.text}", completed)
                assertEquals(expected, input.text.toString())
            }
        } finally {
            onMain(instrumentation) { input.removeTextChangedListener(watcher) }
        }
    }

    private fun onMain(instrumentation: Instrumentation, block: () -> Unit) {
        instrumentation.runOnMainSync(block)
    }

    private fun waitForOrientation(
        instrumentation: Instrumentation,
        activity: PamTestActivity,
        landscape: Boolean,
    ) {
        val deadline = SystemClock.uptimeMillis() + 10_000
        while (SystemClock.uptimeMillis() < deadline) {
            instrumentation.waitForIdleSync()
            var matches = false
            onMain(instrumentation) {
                matches = if (landscape) {
                    activity.host.width > activity.host.height
                } else {
                    activity.host.height > activity.host.width
                }
            }
            if (matches) return
            Thread.sleep(100)
        }
        throw AssertionError("Test activity did not reach the requested orientation")
    }

    private fun resizeRootToActivity(
        instrumentation: Instrumentation,
        activity: PamTestActivity,
        renderer: PamRenderer,
    ) {
        onMain(instrumentation) {
            val density = activity.host.resources.displayMetrics.density
            val width = activity.host.width / density
            val height = activity.host.height / density
            renderer.commit(
                listOf(
                    listOf(
                        Mutation.Layout(1, Frame(0f, 0f, width, height)),
                        Mutation.Layout(2, Frame(0f, 0f, width, height)),
                    ),
                ),
            )
        }
        instrumentation.waitForIdleSync()
    }

    private fun dp(view: View, value: Float): Int =
        (value * view.resources.displayMetrics.density).toInt()

    private fun roundedDp(view: View, value: Float): Int =
        (value * view.resources.displayMetrics.density + 0.5f).toInt()

    private fun View.findByTransitionName(name: String): View? {
        if (transitionName == name) {
            return this
        }
        if (this !is ViewGroup) {
            return null
        }
        for (index in 0 until childCount) {
            getChildAt(index).findByTransitionName(name)?.let { return it }
        }
        return null
    }
}
