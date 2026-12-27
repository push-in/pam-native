package dev.pam.nativeapp

import android.graphics.Paint
import android.graphics.Typeface
import android.os.Looper
import android.text.TextPaint
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.atomic.AtomicReference
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

/** The default font warm-up of a cold start (board #1363). */
@RunWith(AndroidJUnit4::class)
class StartupFontsInstrumentedTest {
    /** A daemon off the main thread: it never holds the process or the first frame. */
    @Test
    fun startRunsTheWarmUpOnItsOwnDaemonThread() {
        val thread = StartupFonts.start()
        assertEquals(StartupFonts.THREAD_NAME, thread.name)
        assertTrue(thread.isDaemon)
        assertFalse(thread === Looper.getMainLooper().thread)
        thread.join(10_000L)
        assertFalse("the warm-up should finish in 10 s", thread.isAlive)
    }

    /**
     * The sample is shaped with the platform's default faces, regular and
     * bold: a zero width would mean no font was loaded.
     */
    @Test
    fun warmShapesTheSampleWithTheDefaultFaces() {
        val width = AtomicReference<Float>()
        val offMain = AtomicBoolean()
        Thread {
            offMain.set(Looper.myLooper() != Looper.getMainLooper())
            width.set(StartupFonts.warm())
        }.apply {
            start()
            join(10_000L)
        }
        assertTrue(offMain.get())
        val paint = TextPaint(Paint.ANTI_ALIAS_FLAG).apply { textSize = 16f }
        val expected = listOf(Typeface.DEFAULT, Typeface.DEFAULT_BOLD).sumOf { typeface ->
            paint.typeface = typeface
            paint.measureText(StartupFonts.SAMPLE).toDouble()
        }.toFloat()
        assertTrue(expected > 0f)
        assertEquals(expected, width.get(), 0.01f)
    }
}
