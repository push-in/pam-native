package dev.pam.nativeapp.render

import android.view.View
import dev.pam.nativeapp.modules.decodeBase64

/**
 * `scrollDriven` (extension property 1043): worklet tracks whose input is the
 * scroll offset (dp) of the `Scroll` or list whose `nativeRef` is [source].
 * Wire value: `<source>|<x or y>`, then one `<target>|<base64 PNW1>` line per
 * track (at most one per target).
 */
internal class PamScrollDriverSpec(
    val source: String,
    val vertical: Boolean,
    val tracks: List<Pair<PamWorkletTarget, PamWorkletProgram>>,
) {
    companion object {
        private val REF = Regex("[A-Za-z0-9_.:-]{1,64}")
        private const val MAX_TEXT = 16 * 1024

        /** [decode] is the API-level-aware Base64 decoder; JVM tests pass java.util's. */
        fun parse(text: String, decode: (String) -> ByteArray = ::decodeBase64): PamScrollDriverSpec? {
            if (text.length > MAX_TEXT) return null
            val lines = text.split('\n')
            if (lines.size !in 2..1 + PamWorkletTarget.entries.size) return null
            val head = lines[0].split('|')
            if (head.size != 2 || !REF.matches(head[0])) return null
            val vertical = when (head[1]) {
                "y" -> true
                "x" -> false
                else -> return null
            }
            val tracks = ArrayList<Pair<PamWorkletTarget, PamWorkletProgram>>(lines.size - 1)
            for (line in lines.subList(1, lines.size)) {
                val parts = line.split('|')
                if (parts.size != 2) return null
                val target = parts[0].toIntOrNull()?.let(PamWorkletTarget::from) ?: return null
                if (tracks.any { it.first == target }) return null
                val bytes = try {
                    decode(parts[1])
                } catch (_: IllegalArgumentException) {
                    return null
                }
                tracks += target to (PamWorkletProgram.decode(bytes) ?: return null)
            }
            return PamScrollDriverSpec(head[0], vertical, tracks)
        }
    }
}

/**
 * Writes a worklet value to [view]: opacity 0..1, translation in dp (sub-pixel,
 * so a slow scroll moves the target smoothly), a scale factor or degrees,
 * bounded like the time-driven worklet animator.
 */
internal fun PamWorkletTarget.write(view: View, value: Double) {
    when (this) {
        PamWorkletTarget.OPACITY -> view.alpha = value.toFloat().coerceIn(0f, 1f)
        PamWorkletTarget.TRANSLATION_X ->
            view.translationX = (value.coerceIn(-1_000_000.0, 1_000_000.0) * view.resources.displayMetrics.density).toFloat()
        PamWorkletTarget.TRANSLATION_Y ->
            view.translationY = (value.coerceIn(-1_000_000.0, 1_000_000.0) * view.resources.displayMetrics.density).toFloat()
        PamWorkletTarget.SCALE -> {
            val scale = value.toFloat().coerceIn(-100f, 100f)
            view.scaleX = scale
            view.scaleY = scale
        }
        PamWorkletTarget.ROTATION_DEGREES -> view.rotation = value.toFloat().coerceIn(-36_000f, 36_000f)
    }
}

private fun PamWorkletTarget.read(view: View): FloatArray = when (this) {
    PamWorkletTarget.OPACITY -> floatArrayOf(view.alpha)
    PamWorkletTarget.TRANSLATION_X -> floatArrayOf(view.translationX)
    PamWorkletTarget.TRANSLATION_Y -> floatArrayOf(view.translationY)
    PamWorkletTarget.SCALE -> floatArrayOf(view.scaleX, view.scaleY)
    PamWorkletTarget.ROTATION_DEGREES -> floatArrayOf(view.rotation)
}

private fun PamWorkletTarget.restore(view: View, saved: FloatArray) {
    when (this) {
        PamWorkletTarget.OPACITY -> view.alpha = saved[0]
        PamWorkletTarget.TRANSLATION_X -> view.translationX = saved[0]
        PamWorkletTarget.TRANSLATION_Y -> view.translationY = saved[0]
        PamWorkletTarget.SCALE -> {
            view.scaleX = saved[0]
            view.scaleY = saved[1]
        }
        PamWorkletTarget.ROTATION_DEGREES -> view.rotation = saved[0]
    }
}

