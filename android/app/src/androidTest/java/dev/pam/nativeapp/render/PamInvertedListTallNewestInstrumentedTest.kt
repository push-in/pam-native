package dev.pam.nativeapp.render

import android.content.Intent
import android.os.SystemClock
import android.view.View
import android.widget.FrameLayout
import androidx.recyclerview.widget.LinearLayoutManager
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import dev.pam.nativeapp.PamTestActivity
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

/**
 * An inverted list resting on its newest row keeps following new rows when
 * that newest row is taller than the list (a photo message with the keyboard
 * open): at offset 0 the row is on the edge but never "completely visible".
 */
@RunWith(AndroidJUnit4::class)
class PamInvertedListTallNewestInstrumentedTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()

    @Test fun aMessageAfterARowTallerThanTheListIsShown() = withChat { chat ->
        // 41 is taller than the 900 px list.
        chat.receive(41L, tall = true)
        settle()
        main {
            val manager = chat.list.layoutManager as LinearLayoutManager
            assertEquals("tall row: first visible position", 0, manager.findFirstVisibleItemPosition())
        }
        chat.receive(42L, tall = false)
        settle()
        main {
            val manager = chat.list.layoutManager as LinearLayoutManager
            assertEquals("after the tall row: newest id", 42L, chat.ids.first())
            assertEquals("after the tall row: first visible position", 0, manager.findFirstVisibleItemPosition())
            assertTrue(
                "after the tall row: newest row completely visible",
                manager.findFirstCompletelyVisibleItemPosition() == 0,
            )
        }
    }

    private inner class Chat(val list: PamRecyclerList) {
        var ids: List<Long> = (40L downTo 1L).toList()
            private set
        private val tallIds = mutableSetOf<Long>()

        fun receive(id: Long, tall: Boolean) = main {
            if (tall) tallIds += id
            ids = listOf(id) + ids
            submit()
        }

        fun submit() {
            list.setRichItems(
                ids = ids,
                extents = ids.associateWith { if (it in tallIds) 2000f else 80f },
                mount = { _, holder ->
                    holder.addView(
                        View(list.context),
                        FrameLayout.LayoutParams(FrameLayout.LayoutParams.MATCH_PARENT, FrameLayout.LayoutParams.MATCH_PARENT),
                    )
                },
                unmount = { _, holder -> holder.removeAllViews() },
            )
        }
    }

    private fun withChat(block: (Chat) -> Unit) {
        val activity = instrumentation.startActivitySync(
            Intent(instrumentation.targetContext, PamTestActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK),
        ) as PamTestActivity
        try {
            lateinit var chat: Chat
            main {
                val list = PamRecyclerList(activity)
                list.setInverted(true)
                activity.host.addView(list, FrameLayout.LayoutParams(600, 900))
                list.setRowHeight(80f)
                chat = Chat(list)
                chat.submit()
            }
            settle()
            block(chat)
        } finally {
            main { activity.host.removeAllViews(); activity.finish() }
        }
    }

    private fun settle() {
        instrumentation.waitForIdleSync()
        SystemClock.sleep(48)
        instrumentation.waitForIdleSync()
    }

    private fun main(block: () -> Unit) = instrumentation.runOnMainSync(block)
}
