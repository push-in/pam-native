package dev.pam.bench.contract

import android.os.Bundle
import android.os.SystemClock
import android.os.Trace
import androidx.activity.ComponentActivity
import androidx.activity.compose.BackHandler
import androidx.activity.compose.ReportDrawn
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.compose.animation.core.CubicBezierEasing
import androidx.compose.animation.core.RepeatMode
import androidx.compose.animation.core.animateFloat
import androidx.compose.animation.core.infiniteRepeatable
import androidx.compose.animation.core.rememberInfiniteTransition
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.wrapContentWidth
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.BasicTextField
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.SideEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import coil3.compose.AsyncImage
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.flow
import kotlinx.coroutines.flow.flowOn

/**
 * The screens of `benchmarks/mobile/contract.json` as a plain Compose app:
 * the showcase gallery (launch screen), its technical lab, the 10,000-row
 * list, the 120 Hz state stream, the photo list, the keyboard screen, the
 * animated cards and the chat receiving messages. The accessibility
 * descriptions are the contract's targets, so the same macrobenchmark drives
 * both apps. Keep the screens in step with `examples/showcase`.
 */
class MainActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        enableEdgeToEdge()
        super.onCreate(savedInstanceState)
        setContent { ContractApp() }
    }
}

private enum class Route { Gallery, Lab, Details, Stream, Images, Keyboard, Animation, Chat }

/** contract.json phpStateStream: one state change every 8 ms for 5 s. */
private const val UPDATE_INTERVAL_MS = 8L
private const val STREAM_DURATION_MS = 5_000L
private const val ROWS = 10_000
private const val PHOTOS = 32

/** contract.json animation: 12 cards, 600 ms out and 600 ms back, CSS ease-in-out. */
private const val ANIMATED_CARDS = 12
private const val ANIMATION_HALF_MS = 600
private val EaseInOut = CubicBezierEasing(0.42f, 0f, 0.58f, 1f)

/** The marker of StreamStateFramesMetric in android/macrobenchmark. */
private const val STATE_SECTION = "PamBench.state"

@Stable
private class StreamState {
    var updates by mutableIntStateOf(0)
    var progress by mutableFloatStateOf(0f)
    var streaming by mutableStateOf(false)
    var streamed by mutableStateOf(false)

    /** phpStateStreamBare: the list is off the screen while the stream runs. */
    var bare by mutableStateOf(false)
    var run by mutableIntStateOf(0)
}

/** contract.json chatStream: 40 messages of history, then one every 8 ms for 5 s. */
private const val CHAT_HISTORY = 40
private val chatTexts = listOf(
    "On my way.",
    "The build finished, the store upload is next. I will post the link here.",
    "Can you check the second screen? The list keeps its place when new rows arrive, and the keyboard no longer covers the field after the last change.",
    "Sounds good!",
)

private class Message(val id: Int) {
    val text = "#$id ${chatTexts[id % chatTexts.size]}"
}

private fun chatHistory(): List<Message> = (CHAT_HISTORY downTo 1).map(::Message)

@Stable
private class ChatState {
    /** Newest first, like the inverted PAM list. */
    val messages = mutableStateListOf<Message>().apply { addAll(chatHistory()) }
    var received by mutableIntStateOf(0)
    var streaming by mutableStateOf(false)
    var streamed by mutableStateOf(false)
    var run by mutableIntStateOf(0)
    val list = LazyListState()

    /**
     * Idle with the newest message whole on the edge. Read before a message
     * lands: until the next measure the list still reports its old position,
     * so every message of a burst between two frames sees the same answer.
     */
    fun restingAtNewest(): Boolean =
        !list.isScrollInProgress && list.firstVisibleItemIndex == 0 && list.firstVisibleItemScrollOffset == 0

    /**
     * A reader resting on the newest message keeps seeing the newest one, like
     * the inverted PAM list. LazyColumn keeps the first visible key otherwise:
     * the old newest message stays on the edge and the new one lands out of
     * view. A reader scrolled into the history keeps their place.
     */
    fun receive(message: Message) {
        val follow = restingAtNewest()
        messages.add(0, message)
        if (follow) list.requestScrollToItem(0)
    }
}

