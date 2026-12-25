package dev.pam.nativeapp

import android.graphics.Bitmap
import android.graphics.Color
import android.graphics.HardwareRenderer
import android.graphics.LinearGradient
import android.graphics.Outline
import android.graphics.Paint
import android.graphics.PixelFormat
import android.graphics.RenderNode
import android.graphics.Shader
import android.hardware.HardwareBuffer
import android.media.ImageReader
import android.os.Build
import android.os.Process
import androidx.annotation.RequiresApi

/**
 * Gets the render thread ready for the window's first frame while PHP boots
 * (board #1198).
 *
 * The render thread creates its EGL context on the first surface it is given:
 * the window's, in the traversal that follows the Activity's resume. Until
 * that ends (100-300 ms on the CI emulator), every synchronous call to the
 * render thread blocks the UI thread; the platform makes one right after
 * that traversal (`ViewRootImpl` loads the renderer's system properties), so
 * PHP's first batch, decoded meanwhile, waited for the context before it
 * could mount. The first draw then compiles the shaders of what it draws.
 *
 * [start] draws one offscreen frame on a short-lived thread with the public
 * [HardwareRenderer]: the context is created there, beside the Activity's
 * creation and PHP's boot, and the frame compiles the programs of the
 * primitives a first screen is made of (fills, rounded rectangles, text, a
 * bitmap, a gradient, an elevation shadow, a rounded clip). The context and
 * the compiled programs belong to the render thread, which the window
 * reuses. API 29+ (the public renderer); a no-op below.
 */
internal object PamRenderWarmup {
    private const val SIZE = 64

    @Volatile
    private var started = false

    fun start() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.Q || started) return
        started = true
        Thread({
            runCatching { Process.setThreadPriority(Process.THREAD_PRIORITY_DISPLAY) }
            runCatching { PamTrace.section(PamTrace.RENDER_WARMUP) { draw() } }
        }, "pam-render-warmup").start()
    }

    @RequiresApi(Build.VERSION_CODES.Q)
    private fun draw() {
        val reader = ImageReader.newInstance(
            SIZE,
            SIZE,
            PixelFormat.RGBA_8888,
            1,
            HardwareBuffer.USAGE_GPU_COLOR_OUTPUT or HardwareBuffer.USAGE_GPU_SAMPLED_IMAGE,
        )
        val renderer = HardwareRenderer()
        try {
            val root = RenderNode("pam-warmup").apply { setPosition(0, 0, SIZE, SIZE) }
            val card = RenderNode("pam-warmup-card").apply {
                setPosition(8, 8, SIZE - 8, SIZE - 8)
                setElevation(4f)
                setOutline(Outline().apply { setRoundRect(0, 0, SIZE - 16, SIZE - 16, 6f) })
                setClipToOutline(true)
            }
            card.beginRecording().apply {
                drawColor(Color.WHITE)
                drawText("Aa", 4f, 20f, Paint(Paint.ANTI_ALIAS_FLAG).apply { textSize = 14f })
            }
            card.endRecording()
            val bitmap = Bitmap.createBitmap(4, 4, Bitmap.Config.ARGB_8888).apply { eraseColor(Color.GRAY) }
            root.beginRecording().apply {
                drawColor(Color.LTGRAY)
                val paint = Paint(Paint.ANTI_ALIAS_FLAG)
                drawRect(0f, 0f, 16f, 16f, paint)
                drawRoundRect(2f, 2f, 30f, 30f, 6f, 6f, paint)
                paint.style = Paint.Style.STROKE
                paint.strokeWidth = 2f
                drawRoundRect(4f, 4f, 28f, 28f, 6f, 6f, paint)
                drawCircle(48f, 16f, 8f, paint)
                paint.style = Paint.Style.FILL
                paint.shader = LinearGradient(0f, 0f, 0f, SIZE.toFloat(), Color.BLUE, Color.RED, Shader.TileMode.CLAMP)
                drawRect(32f, 32f, 64f, 64f, paint)
                drawBitmap(bitmap, null, android.graphics.Rect(0, 32, 32, 64), Paint(Paint.FILTER_BITMAP_FLAG))
                drawText("Aa", 4f, 60f, Paint(Paint.ANTI_ALIAS_FLAG).apply { textSize = 16f })
                drawRenderNode(card)
            }
            root.endRecording()
            renderer.setContentRoot(root)
            renderer.setSurface(reader.surface)
            renderer.createRenderRequest().setWaitForPresent(true).syncAndDraw()
        } finally {
            renderer.destroy()
            reader.close()
        }
    }
}
