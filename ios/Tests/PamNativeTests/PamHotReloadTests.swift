import Darwin
import XCTest
@testable import PamNative

final class PamHotReloadTests: XCTestCase {
    func testRetryBacksOffToThirtySecondsWhenTheDevServerStaysAway() {
        let delays = (1...12).map { PamHotReloadClient.backoffDelay(failures: $0) }

        XCTAssertEqual(delays[0], 0.3, accuracy: 0.001)
        XCTAssertEqual(delays[3], 2.0, accuracy: 0.001)
        XCTAssertEqual(delays[5], 2.0, accuracy: 0.001)
        XCTAssertEqual(delays[6], 4.0, accuracy: 0.001)
        XCTAssertEqual(delays[11], 30.0, accuracy: 0.001)
        XCTAssertEqual(PamHotReloadClient.backoffDelay(failures: 500), 30.0, accuracy: 0.001)
        XCTAssertEqual(zip(delays, delays.dropFirst()).filter { $0.0 > $0.1 }.count, 0)
    }

    func testMeasuresOneConfirmedVersionThroughItsFirstCommittedFrame() throws {
        let latency = PamHotReloadLatency()
        try latency.begin(confirmedAtNanos: 1_000, bundleBytes: 4_096)

        let timing = latency.complete(completedAtNanos: 3_500, failed: false)

        XCTAssertEqual(timing?.durationNanos, 2_500)
        XCTAssertEqual(timing?.bundleBytes, 4_096)
        XCTAssertEqual(timing?.failed, false)
        XCTAssertNil(latency.complete(completedAtNanos: 4_000, failed: false))
    }

    func testNewerVersionReplacesPendingMeasurementAndFailureCompletesIt() throws {
        let latency = PamHotReloadLatency()
        try latency.begin(confirmedAtNanos: 1_000, bundleBytes: 100)
        try latency.begin(confirmedAtNanos: 2_000, bundleBytes: 200)

        let timing = latency.complete(completedAtNanos: 2_500, failed: true)

        XCTAssertEqual(timing?.durationNanos, 500)
        XCTAssertEqual(timing?.bundleBytes, 200)
        XCTAssertEqual(timing?.failed, true)
    }

    func testRejectsInvalidMonotonicTimeAndNegativeTransfers() throws {
        let latency = PamHotReloadLatency()
        XCTAssertThrowsError(try latency.begin(confirmedAtNanos: 0, bundleBytes: 1))
        XCTAssertThrowsError(try latency.begin(confirmedAtNanos: 1, bundleBytes: -1))
        // Nothing downloaded and transfers beyond the former 16 MiB cap are valid.
        try latency.begin(confirmedAtNanos: 1, bundleBytes: 0)
        try latency.begin(confirmedAtNanos: 1, bundleBytes: 64 * 1024 * 1024)
        XCTAssertEqual(latency.complete(completedAtNanos: 2, failed: false)?.bundleBytes, 64 * 1024 * 1024)
    }

    func testStatisticsReportsNearestRankP95AndFailureRate() throws {
        let statistics = try PamHotReloadStatistics(capacity: 32, p95BudgetNanos: 19_000)
        for duration in 1...20 {
            try statistics.record(PamHotReloadTiming(
                durationNanos: Int64(duration * 1_000), bundleBytes: 100, failed: false
            ))
        }
        try statistics.record(PamHotReloadTiming(durationNanos: 50_000, bundleBytes: 100, failed: true))

        let snapshot = statistics.snapshot()
        XCTAssertEqual(snapshot.sampleCount, 21)
        XCTAssertEqual(snapshot.successfulCount, 20)
        XCTAssertEqual(snapshot.failureCount, 1)
        XCTAssertEqual(snapshot.p95DurationNanos, 19_000)
        XCTAssertEqual(snapshot.failureRateBasisPoints, 476)
        XCTAssertEqual(snapshot.p95WithinBudget, true)
    }