private data class Tick(val updates: Int, val progress: Float, val done: Boolean)

/**
 * The data source the screen subscribes to, producing off the main thread.
 * Same cadence as `Timers::every(8, …)` on the PAM side: tick n is due n
 * intervals after the start, so a late wake-up does not push the later ticks
 * back, and ticks already overdue when the producer gets the CPU are skipped,
 * not emitted in a burst.
 */
private fun ticks(): Flow<Tick> = flow {
    val started = SystemClock.uptimeMillis()
    var deadline = started + UPDATE_INTERVAL_MS
    var updates = 0
    while (true) {
        delay(deadline - SystemClock.uptimeMillis())
        val now = SystemClock.uptimeMillis()
        val elapsed = now - started
        updates++
        val done = elapsed >= STREAM_DURATION_MS
        emit(Tick(updates, (elapsed.toFloat() / STREAM_DURATION_MS).coerceAtMost(1f), done))
        if (done) break
        deadline = nextDeadline(deadline, SystemClock.uptimeMillis(), UPDATE_INTERVAL_MS)
    }
}.flowOn(Dispatchers.Default)

@Composable
private fun ContractApp() {
    val stack = remember { mutableStateListOf(Route.Gallery) }
    val stream = remember { StreamState() }
    val chat = remember { ChatState() }
    var count by remember { mutableIntStateOf(0) }
    val push: (Route) -> Unit = { stack.add(it) }
    val back: () -> Unit = { if (stack.size > 1) stack.removeAt(stack.lastIndex) }

    BackHandler(enabled = stack.size > 1, onBack = back)
    LaunchedEffect(stream.run) {
        if (stream.run == 0) return@LaunchedEffect
        ticks().collect { tick ->
            stream.updates = tick.updates
            stream.progress = tick.progress
            if (tick.done) {
                stream.streaming = false
                stream.streamed = true
            }
        }
    }

    LaunchedEffect(chat.run) {
        if (chat.run == 0) return@LaunchedEffect
        // The same producer as the stream, off the main thread: each tick is
        // one message received.
        ticks().collect { tick ->
            chat.received = tick.updates
            chat.receive(Message(CHAT_HISTORY + tick.updates))
            if (tick.done) {
                chat.streaming = false
                chat.streamed = true
            }
        }
    }

    when (stack.last()) {
        Route.Gallery -> Gallery(onLab = { push(Route.Lab) })
        Route.Lab -> Lab(count = count, onPatch = { count++ }, push = push)
        Route.Details -> Details(back)
        Route.Stream -> Stream(stream, back) { bare ->
            if (!stream.streaming) {
                stream.bare = bare
                stream.streaming = true
                stream.streamed = false
                stream.updates = 0
                stream.progress = 0f
                stream.run++
            }
        }
        Route.Images -> Images(back)
        Route.Keyboard -> Keyboard(back)
        Route.Animation -> AnimatedCards(back)
        Route.Chat -> Chat(chat, back) {
            if (!chat.streaming) {
                chat.streaming = true
                chat.streamed = false
                chat.received = 0
                chat.messages.clear()
                chat.messages.addAll(chatHistory())
                chat.list.requestScrollToItem(0)
                chat.run++
            }
        }
    }
}

private val Ink = Color(0xFF08111F)

