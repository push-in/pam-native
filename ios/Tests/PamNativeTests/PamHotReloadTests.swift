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
    /// A real loopback server, as `ios:dev` serves it.
    func testReloadReportIsSentWhileTheLongPollIsParked() throws {
        let destination = FileManager.default.temporaryDirectory
            .appendingPathComponent("pam-hot-reload-report-\(UUID().uuidString)", isDirectory: true)
        defer { try? FileManager.default.removeItem(at: destination) }
        let parked = expectation(description: "long poll parked")
        parked.assertForOverFulfill = false
        let reported = expectation(description: "reload reported")
        let lock = NSLock()
        var reportedQuery: [String: String] = [:]
        var reportedAt: UInt64 = 0
        let server = ParkedStatusServer { target in
            guard let components = URLComponents(string: "http://127.0.0.1" + target) else { return }
            if components.path.hasSuffix("/status") {
                parked.fulfill()
            } else if components.path.hasSuffix("/reloaded") {
                lock.lock()
                reportedQuery = Dictionary(uniqueKeysWithValues: (components.queryItems ?? []).map { ($0.name, $0.value ?? "") })
                reportedAt = DispatchTime.now().uptimeNanoseconds
                lock.unlock()
                reported.fulfill()
            }
        }
        let port = try server.start()
        defer { server.stop() }
        let client = PamHotReloadClient(
            baseURL: URL(string: "http://127.0.0.1:\(port)")!,
            destination: destination,
            initialEntryPath: nil,
            onReload: { _ in },
            onError: { _ in }
        )
        defer { client.close() }
        client.start()
        wait(for: [parked], timeout: 10)

        client.expectReport(version: "abc123", files: 1, bytes: 42)
        let reportStarted = DispatchTime.now().uptimeNanoseconds
        client.reportReloaded(durationNanos: 7_000_000, failed: false)
        // With the regression the report waited for /status, which this
        // server never answers: any report inside the bound proves the fix.
        // Loopback connection setup on a busy simulator can take seconds.
        wait(for: [reported], timeout: 10)
        lock.lock()
        let query = reportedQuery
        let at = reportedAt
        lock.unlock()
        guard at >= reportStarted else { return XCTFail("no /reloaded report") }
        let latencyMs = Double(at - reportStarted) / 1_000_000
        // CI logs the latency: the report used to wait for the 20 s long poll.
        print(String(format: "[PamHotReload] /reloaded sent %.1f ms after the reload while /status was parked", latencyMs))
        XCTAssertLessThan(latencyMs, 10_000)
        XCTAssertEqual(query["version"], "abc123")
        XCTAssertEqual(query["outcome"], "1")
        XCTAssertEqual(query["ms"], "7")
        XCTAssertEqual(query["files"], "1")
        XCTAssertEqual(query["bytes"], "42")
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

    func start() throws -> UInt16 {
        let fd = socket(AF_INET, SOCK_STREAM, 0)
        guard fd >= 0 else { throw POSIXError(.EIO) }
        var address = sockaddr_in()
        address.sin_len = UInt8(MemoryLayout<sockaddr_in>.size)
        address.sin_family = sa_family_t(AF_INET)
        address.sin_port = 0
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
