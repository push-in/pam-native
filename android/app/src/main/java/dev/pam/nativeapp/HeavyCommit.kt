package dev.pam.nativeapp

import dev.pam.nativeapp.protocol.Mutation
import dev.pam.nativeapp.protocol.PropKey

/**
 * Whether committing [batches] together is heavy enough to leave the frame
 * that drains them (see `PamRuntime.deferCommitPastFrame`): at least
 * [threshold] mutations of real UI-thread work.
 *
 * Every structural mutation (create, remove, move, root) counts. An update
 * counts once per node and property, and a layout once per node, across all
 * the batches: the commit applies them in order and only the last value
 * stays on screen. A PHP state stream that changes the same few properties
 * every 8 ms piles up several small batches while one long frame runs (7
 * batches of 5 updates on the CI emulator); counted one by one they passed
 * the threshold, the frame after them drew without the new state, and about
 * 3% of the stream's frames showed none (board #1290). Forty different texts
 * still count forty.
 */
internal fun <T> isHeavyCommit(
    batches: Collection<T>,
    threshold: Int,
    mutationsOf: (T) -> List<Mutation>,
): Boolean {
    var total = 0
    for (batch in batches) total += mutationsOf(batch).size
    // Repeats only lower the weight: below the raw count, nothing to dedupe
    // (and the common case allocates nothing).
    if (total < threshold) return false
    val updates = HashSet<UpdateTarget>()
    val layouts = HashSet<Long>()
    var weight = 0
    for (batch in batches) {
        for (mutation in mutationsOf(batch)) {
            val counts = when (mutation) {
                is Mutation.Update -> updates.add(UpdateTarget(mutation.id, mutation.key))
                is Mutation.Layout -> layouts.add(mutation.id)
                else -> true
            }
            if (counts && ++weight >= threshold) return true
        }
    }
    return false
}

private data class UpdateTarget(val id: Long, val key: PropKey)