@Composable
private fun Gallery(onLab: () -> Unit) {
    ReportDrawn()
    Column(
        Modifier.fillMaxSize().background(Ink).safeDrawingPadding()
            .verticalScroll(rememberScrollState()).padding(20.dp),
        verticalArrangement = Arrangement.spacedBy(16.dp),
    ) {
        Row(Modifier.height(56.dp), horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text("PAM NATIVE GALLERY", Modifier.height(24.dp), color = Color(0xFF63E6BE), fontSize = 11.sp, fontWeight = FontWeight.Bold, letterSpacing = 0.1.sp)
                Text("PHP that feels impossible.", Modifier.height(32.dp), color = Color(0xFFF7FAFC), fontSize = 22.sp, fontWeight = FontWeight.Bold)
            }
            Box(
                Modifier.size(52.dp).clip(RoundedCornerShape(16.dp)).background(Color(0xFF142235))
                    .clickable(onClick = onLab).semantics { contentDescription = "Open the technical lab" },
                contentAlignment = Alignment.Center,
            ) { Text("LAB", color = Color(0xFFB7C5D8), fontSize = 12.sp, fontWeight = FontWeight.Bold) }
        }
        Column(
            Modifier.clip(RoundedCornerShape(24.dp)).background(Color(0xFF10263A))
                .border(1.dp, Color(0xFF244158), RoundedCornerShape(24.dp)).padding(20.dp),
            verticalArrangement = Arrangement.spacedBy(8.dp),
        ) {
            Text("TRULY NATIVE · ZERO JAVASCRIPT", Modifier.height(24.dp), color = Color(0xFF63E6BE), fontSize = 13.sp, fontWeight = FontWeight.Bold)
            Text("Four products. One persistent PHP runtime.", Modifier.height(136.dp), color = Color.White, fontSize = 30.sp, fontWeight = FontWeight.Bold, lineHeight = 35.sp)
            Text(
                "Open each experience and interact with it. Every control below is native and reconciled by the C engine.",
                Modifier.height(72.dp), color = Color(0xFFB7C5D8), fontSize = 15.sp, lineHeight = 22.sp,
            )
            Row(Modifier.height(64.dp), horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                Stat("5.8 MiB", "APK benchmark")
                Stat("408 ms", "fully drawn")
            }
        }
        Text("Choose an experience", Modifier.height(30.dp), color = Color(0xFFF7FAFC), fontSize = 18.sp, fontWeight = FontWeight.Bold)
        Experience("Open local marketplace", Color(0xFFFFF2E8), Color(0xFFFF6B21), "GO", "Local marketplace", "Discovery, catalog and ordering with instant feedback.", Color(0xFF41170A), Color(0xFF89513A))
        Experience("Open offline finance dashboard", Color(0xFFEAF2FF), Color(0xFF2D6CDF), "$", "Offline finance", "Balance, insights and activity available without a network.", Color(0xFF102B55), Color(0xFF526C91))
        Experience("Open media chat", Color(0xFFE9FBF4), Color(0xFF17A673), "CH", "Media chat", "Native composer with optimistic updates driven by PHP.", Color(0xFF0D4938), Color(0xFF49766A))
        Experience("Open field operations", Color(0xFFFFF8D9), Color(0xFFB98A00), "OP", "Field operations", "Routes, capture and resilient synchronization.", Color(0xFF493A08), Color(0xFF766A3D))
        Text("Android API 26–36 · iOS UIKit · PHP 8.5 · C", Modifier.fillMaxWidth().height(42.dp), color = Color(0xFF71859D), fontSize = 12.sp, textAlign = TextAlign.Center)
    }
}

@Composable
private fun RowScope.Stat(value: String, label: String) {
    Column(Modifier.weight(1f).clip(RoundedCornerShape(14.dp)).background(Color(0xFF163149)).padding(10.dp)) {
        Text(value, Modifier.height(25.dp), color = Color.White, fontSize = 19.sp, fontWeight = FontWeight.Bold)
        Text(label, Modifier.height(20.dp), color = Color(0xFF8FA8C0), fontSize = 12.sp)
    }
}