    func testStatisticsEvictsOldestAndDoesNotInventFailureLatency() throws {
        let statistics = try PamHotReloadStatistics(capacity: 2, p95BudgetNanos: 100)
        XCTAssertNil(statistics.snapshot().p95DurationNanos)
        try statistics.record(PamHotReloadTiming(durationNanos: 10, bundleBytes: 10, failed: true))
        XCTAssertNil(statistics.snapshot().p95DurationNanos)
        try statistics.record(PamHotReloadTiming(durationNanos: 90, bundleBytes: 10, failed: false))
        try statistics.record(PamHotReloadTiming(durationNanos: 101, bundleBytes: 10, failed: false))

        let snapshot = statistics.snapshot()
        XCTAssertEqual(snapshot.sampleCount, 2)
        XCTAssertEqual(snapshot.failureCount, 0)
        XCTAssertEqual(snapshot.p95DurationNanos, 101)
        XCTAssertEqual(snapshot.p95WithinBudget, false)
    }
}

final class PamHotReloadClientReportTests: XCTestCase {
    /// The client's sync queue sits in the parked `/status` long poll (up to
    /// 20 s on a real server); the `/reloaded` report must not wait for it.
    /// A real loopback server parks `/status`, as `ios:dev` serves it.
    ///
    /// The proof is the order of the client's own signals, not a clock: the
    /// report is handed to the session while the sync queue still waits for
    /// `/status`. With the regression it went out only after the long poll
    /// ended (here the 25 s request timeout: this server never answers). The
    /// server then receives that same report. A slow simulator network delays
    /// the signals and the delivery but cannot reorder them; the timeouts
    /// only stop a test that hangs.
    func testReloadReportIsSentWhileTheLongPollIsParked() throws {
        let destination = FileManager.default.temporaryDirectory
            .appendingPathComponent("pam-hot-reload-report-\(UUID().uuidString)", isDirectory: true)
        defer { try? FileManager.default.removeItem(at: destination) }
        let parked = expectation(description: "long poll parked")
        let handed = expectation(description: "report handed to the session")
        let delivered = expectation(description: "report reached the server")
        let lock = NSLock()
        var activity: [PamHotReloadClient.Activity] = []
        var reports: [String] = []
        let server = ParkedStatusServer { target in
            guard target.hasPrefix("/reloaded") else { return }
            lock.lock()
            reports.append(target)
            let first = reports.count == 1
            lock.unlock()
            if first { delivered.fulfill() }
        }
        let port = try server.start()
        defer { server.stop() }
        let client = PamHotReloadClient(
            baseURL: URL(string: "http://127.0.0.1:\(port)")!,
            destination: destination,
            initialEntryPath: nil,
            onReload: { _ in },
            onError: { _ in },
            onActivity: { event in
                lock.lock()
                activity.append(event)
                let first = activity.filter { $0 == event }.count == 1
                lock.unlock()
                guard first else { return }
                switch event {
                case .longPoll(true): parked.fulfill()
                case .report: handed.fulfill()
                case .longPoll(false), .reportAttempt: break
                }
            }
        )
        defer { client.close() }
        let started = DispatchTime.now().uptimeNanoseconds
        client.start()
        wait(for: [parked], timeout: 60)
        let parkedAt = DispatchTime.now().uptimeNanoseconds

        client.expectReport(version: "abc123", files: 1, bytes: 42)
        client.reportReloaded(durationNanos: 7_000_000, failed: false)
        wait(for: [handed], timeout: 60)
        let handedAt = DispatchTime.now().uptimeNanoseconds
        lock.lock()
        let order = activity
        lock.unlock()
        guard let index = order.firstIndex(where: { if case .report = $0 { return true } else { return false } }),
              case let .report(url) = order[index] else {
            return XCTFail("no /reloaded report: \(order)")
        }
        let poll = order[..<index].last(where: { $0 == .longPoll(true) || $0 == .longPoll(false) })
        XCTAssertEqual(poll, .longPoll(true), "the report waited for the /status long poll to end: \(order)")
        // CI logs it: the report used to wait for the 20 s long poll.
        print(String(
            format: "[PamHotReload] /reloaded handed to the session %.1f ms after the reload while /status was parked (parked %.1f ms after start)",
            Double(handedAt - parkedAt) / 1_000_000, Double(parkedAt - started) / 1_000_000
        ))
        let query = Self.fields(URLComponents(url: url, resolvingAgainstBaseURL: false))
        XCTAssertEqual(url.path, "/reloaded")
        XCTAssertEqual(query["version"], "abc123")
        XCTAssertEqual(query["outcome"], "1")
        XCTAssertEqual(query["ms"], "7")
        XCTAssertEqual(query["files"], "1")
        XCTAssertEqual(query["bytes"], "42")

        // Handed to the session is not delivered yet: the dev server must
        // receive that report. No tight limit: a slow network only delays it.
        wait(for: [delivered], timeout: 60)
        let deliveredAt = DispatchTime.now().uptimeNanoseconds
        lock.lock()
        let target = reports.first
        let attempts = activity.compactMap { event -> String? in
            guard case let .reportAttempt(attempt, failure) = event else { return nil }
            return "\(attempt): \(failure ?? "answered")"
        }
        lock.unlock()
        // CI logs every attempt: a transport error names what held the report back.
        print("[PamHotReload] /reloaded attempts: \(attempts.isEmpty ? "none finished" : attempts.joined(separator: ", "))")
        guard let target else { return XCTFail("the dev server received no /reloaded report; attempts: \(attempts)") }
        let received = URLComponents(string: target)
        XCTAssertEqual(received?.path, "/reloaded")
        XCTAssertEqual(Self.fields(received), query, "the server received another report: \(target)")
        print(String(
            format: "[PamHotReload] /reloaded reached the dev server %.1f ms after the reload",
            Double(deliveredAt - parkedAt) / 1_000_000
        ))
    }

