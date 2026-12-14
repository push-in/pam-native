package dev.pam.bench.views

import android.app.Activity
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.os.Bundle
import android.util.TypedValue
import android.widget.Button
import android.widget.LinearLayout
import android.widget.TextView

/** The PAM Native `pam init --template native` screen, written with framework Views. */
class MainActivity : Activity() {
    private var count = 0

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val density = resources.displayMetrics.density
        fun dp(value: Int) = (value * density).toInt()
        val title = TextView(this).apply {
            text = "Hello from persistent PHP"
            setTextColor(0xFFF8FAFC.toInt())
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 28f)
            typeface = Typeface.create(Typeface.DEFAULT, 700, false)
        }
        val button = Button(this).apply {
            text = "Native taps: 0"
            isAllCaps = false
            setTextColor(0xFF052E16.toInt())
            minHeight = dp(48)
            setPadding(dp(16), 0, dp(16), 0)
            background = GradientDrawable().apply {
                setColor(0xFF4ADE80.toInt())
                cornerRadius = dp(12).toFloat()
            }
            setOnClickListener { text = "Native taps: ${++count}" }
        }
        val column = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(dp(24), dp(24), dp(24), dp(24))
            setBackgroundColor(0xFF0F172A.toInt())
            fitsSystemWindows = true
            addView(title)
            addView(button, LinearLayout.LayoutParams(-1, -2).apply { topMargin = dp(16) })
        }
        setContentView(column)
    }
}