/** A view driven by a scroll source; restores the driven properties on [close]. */
internal class PamScrollDriverBinding(val view: View, val spec: PamScrollDriverSpec) : AutoCloseable {
    private val bases = spec.tracks.map { (target) -> target to target.read(view) }

    /** The scroll view the tracks follow, or null while no view has the source ref. */
    var source: View? = null

    /** Evaluates every track at the source offset [x], [y] (dp) and writes the results. */
    fun apply(x: Float, y: Float) {
        val input = (if (spec.vertical) y else x).toDouble()
        for ((target, program) in spec.tracks) {
            target.write(view, program.evaluate(input) ?: continue)
        }
    }

    override fun close() {
        source = null
        for ((target, saved) in bases) target.restore(view, saved)
    }
}

/**
 * Every `scrollDriven` view of a renderer. A source publishes its offset on
 * each scroll step; only the bindings that resolved to that source run, on
 * the UI thread, with no message to PHP.
 */
internal class PamScrollDrivers {
    private val bindings = LinkedHashMap<Long, PamScrollDriverBinding>()

    fun bind(id: Long, binding: PamScrollDriverBinding, sources: () -> Sequence<View>) {
        bindings.remove(id)?.close()
        bindings[id] = binding
        resolve(binding, sources())
    }

    fun unbind(id: Long) {
        bindings.remove(id)?.close()
    }

    /** A source appeared, moved or changed its ref: every binding picks its nearest source again. */
    fun sourcesChanged(sources: () -> Sequence<View>) {
        if (bindings.isEmpty()) return
        val candidates = sources().toList()
        for (binding in bindings.values) resolve(binding, candidates.asSequence())
    }

    /**
     * [source] scrolled to [x], [y] (dp). A binding still without a source
     * (its views were not in one tree yet when it resolved) and naming this
     * source's ref resolves first.
     */
    fun publish(source: View, x: Float, y: Float, sources: () -> Sequence<View>) {
        if (bindings.isEmpty()) return
        val ref = sourceRef(source)
        for (binding in bindings.values) {
            if (binding.source == null && binding.spec.source == ref) resolve(binding, sources())
            if (binding.source === source) binding.apply(x, y)
        }
    }

    fun clear() {
        for (binding in bindings.values) binding.close()
        bindings.clear()
    }

    private fun resolve(binding: PamScrollDriverBinding, sources: Sequence<View>) {
        val ref = binding.spec.source
        val source = nearest(binding.view, sources.filter { sourceRef(it) == ref })
        binding.source = source
        val offset = source?.let(::offsetOf) ?: ZERO
        binding.apply(offset[0], offset[1])
    }

    companion object {
        private val ZERO = floatArrayOf(0f, 0f)

        fun sourceRef(view: View): String? =
            if (view is PamScrollContainer || view is PamRecyclerList) {
                view.getTag(dev.pam.nativeapp.R.id.pam_native_ref) as? String
            } else {
                null
            }

        /** The source's current offset in dp. */
        fun offsetOf(view: View): FloatArray = when (view) {
            is PamScrollContainer -> view.offsetDp()
            is PamRecyclerList -> view.offsetDp()
            else -> ZERO
        }

        /**
         * The candidate closest to [view] in the view tree (fewest steps up to
         * a common ancestor): with the same screen pushed twice, each header
         * follows the list of its own screen. A candidate in another tree (a
         * header in a modal window) is used when none shares one.
         */
        fun nearest(view: View, candidates: Sequence<View>): View? {
            var best: View? = null
            var bestDepth = Int.MAX_VALUE
            var unrelated: View? = null
            for (candidate in candidates) {
                val depth = stepsToCommonAncestor(view, candidate)
                if (depth == null) {
                    if (unrelated == null || (!unrelated.isAttachedToWindow && candidate.isAttachedToWindow)) {
                        unrelated = candidate
                    }
                } else if (depth < bestDepth) {
                    best = candidate
                    bestDepth = depth
                }
            }
            return best ?: unrelated
        }

        private fun stepsToCommonAncestor(view: View, other: View): Int? {
            val ancestors = HashSet<View>()
            var node: View? = other
            while (node != null) {
                ancestors += node
                node = node.parent as? View
            }
            var steps = 0
            node = view
            while (node != null) {
                if (node in ancestors) return steps
                steps++
                node = node.parent as? View
            }
            return null
        }
    }
}