    func testAReportTheDevServerMissedIsSentAgain() throws {
        // Nothing listens for the first attempt (a dev server restarting). The
        // server starts when that attempt has failed, before the client
        // schedules the retry (by order, not by time), and the retry reaches it.
        let destination = FileManager.default.temporaryDirectory
            .appendingPathComponent("pam-hot-reload-retry-\(UUID().uuidString)", isDirectory: true)
        defer { try? FileManager.default.removeItem(at: destination) }
        let port = try ParkedStatusServer.unusedPort()
        let delivered = expectation(description: "retried report reached the server")
        let lock = NSLock()
        var attempts: [(Int, String?)] = []
        var reports: [String] = []
        var startError: Error?
        let server = ParkedStatusServer { target in
            guard target.hasPrefix("/reloaded") else { return }
            lock.lock()
            reports.append(target)
            let first = reports.count == 1
            lock.unlock()
            if first { delivered.fulfill() }
        }
        defer { server.stop() }
        let client = PamHotReloadClient(
            baseURL: URL(string: "http://127.0.0.1:\(port)")!,
            destination: destination,
            initialEntryPath: nil,
            onReload: { _ in },
            onError: { _ in },
            onActivity: { event in
                guard case let .reportAttempt(attempt, failure) = event else { return }
                lock.lock()
                attempts.append((attempt, failure))
                lock.unlock()
                guard attempt == 1, failure != nil else { return }
                do {
                    _ = try server.start(port: port)
                } catch {
                    lock.lock()
                    startError = error
                    lock.unlock()
                }
            }
        )
        defer { client.close() }

        client.expectReport(version: "def456", files: 2, bytes: 64)
        client.reportReloaded(durationNanos: 9_000_000, failed: false)
        wait(for: [delivered], timeout: 60)

        lock.lock()
        let seen = attempts
        let received = reports
        let failedStart = startError
        lock.unlock()
        XCTAssertNil(failedStart, "the server could not take the port back")
        XCTAssertEqual(seen.first?.0, 1)
        XCTAssertNotNil(seen.first?.1, "the first attempt found no server: \(seen)")
        XCTAssertEqual(received.count, 1, "\(received)")
        let query = Self.fields(URLComponents(string: received.first ?? ""))
        XCTAssertEqual(query["version"], "def456")
        XCTAssertEqual(query["ms"], "9")
        print("[PamHotReload] retried /reloaded after: \(seen.first?.1 ?? "nothing")")
    }

