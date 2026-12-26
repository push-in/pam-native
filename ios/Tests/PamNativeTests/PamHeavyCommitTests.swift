@testable import PamNative
import XCTest

/// Parity with Android `HeavyCommitTest` (board #1290).
final class PamHeavyCommitTests: XCTestCase {
    private func heavy(_ batches: [Mutation]...) -> Bool {
        isHeavyCommit(batches, threshold: 32) { $0 }
    }

    private func frame(width: Float) -> Frame {
        Frame(x: 0, y: 0, width: width, height: 1)
    }

    /// One tick of the PHP state stream of the benchmark: a text, a bar and its layout.
    private func streamTick(_ tick: Int) -> [Mutation] {
        [
            .update(id: 10, key: PamConstants.text, value: .text("tick \(tick)")),
            .update(id: 11, key: 5, value: .decimal(Double(tick))),
            .update(id: 11, key: 10, value: .integer(Int64(tick))),
            .layout(id: 11, frame: frame(width: Float(tick))),
            .layout(id: 10, frame: frame(width: 100)),
        ]
    }

    func testSmallBatchesOfAStreamPiledUpInOneFrameAreNotHeavy() {
        // 7 ticks of 5 mutations: 35 counted one by one, 5 distinct targets.
        XCTAssertFalse(isHeavyCommit((0..<7).map(streamTick), threshold: 32) { $0 })
        XCTAssertFalse(isHeavyCommit((0..<100).map(streamTick), threshold: 32) { $0 })
    }

    func testManyDifferentPropertiesAreHeavyInOneBatchOrSpreadOverMany() {
        let texts: [Mutation] = (0..<40).map {
            .update(id: 100 + Int64($0), key: PamConstants.text, value: .text("changed"))
        }
        XCTAssertTrue(heavy(texts))
        XCTAssertTrue(heavy(Array(texts[0..<20]), Array(texts[20..<40])))
        XCTAssertFalse(heavy(Array(texts[0..<31])))
        XCTAssertTrue(heavy(Array(texts[0..<32])))
    }

    func testTheSamePropertyOnDifferentNodesOrDifferentPropertiesOnOneNodeCountApart() {
        let nodes: [Mutation] = (0..<16).map {
            .update(id: 200 + Int64($0), key: PamConstants.text, value: .text("a"))
        }
        let keys: [Mutation] = (1...16).map { .update(id: 300, key: $0, value: nil) }
        XCTAssertFalse(heavy(nodes, nodes, nodes))
        XCTAssertTrue(heavy(nodes, keys))
    }

    func testStructuralMutationsAlwaysCount() {
        let removes = [Mutation](repeating: .remove(400), count: 16)
        let moves: [Mutation] = (0..<16).map { .move(id: 401, parent: 1, index: $0) }
        XCTAssertTrue(heavy(removes, moves))
        XCTAssertFalse(heavy(Array(removes[0..<15]), moves))
        XCTAssertTrue(heavy([Mutation](repeating: .setRoot(1), count: 32)))
    }

    func testRepeatedLayoutsOfOneNodeCountOnce() {
        let layouts: [Mutation] = (0..<40).map { .layout(id: 500, frame: frame(width: Float($0))) }
        XCTAssertFalse(heavy(layouts))
        XCTAssertTrue(heavy((0..<32).map { .layout(id: 600 + Int64($0), frame: frame(width: 1)) }))
    }

    func testBelowTheThresholdNothingIsInspected() {
        var reads = 0
        let batches = [[Mutation]](repeating: [Mutation](repeating: .remove(1), count: 10), count: 3)
        XCTAssertFalse(isHeavyCommit(batches, threshold: 32) { reads += 1; return $0 })
        // One pass for the raw count only.
        XCTAssertEqual(reads, batches.count)
    }
}
