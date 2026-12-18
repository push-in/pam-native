import Foundation
import XCTest
@testable import PamNative

/// Timers fire off the main queue, cancel for real and stop on close (board #797).
final class TimersModuleTests: XCTestCase {
    private func payload(milliseconds: Int64? = nil, timer: Int64? = nil) throws -> Data {
        var values: [String: WireValue] = [:]
        if let milliseconds { values["milliseconds"] = .integer(milliseconds) }
        if let timer { values["timer"] = .integer(timer) }
        return try WireMap.encode(values)
    }

    private final class Outcome: @unchecked Sendable {
        private let lock = NSLock()
        private var statuses: [ModuleResultStatus] = []
        private(set) var firedOnMain = false

        func record(_ status: ModuleResultStatus) {
            lock.lock()
            statuses.append(status)
            if status == .success { firedOnMain = Thread.isMainThread }
            lock.unlock()
        }

        var all: [ModuleResultStatus] {
            lock.lock()
            defer { lock.unlock() }
            return statuses
        }
    }

    func testTimerFiresWhileTheMainThreadIsBlocked() throws {
        let timers = TimersModule()
        defer { timers.close() }
        let outcome = Outcome()
        let fired = expectation(description: "8 ms timer")
        let started = DispatchTime.now()
        var firedAfter: UInt64 = 0
        timers.invoke(method: "after", payload: try payload(milliseconds: 8, timer: 1)) { status, _ in
            firedAfter = DispatchTime.now().uptimeNanoseconds - started.uptimeNanoseconds
            outcome.record(status)
            fired.fulfill()
        }
        // A long frame: the main thread is busy for 300 ms right after arming.
        Thread.sleep(forTimeInterval: 0.3)
        let doneWhileBlocked = outcome.all == [.success]
        wait(for: [fired], timeout: 2)

        XCTAssertTrue(doneWhileBlocked, "the timer waited for the main thread")
        XCTAssertFalse(outcome.firedOnMain)
        XCTAssertLessThan(firedAfter, 200_000_000, "fired after \(firedAfter / 1_000_000) ms")
        XCTAssertEqual(timers.pendingCount, 0)
    }

    func testCancelStopsThePendingTimer() throws {
        let timers = TimersModule()
        defer { timers.close() }
        let outcome = Outcome()
        timers.invoke(method: "after", payload: try payload(milliseconds: 100, timer: 7)) { status, _ in
            outcome.record(status)
        }
        XCTAssertEqual(timers.pendingCount, 1)

        var cancelStatus: ModuleResultStatus?
        timers.invoke(method: "cancel", payload: try payload(timer: 7)) { status, _ in cancelStatus = status }

        XCTAssertEqual(cancelStatus, .success)
        XCTAssertEqual(timers.pendingCount, 0)
        Thread.sleep(forTimeInterval: 0.3)
        XCTAssertEqual(outcome.all, [.failure], "a cancelled timer must not fire")
    }

    func testRearmingAnIdReplacesTheEarlierTimer() throws {
        let timers = TimersModule()
        defer { timers.close() }
        let first = Outcome()
        let second = Outcome()
        timers.invoke(method: "after", payload: try payload(milliseconds: 100, timer: 3)) { status, _ in first.record(status) }
        timers.invoke(method: "after", payload: try payload(milliseconds: 10, timer: 3)) { status, _ in second.record(status) }

        Thread.sleep(forTimeInterval: 0.3)
        XCTAssertEqual(second.all, [.success])
        XCTAssertEqual(first.all, [], "the replaced timer fired")
        XCTAssertEqual(timers.pendingCount, 0)
    }

    func testCloseCancelsPendingTimersAndRejectsNewOnes() throws {
        let timers = TimersModule()
        let outcome = Outcome()
        timers.invoke(method: "after", payload: try payload(milliseconds: 50, timer: 9)) { status, _ in
            outcome.record(status)
        }
        timers.invoke(method: "after", payload: try payload(milliseconds: 50)) { status, _ in
            outcome.record(status)
        }
        XCTAssertEqual(timers.pendingCount, 2)

        timers.close()

        XCTAssertEqual(timers.pendingCount, 0)
        Thread.sleep(forTimeInterval: 0.2)
        XCTAssertEqual(outcome.all, [], "a timer fired after close")
        var afterClose: ModuleResultStatus?
        timers.invoke(method: "after", payload: try payload(milliseconds: 1)) { status, _ in afterClose = status }
        XCTAssertEqual(afterClose, .failure)
    }

    func testRegistryCloseStopsTimers() throws {
        let registry = NativeModuleRegistry()
        let outcome = Outcome()
        registry.invoke(module: "timers", method: "after", payload: try payload(milliseconds: 50, timer: 2)) { status, _ in
            outcome.record(status)
        }
        registry.close()
        Thread.sleep(forTimeInterval: 0.2)
        XCTAssertEqual(outcome.all, [])
    }

    func testUnknownMethodAndMissingIdFail() throws {
        let timers = TimersModule()
        defer { timers.close() }
        var unknown: ModuleResultStatus?
        var missing: ModuleResultStatus?
        timers.invoke(method: "sleep", payload: Data()) { status, _ in unknown = status }
        timers.invoke(method: "cancel", payload: try payload()) { status, _ in missing = status }
        XCTAssertEqual(unknown, .failure)
        XCTAssertEqual(missing, .failure)
    }
}