    private static func fields(_ components: URLComponents?) -> [String: String] {
        Dictionary(uniqueKeysWithValues: (components?.queryItems ?? []).map { ($0.name, $0.value ?? "") })
    }
}

final class PamHotReloadClientCloseTests: XCTestCase {
    /// `close()` lands after the sync queue checked `isClosed` but before it
    /// created the `/status` task: the `.longPoll(true)` signal sits in that
    /// window, so closing from it is the race made deterministic. A task
    /// created on the invalidated session raised 'Task created in a session
    /// that has been invalidated' and ended the process (pam-native#361,
    /// `Swift and UIKit contracts`, 2026-12-16). Now the long poll ends
    /// without a task: the download returns instead of crashing or hanging.
    func testCloseBetweenTheClosedCheckAndTheStatusTaskEndsTheLongPollQuietly() throws {
        let destination = FileManager.default.temporaryDirectory
            .appendingPathComponent("pam-hot-reload-close-\(UUID().uuidString)", isDirectory: true)
        defer { try? FileManager.default.removeItem(at: destination) }
        let port = try ParkedStatusServer.unusedPort()
        let ended = expectation(description: "long poll ended after close")
        let lock = NSLock()
        var activity: [PamHotReloadClient.Activity] = []
        var client: PamHotReloadClient?
        let subject = PamHotReloadClient(
            baseURL: URL(string: "http://127.0.0.1:\(port)")!,
            destination: destination,
            initialEntryPath: nil,
            onReload: { _ in },
            onError: { _ in },
            onActivity: { event in
                lock.lock()
                activity.append(event)
                let target = client
                lock.unlock()
                switch event {
                case .longPoll(true): target?.close()
                case .longPoll(false): ended.fulfill()
                case .report, .reportAttempt: break
                }
            }
        )
        lock.lock()
        client = subject
        lock.unlock()
        defer { subject.close() }

        subject.start()
        wait(for: [ended], timeout: 30)

        lock.lock()
        let seen = activity
        client = nil  // the callback held the client: break the cycle
        lock.unlock()
        XCTAssertEqual(Array(seen.prefix(2)), [.longPoll(true), .longPoll(false)], "\(seen)")
    }
}

/// Loopback HTTP/1.1 server on a BSD socket bound to 127.0.0.1 (no
/// URLProtocol stub, no Network.framework listener: both were unreliable on
/// the simulators): `/status` is never answered (a parked long poll),
/// `/reloaded` gets 204. `onRequest` sees each request target.
private final class ParkedStatusServer: @unchecked Sendable {
    private let onRequest: (String) -> Void
    private let lock = NSLock()
    private var listenFd: Int32 = -1
    private var clientFds: [Int32] = []
    private var stopped = false

    init(onRequest: @escaping (String) -> Void) {
        self.onRequest = onRequest
    }

    /// A loopback port nothing listens on: bound, named and closed again.
    static func unusedPort() throws -> UInt16 {
        let fd = socket(AF_INET, SOCK_STREAM, 0)
        guard fd >= 0 else { throw POSIXError(.EIO) }
        defer { close(fd) }
        var address = sockaddr_in()
        address.sin_len = UInt8(MemoryLayout<sockaddr_in>.size)
        address.sin_family = sa_family_t(AF_INET)
        address.sin_addr.s_addr = inet_addr("127.0.0.1")
        var length = socklen_t(MemoryLayout<sockaddr_in>.size)
        let bound = withUnsafePointer(to: &address) {
            $0.withMemoryRebound(to: sockaddr.self, capacity: 1) { Darwin.bind(fd, $0, length) }
        }
        let named = withUnsafeMutablePointer(to: &address) {
            $0.withMemoryRebound(to: sockaddr.self, capacity: 1) { getsockname(fd, $0, &length) }
        }
        guard bound == 0, named == 0 else { throw POSIXError(.EADDRNOTAVAIL) }
        return UInt16(bigEndian: address.sin_port)
    }

