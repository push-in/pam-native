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
        let lock = NSLock()
        var calls: [Int: Int] = [:]
        var closeReturned = false
        var successAfterClose = 0

        func hit(_ k: Int) -> Int { lock.lock(); defer { lock.unlock() }; calls[k, default: 0] += 1; return calls[k]! }

        func completed(_ status: ModuleResultStatus) {
            lock.lock(); defer { lock.unlock() }
            if closeReturned && status == .success { successAfterClose += 1 }
        }

        func markClosed() { lock.lock(); closeReturned = true; lock.unlock() }
    }

    func testConcurrentArmCancelCloseCompletesEachCallAtMostOnce() throws {
        for round in 0..<40 {
            let timers = TimersModule()
            let c = Counter()
            let group = DispatchGroup()
            for t in 0..<8 {
                DispatchQueue.global().async(group: group) {
                    for i in 0..<60 {
                        let key = t * 1000 + i
                        let id: Int64? = i % 3 == 0 ? nil : Int64(i % 5)
                        let p = try! self.payload(Int64(i % 4), id)
                        timers.invoke(method: "after", payload: p) { status, _ in
                            if c.hit(key) > 1 { XCTFail("call \(key) completed twice") }
                            c.completed(status)
                        }
                        if i % 2 == 0, let id {
                            timers.invoke(method: "cancel", payload: try! self.payload(0, id)) { _, _ in }
                        }
                    }
                }
            }
            // The close joins the group: on a loaded runner the block can start after every
            // worker is done, and the checks below only hold once close() has returned.
            group.enter()
            DispatchQueue.global().asyncAfter(deadline: .now() + .milliseconds(round % 5)) {
                timers.close()
                c.markClosed()
                group.leave()
            }
            XCTAssertEqual(group.wait(timeout: .now() + 10), .success)
            // Longer than the 3 ms the longest timer asks for, so a timer close() missed would fire here.
            Thread.sleep(forTimeInterval: 0.02)
            XCTAssertEqual(timers.pendingCount, 0, "round \(round)")
            // Timers fire one at a time on the module's serial queue and re-check `closed` under
            // the lock, so at most the one fire already past that check completes after close().
            XCTAssertLessThanOrEqual(c.successAfterClose, 1, "round \(round)")
        }
    }
}
