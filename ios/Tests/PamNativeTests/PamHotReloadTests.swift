import Network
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
    /// A real loopback server, as `ios:dev` serves it: a URLProtocol stub was
    /// not always started on the iOS 26 simulator.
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
        wait(for: [reported], timeout: 2)
        lock.lock()
        let query = reportedQuery
        let at = reportedAt
        lock.unlock()
        guard at >= reportStarted else { return XCTFail("no /reloaded report") }
        let latencyMs = Double(at - reportStarted) / 1_000_000
        // CI logs the latency: the report used to wait for the 20 s long poll.
        print(String(format: "[PamHotReload] /reloaded sent %.1f ms after the reload while /status was parked", latencyMs))
        XCTAssertLessThan(latencyMs, 1_000)
        XCTAssertEqual(query["version"], "abc123")
        XCTAssertEqual(query["outcome"], "1")
        XCTAssertEqual(query["ms"], "7")
        XCTAssertEqual(query["files"], "1")
        XCTAssertEqual(query["bytes"], "42")
    }
}

/// Loopback HTTP/1.1 server: `/status` is never answered (a parked long
/// poll), `/reloaded` gets 204. `onRequest` sees each request target.
private final class ParkedStatusServer: @unchecked Sendable {
    private let queue = DispatchQueue(label: "dev.pam.native.tests.parked-status")
    private let onRequest: (String) -> Void
    private var listener: NWListener?
    private var connections: [NWConnection] = []

    init(onRequest: @escaping (String) -> Void) {
        self.onRequest = onRequest
    }

    func start() throws -> UInt16 {
        let parameters = NWParameters.tcp
        parameters.requiredInterfaceType = .loopback
        let listener = try NWListener(using: parameters, on: .any)
        let ready = DispatchSemaphore(value: 0)
        listener.stateUpdateHandler = { state in
            switch state {
            case .ready, .failed, .cancelled: ready.signal()
            default: break
            }
        }
        listener.newConnectionHandler = { [weak self] connection in self?.accept(connection) }
        listener.start(queue: queue)
        self.listener = listener
        guard ready.wait(timeout: .now() + 5) == .success, let port = listener.port?.rawValue, port != 0 else {
            throw URLError(.cannotConnectToHost)
        }
        return port
    }

    func stop() {
        queue.sync {
            connections.forEach { $0.cancel() }
            connections = []
        }
        listener?.cancel()
    }

    private func accept(_ connection: NWConnection) {
        connections.append(connection)
        connection.start(queue: queue)
        receive(connection, buffered: Data())
    }

    private func receive(_ connection: NWConnection, buffered: Data) {
        connection.receive(minimumIncompleteLength: 1, maximumLength: 64 * 1024) { [weak self] data, _, complete, error in
            guard let self else { return }
            var buffered = buffered
            if let data { buffered.append(data) }
            if let end = buffered.range(of: Data("\r\n\r\n".utf8)) {
                let head = String(decoding: buffered[..<end.lowerBound], as: UTF8.self)
                let target = head.split(separator: " ").dropFirst().first.map(String.init) ?? ""
                self.onRequest(target)
                if target.hasPrefix("/reloaded") {
                    let response = "HTTP/1.1 204 No Content\r\nContent-Length: 0\r\nConnection: close\r\n\r\n"
                    connection.send(content: Data(response.utf8), completion: .contentProcessed { _ in connection.cancel() })
                }
                return
            }
            if complete || error != nil {
                connection.cancel()
                return
            }
            self.receive(connection, buffered: buffered)
        }
    }
}
