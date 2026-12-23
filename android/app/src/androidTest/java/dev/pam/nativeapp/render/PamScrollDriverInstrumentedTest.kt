package dev.pam.nativeapp.render

import android.content.Intent
import android.util.LongSparseArray
import android.view.View
import android.view.ViewGroup
import android.widget.FrameLayout
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.PamTestActivity
import dev.pam.nativeapp.protocol.Frame
import dev.pam.nativeapp.protocol.Mutation
import dev.pam.nativeapp.protocol.NodeKind
import dev.pam.nativeapp.protocol.NodeSpec
import dev.pam.nativeapp.protocol.PropKey
import dev.pam.nativeapp.protocol.PropValue
import org.junit.Assert.assertEquals
import org.junit.Test
import org.junit.runner.RunWith

/**
 * `scrollDriven` (#1067): a view's opacity and translation follow the offset
 * of the Scroll or list whose `nativeRef` it names, on every scroll step, with
 * no message to PHP while the user scrolls.
 */
@RunWith(AndroidJUnit4::class)
class PamScrollDriverInstrumentedTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()

    @Test
    fun theHeaderFollowsEveryScrollStepWithoutAMessageToPhp() = withRenderer { renderer, views, events ->
        // The header's own opacity (0.8) is what the driver writes over.
        commit(
            renderer,
            screen() + header(HEADER, SCREEN, 0, DRIVER, mapOf(PropKey.OPACITY to PropValue.Decimal(0.8))) +
                scroll(SCROLL, SCREEN, 1, "feed"),
        )
        val header = views()[HEADER]!!
        val scroll = views()[SCROLL] as PamScrollContainer
        val density = header.resources.displayMetrics.density
        main {
            assertEquals(1f, header.alpha, 0.001f)
            assertEquals(0f, header.translationY, 0.001f)
        }
        events.clear()

        // Every step the user scrolls through: the header is written in the
        // same scroll callback, before the frame draws.
        for (step in 1..120) {
            main {
                val offset = scrollTo(scroll, step)
                assertEquals("opacity at $step dp", 1f - offset / 120f, header.alpha, 0.002f)
                assertEquals("lift at $step dp", -offset / 3f * density, header.translationY, 0.02f * density)
            }
        }
        main {
            scrollTo(scroll, 500)
            assertEquals(0f, header.alpha, 0.001f)
            assertEquals("clamped lift", -40f * density, header.translationY, 0.01f * density)
            val offset = scrollTo(scroll, 30)
            assertEquals(1f - offset / 120f, header.alpha, 0.002f)
        }
        instrumentation.waitForIdleSync()
        assertEquals("no PHP event while scrolling", emptyList<String>(), events.toList())

        // Removing the driver gives the view its own properties back.
        commit(renderer, listOf(Mutation.Update(HEADER, PropKey.SCROLL_DRIVER, null)))
        main {
            assertEquals("the header's own opacity", 0.8f, header.alpha, 0.001f)
            assertEquals(0f, header.translationY, 0.001f)
            scrollTo(scroll, 90)
            assertEquals("a removed driver no longer follows", 0.8f, header.alpha, 0.001f)
        }
    }

    @Test
    fun aHorizontalDriverReadsTheXOffset() = withRenderer { renderer, views, _ ->
        commit(
            renderer,
            screen() + header(HEADER, SCREEN, 0, "pager|x\n$FADE") +
                scroll(SCROLL, SCREEN, 1, "pager", horizontal = true),
        )
        val header = views()[HEADER]!!
        val scroll = views()[SCROLL] as PamScrollContainer
        main {
            val offset = scrollTo(scroll, 60, horizontal = true)
            assertEquals(1f - offset / 120f, header.alpha, 0.002f)
        }
    }

    @Test
    fun eachHeaderFollowsTheScrollOfItsOwnScreen() = withRenderer { renderer, views, _ ->
        // The same screen pushed twice: both name their list "feed".
        commit(
            renderer,
            screen() +
                container(FIRST, SCREEN, 0) + header(HEADER, FIRST, 0, DRIVER) + scroll(SCROLL, FIRST, 1, "feed") +
                container(SECOND, SCREEN, 1) + header(OTHER_HEADER, SECOND, 0, DRIVER) +
                scroll(OTHER_SCROLL, SECOND, 1, "feed"),
        )
        val first = views()[HEADER]!!
        val second = views()[OTHER_HEADER]!!
        main {
            val offset = scrollTo(views()[OTHER_SCROLL] as PamScrollContainer, 60)
            assertEquals("the other screen's header stays", 1f, first.alpha, 0.001f)
            assertEquals(1f - offset / 120f, second.alpha, 0.002f)
            scrollTo(views()[SCROLL] as PamScrollContainer, 120)
            assertEquals(0f, first.alpha, 0.001f)
            assertEquals(1f - offset / 120f, second.alpha, 0.002f)
        }
    }

    @Test
    fun aDriverMountedBeforeItsSourceFollowsItOnceItArrives() = withRenderer { renderer, views, _ ->
        commit(renderer, screen() + header(HEADER, SCREEN, 0, DRIVER))
        val header = views()[HEADER]!!
        main { assertEquals("no source yet: offset 0", 1f, header.alpha, 0.001f) }
        commit(renderer, scroll(SCROLL, SCREEN, 1, "feed"))
        val scroll = views()[SCROLL] as PamScrollContainer
        main {
            val offset = scrollTo(scroll, 60)
            assertEquals(1f - offset / 120f, header.alpha, 0.002f)
        }

        // The source loses its ref: the header goes back to offset 0 and
        // stops following.
        commit(renderer, listOf(Mutation.Update(SCROLL, PropKey.NATIVE_REF, null)))
        main {
            assertEquals(1f, header.alpha, 0.001f)
            scrollTo(scroll, 120)
            assertEquals(1f, header.alpha, 0.001f)
        }

        // A source that is removed with its subtree releases the header too.
        commit(renderer, listOf(Mutation.Update(SCROLL, PropKey.NATIVE_REF, PropValue.Text("feed"))))
        main { assertEquals("the ref is back at the current offset", 0f, header.alpha, 0.001f) }
        commit(renderer, listOf(Mutation.Remove(SCROLL)))
        main { assertEquals(1f, header.alpha, 0.001f) }
    }

    @Test
    fun aListSourceDrivesItsHeaderFromTheRowOffset() {
        val activity = instrumentation.startActivitySync(
            Intent(instrumentation.targetContext, PamTestActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        ) as PamTestActivity
        try {
            lateinit var list: PamRecyclerList
            lateinit var header: View
            val drivers = PamScrollDrivers()
            main {
                list = PamRecyclerList(activity)
                list.setTag(dev.pam.nativeapp.R.id.pam_native_ref, "feed")
                header = View(activity)
                val column = FrameLayout(activity)
                column.addView(header, FrameLayout.LayoutParams(100, 40))
                column.addView(list, FrameLayout.LayoutParams(300, 400))
                activity.host.addView(column, FrameLayout.LayoutParams(300, 440))
                val ids = (1L..40L).toList()
                list.setRichItems(
                    ids = ids,
                    extents = ids.associateWith { 60f },
                    mount = { _, holder ->
                        holder.addView(View(activity), FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
                    },
                    unmount = { _, holder -> holder.removeAllViews() },
                )
                list.setOnOffsetChanged { x, y -> drivers.publish(list, x, y) { sequenceOf(list) } }
                drivers.bind(1L, PamScrollDriverBinding(header, PamScrollDriverSpec.parse(DRIVER)!!)) { sequenceOf(list) }
            }
            instrumentation.waitForIdleSync()
            main {
                list.scrollBy(0, (90 * list.resources.displayMetrics.density).toInt())
            }
            instrumentation.waitForIdleSync()
            main {
                val offset = list.offsetDp()[1]
                assertEquals(90f, offset, 1f)
                assertEquals(1f - offset / 120f, header.alpha, 0.002f)
            }
        } finally {
            main { activity.finish() }
        }
    }

    /**
     * Scrolls to [dp] on the pixel grid and returns the offset (dp) the view
     * actually reached: off whole-number densities (2.625 on the CI
     * emulators) 1 dp lands on 2 px, 0.762 dp, and that is what the driver reads.
     */
    private fun scrollTo(scroll: PamScrollContainer, dp: Int, horizontal: Boolean = false): Float {
        val density = scroll.resources.displayMetrics.density
        val px = (dp * density).toInt()
        val inner = scroll.getChildAt(0)
        if (horizontal) inner.scrollTo(px, 0) else inner.scrollTo(0, px)
        return (if (horizontal) inner.scrollX else inner.scrollY) / density
    }

    private fun main(block: () -> Unit) = instrumentation.runOnMainSync(block)

    private fun commit(renderer: PamRenderer, mutations: List<Mutation>) {
        main { renderer.commit(listOf(mutations)) }
        instrumentation.waitForIdleSync()
    }

    private fun withRenderer(
        body: (PamRenderer, () -> LongSparseArray<View>, MutableList<String>) -> Unit,
    ) {
        val activity = instrumentation.startActivitySync(
            Intent(instrumentation.targetContext, PamTestActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        ) as PamTestActivity
        val events = java.util.Collections.synchronizedList(mutableListOf<String>())
        lateinit var renderer: PamRenderer
        try {
            main { renderer = PamRenderer(activity, activity.host) { id, kind, _ -> events += "$id:$kind" } }
            val field = PamRenderer::class.java.getDeclaredField("views").apply { isAccessible = true }
            @Suppress("UNCHECKED_CAST")
            body(renderer, { field.get(renderer) as LongSparseArray<View> }, events)
        } finally {
            main {
                renderer.close()
                activity.finish()
            }
        }
    }

    private fun screen() = listOf(
        Mutation.Create(NodeSpec(SCREEN, 0, 0, NodeKind.SCREEN, emptyMap())),
        Mutation.Layout(SCREEN, Frame(0f, 0f, 360f, 720f)),
        Mutation.SetRoot(SCREEN),
    )

    private fun container(id: Long, parent: Long, index: Int) = listOf(
        // A test id keeps the container a real view (not flattened into its parent).
        Mutation.Create(NodeSpec(id, parent, index, NodeKind.VIEW, mapOf(PropKey.TEST_ID to PropValue.Text("screen-$id")))),
        Mutation.Layout(id, Frame(0f, index * 360f, 360f, 360f)),
    )

    private fun header(id: Long, parent: Long, index: Int, driver: String, own: Map<PropKey, PropValue> = emptyMap()) = listOf(
        Mutation.Create(NodeSpec(id, parent, index, NodeKind.VIEW, own + (PropKey.SCROLL_DRIVER to PropValue.Text(driver)))),
        Mutation.Layout(id, Frame(0f, 0f, 360f, 56f)),
    )

    private fun scroll(id: Long, parent: Long, index: Int, ref: String, horizontal: Boolean = false) = listOf(
        Mutation.Create(
            NodeSpec(
                id, parent, index, NodeKind.SCROLL,
                buildMap {
                    put(PropKey.NATIVE_REF, PropValue.Text(ref))
                    if (horizontal) put(PropKey.SCROLL_HORIZONTAL, PropValue.Flag(true))
                },
            ),
        ),
        Mutation.Layout(id, Frame(0f, 56f, 360f, 300f)),
        Mutation.Create(NodeSpec(id + 100, id, 0, NodeKind.VIEW, mapOf(PropKey.TEST_ID to PropValue.Text("content-$id")))),
        Mutation.Layout(id + 100, if (horizontal) Frame(0f, 0f, 3000f, 300f) else Frame(0f, 0f, 360f, 3000f)),
    )

    private companion object {
        const val SCREEN = 1L
        const val HEADER = 2L
        const val SCROLL = 3L
        const val FIRST = 4L
        const val SECOND = 5L
        const val OTHER_HEADER = 6L
        const val OTHER_SCROLL = 7L

        /** `Worklet::input()->interpolate(0, 120, 1, 0)->clamp(0, 1)` on opacity (PHP encoding). */
        const val FADE = "1|UE5XMQMAAQAIBAAAAAAAAAAAAAAAAAAAXkAAAAAAAADwPwAAAAAAAAAABwIAAAAAAAAAAAAAAAAAAPA/"

        /** The fade plus `interpolate(0, 120, 0, -40)->clamp(-40, 0)` on translateY. */
        const val DRIVER = "feed|y\n$FADE\n" +
            "3|UE5XMQMAAQAIBAAAAAAAAAAAAAAAAAAAXkAAAAAAAAAAAAAAAAAAAETABwIAAAAAAABEwAAAAAAAAAAA"
    }
}
