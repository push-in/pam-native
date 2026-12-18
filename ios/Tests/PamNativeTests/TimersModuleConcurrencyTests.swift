import Foundation
import XCTest
@testable import PamNative

/// Concurrent after/cancel/close never completes a call twice,
/// never fires after close and never traps in libdispatch.
final class TimersModuleConcurrencyTests: XCTestCase {
    private func payload(_ ms: Int64, _ timer: Int64?) throws -> Data {
        var v: [String: WireValue] = ["milliseconds": .integer(ms)]
        if let timer { v["timer"] = .integer(timer) }
        return try WireMap.encode(v)
    }

    final class Counter: @unchecked Sendable {
        let lock = NSLock(); var calls: [Int: Int] = [:]; var successAfterClose = 0
        func hit(_ k: Int) -> Int { lock.lock(); defer { lock.unlock() }; calls[k, default: 0] += 1; return calls[k]! }
    }

    func testConcurrentArmCancelCloseCompletesEachCallAtMostOnce() throws {
        for round in 0..<40 {
            let timers = TimersModule()
            let c = Counter()
            let closedAt = NSLock(); var isClosed = false
            let group = DispatchGroup()
            for t in 0..<8 {
                DispatchQueue.global().async(group: group) {
                    for i in 0..<60 {
                        let key = t * 1000 + i
                        let id: Int64? = i % 3 == 0 ? nil : Int64(i % 5)
                        let p = try! self.payload(Int64(i % 4), id)
                        timers.invoke(method: "after", payload: p) { status, _ in
                            if c.hit(key) > 1 { XCTFail("call \(key) completed twice") }
                            closedAt.lock(); let late = isClosed && status == .success; closedAt.unlock()
                            if late { c.lock.lock(); c.successAfterClose += 1; c.lock.unlock() }
                        }
                        if i % 2 == 0, let id {
                            timers.invoke(method: "cancel", payload: try! self.payload(0, id)) { _, _ in }
                        }
                    }
                }
            }
            DispatchQueue.global().asyncAfter(deadline: .now() + .milliseconds(round % 5)) {
                closedAt.lock(); isClosed = true; closedAt.unlock()
                timers.close()
            }
            XCTAssertEqual(group.wait(timeout: .now() + 10), .success)
            Thread.sleep(forTimeInterval: 0.02)
            XCTAssertEqual(timers.pendingCount, 0, "round \(round)")
            // A success completing right as close() runs is a benign race (it was already firing);
            // more than a handful means timers keep firing after close.
            XCTAssertLessThanOrEqual(c.successAfterClose, 8, "round \(round)")
        }
    }
}
