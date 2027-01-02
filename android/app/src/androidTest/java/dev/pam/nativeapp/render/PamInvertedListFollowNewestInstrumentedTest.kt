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
 * An inverted list resting on its newest row (a chat timeline) shows each row
 * that becomes the newest, like a React Native inverted FlatList at offset 0;
 * RecyclerView's own anchor used to keep the old newest row on the edge and
 * push every new message out of view (the `chatStream` benchmark scenario). A reader scrolled
 * back into the history keeps their place.
 */
@RunWith(AndroidJUnit4::class)
class PamInvertedListFollowNewestInstrumentedTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()

    @Test fun eachMessageReceivedAtTheNewestRowIsShown() = withChat(history = 40) { chat ->
        assertNewestShown(chat, 40L, "opened")
        for (id in 41L..70L) {
            chat.receive(id)
            settle()
            assertNewestShown(chat, id, "after message $id")
        }
    }

    @Test fun messagesReceivedBeforeTheNextLayoutAreAllFollowed() = withChat(history = 40) { chat ->
        // A PHP stream can deliver several batches inside one frame.
        for (first in listOf(41L, 44L, 47L)) {
            main {
                chat.receiveNow(first)
                chat.receiveNow(first + 1)
                chat.receiveNow(first + 2)
            }
            settle()
            assertNewestShown(chat, first + 2, "after the burst from $first")
        }
    }

    @Test fun aReplacedNewestRowIsShown() = withChat(history = 40) { chat ->
        // An optimistic row (id -1) replaced by the server's row.
        chat.receive(-1L)
        settle()
        assertNewestShown(chat, -1L, "optimistic row")
        main { chat.replaceNewest(41L) }
        settle()
        assertNewestShown(chat, 41L, "server row")
    }

    @Test fun aMessageAfterARowTallerThanTheListIsShown() = withChat(history = 40) { chat ->
        // A photo taller than the 900 px list (the keyboard open) is on the
        // edge at offset 0 but never completely visible.
        chat.receive(41L, extent = 2000f)
        settle()
        main {
            val manager = chat.list.layoutManager as LinearLayoutManager
            assertEquals("tall row: first visible position", 0, manager.findFirstVisibleItemPosition())
        }
        chat.receive(42L)
        settle()
        assertNewestShown(chat, 42L, "after the tall row")
    }

    @Test fun aReaderPartwayUpATallRowKeepsTheirPlace() = withChat(history = 40) { chat ->
        chat.receive(41L, extent = 2000f)
        settle()
        main { chat.list.scrollBy(0, -300) }
        settle()
        var tallTop = 0
        main { tallTop = (chat.list.layoutManager as LinearLayoutManager).findViewByPosition(0)!!.top }
        chat.receive(42L)
        settle()
        main {
            val manager = chat.list.layoutManager as LinearLayoutManager
            val tall = manager.findViewByPosition(chat.ids.indexOf(41L))
            assertTrue("the tall row still on screen", tall != null)
            assertEquals("the tall row top", tallTop, tall!!.top)
            assertTrue("the newest row stays out of view", manager.findFirstVisibleItemPosition() > 0)
        }
    }

    @Test fun aReaderScrolledIntoTheHistoryKeepsTheirPlace() = withChat(history = 40) { chat ->
        main { chat.list.scrollBy(0, -400) }
        settle()
        var anchorId = 0L
        var anchorTop = 0
        main {
            val child = chat.list.getChildAt(chat.list.childCount / 2)
            anchorId = chat.ids[chat.list.getChildAdapterPosition(child)]
            anchorTop = child.top
        }
        for (id in 41L..45L) {
            chat.receive(id)
            settle()
        }
        main {
            val manager = chat.list.layoutManager as LinearLayoutManager
            val view = manager.findViewByPosition(chat.ids.indexOf(anchorId))
            assertTrue("row $anchorId still on screen", view != null)
            assertEquals("row $anchorId top", anchorTop, view!!.top)
            assertTrue("the newest row stays out of view", manager.findFirstVisibleItemPosition() > 0)
        }
    }

    private fun assertNewestShown(chat: Chat, id: Long, description: String) = main {
        val manager = chat.list.layoutManager as LinearLayoutManager
        assertEquals("$description: newest id", id, chat.ids.first())
        assertEquals("$description: first completely visible position", 0, manager.findFirstCompletelyVisibleItemPosition())
    }

    private inner class Chat(val list: PamRecyclerList, history: Int) {
        /** Newest first, as an inverted list's data. */
        var ids: List<Long> = (history.toLong() downTo 1L).toList()
            private set
        private val extents = mutableMapOf<Long, Float>()

        fun receive(id: Long, extent: Float = 80f) = main { receiveNow(id, extent) }

        fun receiveNow(id: Long, extent: Float = 80f) {
            extents[id] = extent
            ids = listOf(id) + ids
            submit()
        }

        fun replaceNewest(id: Long) {
            ids = listOf(id) + ids.drop(1)
            submit()
        }

        fun submit() {
            list.setRichItems(
                ids = ids,
                extents = ids.associateWith { extents[it] ?: 80f },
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

    private fun withChat(history: Int, block: (Chat) -> Unit) {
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
                chat = Chat(list, history)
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