@Composable
private fun Experience(
    description: String,
    background: Color,
    accent: Color,
    badge: String,
    title: String,
    subtitle: String,
    titleColor: Color,
    subtitleColor: Color,
) {
    Row(
        Modifier.fillMaxWidth().height(116.dp).clip(RoundedCornerShape(20.dp)).background(background)
            .clickable {}.semantics { contentDescription = description }.padding(16.dp),
        horizontalArrangement = Arrangement.spacedBy(14.dp),
    ) {
        Box(Modifier.size(58.dp).clip(RoundedCornerShape(18.dp)).background(accent), contentAlignment = Alignment.Center) {
            Text(badge, color = Color.White, fontSize = 20.sp, fontWeight = FontWeight.Bold)
        }
        Column(Modifier.weight(1f), verticalArrangement = Arrangement.spacedBy(3.dp)) {
            Text(title, Modifier.height(23.dp), color = titleColor, fontSize = 17.sp, fontWeight = FontWeight.Bold)
            Text(subtitle, Modifier.height(39.dp), color = subtitleColor, fontSize = 13.sp, lineHeight = 18.sp)
        }
        Text("›", Modifier.width(24.dp).height(58.dp), color = accent, fontSize = 22.sp, fontWeight = FontWeight.Bold)
    }
}

private val Slate = Color(0xFF0F172A)

@Composable
private fun Lab(count: Int, onPatch: () -> Unit, push: (Route) -> Unit) {
    Column(
        Modifier.fillMaxSize().background(Slate).safeDrawingPadding()
            .verticalScroll(rememberScrollState()).padding(20.dp),
        verticalArrangement = Arrangement.spacedBy(10.dp),
    ) {
        Text("PAM NATIVE LAB", Modifier.height(28.dp), color = Color(0xFF86EFAC), fontSize = 13.sp, fontWeight = FontWeight.Bold, letterSpacing = 1.2.sp)
        Row(Modifier.height(52.dp), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            LabButton("Patch #$count", "benchmark-counter", Color(0xFF22C55E), Color(0xFF052E16), onPatch)
            LabButton("10K list", "benchmark-list-route", Color(0xFF334155), Color(0xFFF8FAFC)) { push(Route.Details) }
        }
        Row(Modifier.height(44.dp), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            LabButton("PHP stream", "benchmark-stream-route", Color(0xFF334155), Color(0xFFF8FAFC)) { push(Route.Stream) }
            LabButton("Photo list", "benchmark-images-route", Color(0xFF334155), Color(0xFFF8FAFC)) { push(Route.Images) }
        }
        Row(Modifier.height(44.dp), horizontalArrangement = Arrangement.spacedBy(10.dp)) {
            LabButton("Keyboard", "benchmark-keyboard-route", Color(0xFF334155), Color(0xFFF8FAFC)) { push(Route.Keyboard) }
            LabButton("Animation", "benchmark-animation-route", Color(0xFF334155), Color(0xFFF8FAFC)) { push(Route.Animation) }
            LabButton("Chat", "benchmark-chat-route", Color(0xFF334155), Color(0xFFF8FAFC)) { push(Route.Chat) }
        }
        Text("PHP logic. Native pixels.", Modifier.height(76.dp), color = Color(0xFFF8FAFC), fontSize = 30.sp, fontWeight = FontWeight.Bold, lineHeight = 36.sp)
        Text("Real Android views, persistent PHP and incremental C diffing.", Modifier.height(52.dp), color = Color(0xFFCBD5E1), fontSize = 15.sp, lineHeight = 21.sp)
    }
}

@Composable
private fun RowScope.LabButton(label: String, description: String, container: Color, content: Color, onClick: () -> Unit) {
    Button(
        onClick = onClick,
        modifier = Modifier.weight(1f).fillMaxHeight().semantics { contentDescription = description },
        shape = RoundedCornerShape(10.dp),
        colors = ButtonDefaults.buttonColors(containerColor = container, contentColor = content),
    ) { Text(label, fontWeight = FontWeight.Bold) }
}

@Composable
private fun Page(content: @Composable ColumnScope.() -> Unit) {
    Column(
        Modifier.fillMaxSize().background(Color.White).safeDrawingPadding().padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(8.dp),
        content = content,
    )
}

@Composable
private fun BackButton(back: () -> Unit) {
    Button(onClick = back, modifier = Modifier.width(96.dp).semantics { contentDescription = "benchmark-back" }) {
        Text("Back")
    }
}

