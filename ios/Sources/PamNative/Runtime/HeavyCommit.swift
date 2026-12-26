import Foundation

/// Whether committing `batches` together is heavy enough to leave the frame
/// that drains them (see `PamRuntime.deferHeavyCommitPastFrame`): at least
/// `threshold` mutations of real main-thread work. Parity with Android
/// `isHeavyCommit` (`HeavyCommit.kt`).
///
/// Every structural mutation (create, remove, move, root) counts. An update
/// counts once per node and property, and a layout once per node, across all
/// the batches: the commit applies them in order and only the last value
/// stays on screen. A PHP state stream that changes the same few properties
/// every 8 ms piles up several small batches while one long frame runs;
/// counted one by one they passed the threshold, the frame after them drew
/// without the new state, and about 3% of the stream's frames showed none on
/// the Android CI emulator (board #1290). Forty different texts still count
/// forty.
func isHeavyCommit<Batches: Collection>(
    _ batches: Batches,
    threshold: Int,
    mutationsOf: (Batches.Element) -> [Mutation],
) -> Bool {
    var total = 0
    for batch in batches { total += mutationsOf(batch).count }
    // Repeats only lower the weight: below the raw count, nothing to dedupe
    // (and the common case allocates nothing).
    if total < threshold { return false }
    var updates = Set<HeavyCommitUpdateTarget>()
    var layouts = Set<Int64>()
    var weight = 0
    for batch in batches {
        for mutation in mutationsOf(batch) {
            let counts: Bool
            switch mutation {
            case let .update(id, key, _):
                counts = updates.insert(HeavyCommitUpdateTarget(id: id, key: key)).inserted
            case let .layout(id, _):
                counts = layouts.insert(id).inserted
            case .create, .remove, .move, .setRoot:
                counts = true
            }
            if counts {
                weight += 1
                if weight >= threshold { return true }
            }
        }
    }
    return false
}

private struct HeavyCommitUpdateTarget: Hashable {
    let id: Int64
    let key: Int
}
