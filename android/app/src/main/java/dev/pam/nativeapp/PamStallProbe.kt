package dev.pam.nativeapp

import android.os.Looper
import android.os.Trace

/**
 * PROBE (board #1198, never merged): samples the main thread's stack every
 * 3 ms for 2 s from PamActivity.onCreate and mirrors it as nested trace
 * sections on the "pam-stall-probe" thread, outermost frame first, so the
 * perfetto trace shows where the main thread runs or blocks.
 */
internal object PamStallProbe {
    private const val SAMPLE_MS = 3L
    private const val WINDOW_MS = 2_000L
    private const val MAX_FRAMES = 48

    fun start() {
        if (android.os.Build.VERSION.SDK_INT < android.os.Build.VERSION_CODES.Q || !Trace.isEnabled()) return
        val main = Looper.getMainLooper().thread
        Thread({
            val open = ArrayList<String>()
            val end = System.nanoTime() + WINDOW_MS * 1_000_000
            while (System.nanoTime() < end) {
                val frames = main.stackTrace
                var loop = frames.indexOfFirst { it.className == "android.os.Looper" && it.methodName == "loop" }
                if (loop < 0) loop = frames.size
                val stack = frames.copyOfRange(0, loop).reversed().takeLast(MAX_FRAMES).map {
                    val cls = it.className.substringAfterLast('.')
                    "$cls.${it.methodName}:${it.lineNumber}".take(120)
                }
                var same = 0
                while (same < open.size && same < stack.size && open[same] == stack[same]) same++
                repeat(open.size - same) { Trace.endSection(); open.removeAt(open.size - 1) }
                for (i in same until stack.size) { Trace.beginSection(stack[i]); open += stack[i] }
                Thread.sleep(SAMPLE_MS)
            }
            repeat(open.size) { Trace.endSection() }
        }, "pam-stall-probe").start()
    }
}