    func start(port: UInt16 = 0) throws -> UInt16 {
        let fd = socket(AF_INET, SOCK_STREAM, 0)
        guard fd >= 0 else { throw POSIXError(.EIO) }
        var reuse: Int32 = 1
        setsockopt(fd, SOL_SOCKET, SO_REUSEADDR, &reuse, socklen_t(MemoryLayout<Int32>.size))
        var address = sockaddr_in()
        address.sin_len = UInt8(MemoryLayout<sockaddr_in>.size)
        address.sin_family = sa_family_t(AF_INET)
        address.sin_port = port.bigEndian
        address.sin_addr.s_addr = inet_addr("127.0.0.1")
        var length = socklen_t(MemoryLayout<sockaddr_in>.size)
        let bound = withUnsafePointer(to: &address) {
            $0.withMemoryRebound(to: sockaddr.self, capacity: 1) { Darwin.bind(fd, $0, length) }
        }
        guard bound == 0, listen(fd, 8) == 0 else {
            close(fd)
            throw POSIXError(.EADDRNOTAVAIL)
        }
        let named = withUnsafeMutablePointer(to: &address) {
            $0.withMemoryRebound(to: sockaddr.self, capacity: 1) { getsockname(fd, $0, &length) }
        }
        guard named == 0 else {
            close(fd)
            throw POSIXError(.EADDRNOTAVAIL)
        }
        listenFd = fd
        Thread { [self] in acceptLoop(fd) }.start()
        return UInt16(bigEndian: address.sin_port)
    }

    func stop() {
        // Wakes the threads parked in read(); each closes its own socket.
        lock.lock()
        stopped = true
        for fd in clientFds {
            shutdown(fd, SHUT_RDWR)
        }
        lock.unlock()
    }

    private var isStopped: Bool {
        lock.lock(); defer { lock.unlock() }
        return stopped
    }

    private func acceptLoop(_ fd: Int32) {
        defer { close(fd) }
        var poller = pollfd(fd: fd, events: Int16(POLLIN), revents: 0)
        while !isStopped {
            guard poll(&poller, 1, 100) > 0 else { continue }
            let client = accept(fd, nil, nil)
            guard client >= 0 else { continue }
            lock.lock()
            if stopped {
                lock.unlock()
                close(client)
                return
            }
            clientFds.append(client)
            lock.unlock()
            Thread { [self] in serve(client) }.start()
        }
    }

    private func serve(_ client: Int32) {
        defer {
            lock.lock()
            clientFds.removeAll { $0 == client }
            close(client)
            lock.unlock()
        }
        var buffered = Data()
        var chunk = [UInt8](repeating: 0, count: 4096)
        while true {
            let count = read(client, &chunk, chunk.count)
            guard count > 0 else { return }
            buffered.append(contentsOf: chunk[0..<count])
            guard let end = buffered.range(of: Data("\r\n\r\n".utf8)) else { continue }
            let head = String(decoding: buffered[..<end.lowerBound], as: UTF8.self)
            let target = head.split(separator: " ").dropFirst().first.map(String.init) ?? ""
            onRequest(target)
            guard target.hasPrefix("/reloaded") else {
                // Parked: hold the connection until the client or stop() closes it.
                while read(client, &chunk, chunk.count) > 0 {}
                return
            }
            let response = Array("HTTP/1.1 204 No Content\r\nContent-Length: 0\r\nConnection: close\r\n\r\n".utf8)
            _ = response.withUnsafeBytes { write(client, $0.baseAddress, $0.count) }
            return
        }
    }
}
