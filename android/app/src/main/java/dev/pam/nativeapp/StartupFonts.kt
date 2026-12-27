package dev.pam.nativeapp

import android.graphics.Paint
import android.graphics.Typeface
import android.text.TextPaint

/**
 * Loads the platform's default typeface as the process starts, off the main
 * thread (#1363). The first text a view measures loads its font file and
 * shapes with it; on a cold start of PAM Native that happened on the main
 * thread between the window's `setSurface` and the first frame (a deferred
 * mount slice or the first traversal measured the first text), while the
 * platform app measured its text before the surface was ready. Measuring a
 * sample here, while the platform binds the application, leaves the font
 * loaded for the first traversal.
 */
internal object StartupFonts {
    const val THREAD_NAME = "pam-font-warm"

    /** Letters, digits and punctuation: the font tables a first screen shapes with. */
    const val SAMPLE = "The quick brown fox jumps over the lazy dog 0123456789 .,:;!?'\"()-+%&@"

    /** Starts the warm-up on a daemon thread and returns at once. */
    fun start(): Thread = Thread({ warm() }, THREAD_NAME).apply {
        isDaemon = true
        start()
    }

    /** Measures [SAMPLE] with the default typeface in its regular and bold styles. */
    fun warm(): Float = PamTrace.section(PamTrace.START_FONTS) {
        val paint = TextPaint(Paint.ANTI_ALIAS_FLAG).apply { textSize = 16f }
        var width = 0f
        for (typeface in listOf(Typeface.DEFAULT, Typeface.DEFAULT_BOLD)) {
            paint.typeface = typeface
            width += paint.measureText(SAMPLE)
        }
        width
    }
}