private val rowLabels = List(ROWS) { "Virtualized native row #${it + 1}" }

@Composable
private fun TextRows(description: String, modifier: Modifier) {
    LazyColumn(modifier.semantics { contentDescription = description }) {
        items(ROWS, key = { it }) { index ->
            Text(rowLabels[index], Modifier.fillMaxWidth().height(48.dp).padding(horizontal = 16.dp), fontSize = 16.sp)
        }
    }
}

@Composable
private fun Details(back: () -> Unit) = Page {
    Row(Modifier.height(52.dp), horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
        BackButton(back)
        Text("10,000 native rows", Modifier.weight(1f), fontSize = 20.sp)
    }
    // The showcase loads a remote hero here; the contract runs offline, so
    // both apps keep an empty 160 dp slot.
    Box(Modifier.fillMaxWidth().height(160.dp))
    TextRows("benchmark-large-list", Modifier.weight(1f))
}

@Composable
private fun Stream(state: StreamState, back: () -> Unit, start: (bare: Boolean) -> Unit) = Page {
    Row(Modifier.height(52.dp), horizontalArrangement = Arrangement.spacedBy(12.dp)) {
        BackButton(back)
        Button(onClick = { start(false) }, modifier = Modifier.weight(1f).semantics { contentDescription = "benchmark-stream-start" }) {
            Text("Start")
        }
        Button(onClick = { start(true) }, modifier = Modifier.weight(1f).semantics { contentDescription = "benchmark-stream-start-bare" }) {
            Text("Bare")
        }
    }
    val status = if (state.streamed) "Done: ${state.updates} updates" else "Update ${state.updates}"
    val description = if (state.streamed) "benchmark-stream-done" else "benchmark-stream-status"
    // This scope recomposes only when it read a new value of the stream, and
    // a recomposition is applied in the frame that draws it: one section per
    // frame with a new state, the PamNative.mount of the PAM app
    // (StreamStateFramesMetric, board #1057).
    SideEffect {
        Trace.beginSection(STATE_SECTION)
        Trace.endSection()
    }
    Text(status, Modifier.height(32.dp).semantics { contentDescription = description }, fontSize = 17.sp)
    Box(Modifier.fillMaxWidth().height(8.dp).background(Color(0xFFE2E8F0))) {
        Box(Modifier.fillMaxHeight().fillMaxWidth(state.progress).background(Color(0xFF22C55E)))
    }
    if (state.streaming && state.bare) {
        Box(Modifier.weight(1f))
    } else {
        TextRows("benchmark-stream-list", Modifier.weight(1f))
    }
}

@Composable
private fun Images(back: () -> Unit) = Page {
    Row(Modifier.height(52.dp), horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
        BackButton(back)
        Text("10,000 rows with photos", Modifier.weight(1f), fontSize = 20.sp)
    }
    LazyColumn(Modifier.weight(1f).semantics { contentDescription = "benchmark-images-list" }) {
        items(ROWS, key = { it }) { index ->
            Row(
                Modifier.fillMaxWidth().height(64.dp).padding(vertical = 4.dp),
                horizontalArrangement = Arrangement.spacedBy(12.dp),
                verticalAlignment = Alignment.CenterVertically,
            ) {
                AsyncImage(
                    model = "file:///android_asset/photos/p%02d.jpg".format(index % PHOTOS + 1),
                    contentDescription = null,
                    modifier = Modifier.size(56.dp).clip(RoundedCornerShape(8.dp)),
                    contentScale = ContentScale.Crop,
                )
                Text("Photo row #${index + 1}", Modifier.weight(1f), fontSize = 16.sp)
            }
        }
    }
}

private val messageLabels = List(ROWS) { "Message row #${it + 1}" }

