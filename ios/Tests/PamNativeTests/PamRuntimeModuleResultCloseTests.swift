import Foundation
import PamNativeTestRuntimeShims
import UIKit
import XCTest
@testable import PamNative

/// Module results complete off the main thread (timers, HTTP). `close()` must
/// never free the native state while such a result is inside the bridge
/// (board #797, use-after-free found by the security review of pam-native#360).
final class PamRuntimeModuleResultCloseTests: XCTestCase {
    /// Time a result spends inside the fake bridge: long enough that an unsafe
    /// `close()` would certainly stop the handle in the middle of it.
    private let dispatchDelayMicros: UInt32 = 100_000

    override func tearDown() {
        pam_native_test_runtime_harness_disable()
        super.tearDown()
    }

    private func startedRuntime(file: StaticString = #filePath, line: UInt = #line) -> PamRuntime {
        pam_native_test_runtime_harness_enable(dispatchDelayMicros)
        let host = UIView(frame: CGRect(x: 0, y: 0, width: 390, height: 844))
        let runtime = PamRuntime(hostView: host, reportError: { message in
            XCTFail("unexpected runtime error: \(message)", file: file, line: line)
        })
        let entry = FileManager.default.temporaryDirectory.appendingPathComponent("pam-797-entry.php").path
        runtime.start(entry: entry, widthDp: 390, heightDp: 844, textScale: 1, darkAppearance: false)
        return runtime
    }

    private func timerPayload(milliseconds: Int64, timer: Int64) throws -> Data {
        try WireMap.encode(["milliseconds": .integer(milliseconds), "timer": .integer(timer)])
    }

    private func callTimer(requestId: Int64, milliseconds: Int64) throws -> Bool {
        let payload = try timerPayload(milliseconds: milliseconds, timer: requestId)
        return payload.withUnsafeBytes { bytes in
            pam_native_test_runtime_call(
                requestId,
                "timers",
                "after",
                bytes.bindMemory(to: UInt8.self).baseAddress,
                bytes.count
            )
        }
    }

    private func waitUntil(_ condition: () -> Bool, timeout: TimeInterval = 5) -> Bool {
        let deadline = Date().addingTimeInterval(timeout)
        while !condition() {
            if Date() >= deadline { return false }
            usleep(1_000)
        }
        return true
    }

    func testCloseWaitsForATimerResultThatIsInsideTheBridge() throws {
        let runtime = startedRuntime()
        XCTAssertTrue(try callTimer(requestId: 1, milliseconds: 0), "runtime did not start on the fake bridge")

        // The timer fires on its own queue; wait until its result is inside
        // the bridge, then close from the main thread as a reload would.
        XCTAssertTrue(waitUntil { pam_native_test_runtime_harness_stats().dispatch_entered == 1 })
        runtime.close()

        let stats = pam_native_test_runtime_harness_stats()
        XCTAssertEqual(stats.stopped, 1)
        XCTAssertEqual(stats.after_stop, 0, "the native state was stopped while a module result was using it")
        XCTAssertEqual(stats.delivered, 1)
    }

    /// An app module that completes whenever the test says so, like HTTP or a
    /// plugin finishing on its own queue after the runtime is gone.
    private final class HeldModule: NativeModule, @unchecked Sendable {
        private let lock = NSLock()
        private var held: ModuleCompletion?

        func invoke(method: String, payload: Data, completion: @escaping ModuleCompletion) {
            lock.lock()
            held = completion
            lock.unlock()
        }

        func complete() -> Bool {
            lock.lock()
            let completion = held
            held = nil
            lock.unlock()
            completion?(.success, Data())
            return completion != nil
        }
    }

    func testResultsCompletedAfterCloseNeverReachTheBridge() throws {
        pam_native_test_runtime_harness_enable(dispatchDelayMicros)
        let held = HeldModule()
        let host = UIView(frame: CGRect(x: 0, y: 0, width: 390, height: 844))
        let runtime = PamRuntime(hostView: host, nativeModules: ["held": held], reportError: { message in
            XCTFail("unexpected runtime error: \(message)")
        })
        runtime.start(entry: "/tmp/pam-797-entry.php", widthDp: 390, heightDp: 844, textScale: 1, darkAppearance: false)
        XCTAssertTrue(pam_native_test_runtime_call(1, "held", "wait", nil, 0))

        runtime.close()
        let completed = DispatchSemaphore(value: 0)
        var didComplete = false
        DispatchQueue.global(qos: .userInteractive).async {
            didComplete = held.complete()
            completed.signal()
        }
        XCTAssertEqual(completed.wait(timeout: .now() + 5), .success)
        XCTAssertTrue(didComplete)

        let stats = pam_native_test_runtime_harness_stats()
        XCTAssertEqual(stats.stopped, 1)
        XCTAssertEqual(stats.after_stop, 0, "a result completed after close reached the bridge")
        XCTAssertEqual(stats.dispatch_entered, 0)
    }

    func testRepeatedCloseWithTimersInFlightNeverTouchesAStoppedHandle() throws {
        pam_native_test_runtime_harness_enable(200)
        for round in 0..<40 {
            let host = UIView(frame: CGRect(x: 0, y: 0, width: 390, height: 844))
            let runtime = PamRuntime(hostView: host, reportError: { _ in })
            runtime.start(entry: "/tmp/pam-797-entry.php", widthDp: 390, heightDp: 844, textScale: 1, darkAppearance: false)
            for request in 1...8 {
                XCTAssertTrue(try callTimer(requestId: Int64(round * 8 + request), milliseconds: Int64(request % 2)))
            }
            usleep(UInt32(round % 4) * 250)
            runtime.close()
        }
        // Timers cancelled by close() never complete; the rest must have hit a
        // live handle.
        XCTAssertEqual(pam_native_test_runtime_harness_stats().after_stop, 0)
        XCTAssertEqual(pam_native_test_runtime_harness_stats().stopped, 40)
    }
}