/** keyboardOpen: a message field under a 10,000-row list; `Page` pads for the IME (safeDrawing). */
@Composable
private fun Keyboard(back: () -> Unit) = Page {
    var draft by remember { mutableStateOf("") }
    Row(Modifier.height(52.dp), horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
        BackButton(back)
        Text("Keyboard", Modifier.weight(1f), fontSize = 20.sp)
    }
    LazyColumn(Modifier.weight(1f).semantics { contentDescription = "benchmark-keyboard-list" }) {
        items(ROWS, key = { it }) { index ->
            Text(messageLabels[index], Modifier.fillMaxWidth().height(48.dp).padding(horizontal = 16.dp), fontSize = 16.sp)
        }
    }
    BasicTextField(
        value = draft,
        onValueChange = { draft = it },
        modifier = Modifier.fillMaxWidth().height(52.dp)
            .background(Color(0xFFF1F5F9), RoundedCornerShape(10.dp))
            .padding(horizontal = 12.dp, vertical = 14.dp)
            .semantics { contentDescription = "benchmark-keyboard-input" },
        textStyle = TextStyle(fontSize = 16.sp),
        singleLine = true,
    )
}

/** animation: 12 cards scale to 1.15, fade to 0.6 and lift 12 dp, and back, forever. */
@Composable
private fun AnimatedCards(back: () -> Unit) = Page {
    val loop = rememberInfiniteTransition(label = "cards")
    val progress by loop.animateFloat(
        initialValue = 0f,
        targetValue = 1f,
        animationSpec = infiniteRepeatable(tween(ANIMATION_HALF_MS, easing = EaseInOut), RepeatMode.Reverse),
        label = "progress",
    )
    Row(Modifier.height(52.dp), horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
        BackButton(back)
        Text("Animation", Modifier.weight(1f).semantics { contentDescription = "benchmark-animation-running" }, fontSize = 20.sp)
    }
    repeat(ANIMATED_CARDS) { card ->
        Box(
            Modifier.fillMaxWidth().height(48.dp)
                .graphicsLayer {
                    val scale = 1f + 0.15f * progress
                    scaleX = scale
                    scaleY = scale
                    alpha = 1f - 0.4f * progress
                    translationY = -12.dp.toPx() * progress
                }
                .background(Color(0xFFE2E8F0), RoundedCornerShape(12.dp))
                .padding(12.dp),
        ) {
            Text("Card ${card + 1}", fontSize = 16.sp)
        }
    }
}

/**
 * chatStream: an inverted, keyed list of bubbles (1 to 3 lines) resting on
 * the newest message; a reader at the newest message stays there as
 * messages arrive ([ChatState.receive]).
 */
@Composable
private fun Chat(state: ChatState, back: () -> Unit, start: () -> Unit) = Page {
    Row(Modifier.height(52.dp), horizontalArrangement = Arrangement.spacedBy(12.dp)) {
        BackButton(back)
        Button(onClick = start, modifier = Modifier.weight(1f).semantics { contentDescription = "benchmark-chat-start" }) {
            Text("Start")
        }
    }
    val status = if (state.streamed) "Done: ${state.received} messages" else "Received ${state.received}"
    val description = if (state.streamed) "benchmark-chat-done" else "benchmark-chat-status"
    Text(status, Modifier.height(32.dp).semantics { contentDescription = description }, fontSize = 17.sp)
    LazyColumn(
        Modifier.weight(1f).semantics { contentDescription = "benchmark-chat-list" },
        state = state.list,
        reverseLayout = true,
    ) {
        items(state.messages, key = { it.id }) { message ->
            val sent = message.id % 2 == 0
            Box(Modifier.fillMaxWidth().padding(vertical = 4.dp), contentAlignment = if (sent) Alignment.CenterEnd else Alignment.CenterStart) {
                Text(
                    message.text,
                    Modifier.fillMaxWidth(0.8f).wrapContentWidth(if (sent) Alignment.End else Alignment.Start)
                        .background(if (sent) Color(0xFF2563EB) else Color(0xFFE2E8F0), RoundedCornerShape(16.dp))
                        .padding(horizontal = 12.dp, vertical = 8.dp),
                    color = if (sent) Color.White else Color(0xFF0F172A),
                    fontSize = 16.sp,
                    lineHeight = 21.sp,
                )
            }
        }
    }
}
