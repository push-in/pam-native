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
    override func tearDown() {
        ParkedStatusProtocol.observe(nil)
        super.tearDown()
    }

    /// The client's sync queue sits in the parked `/status` long poll (up to
    /// 20 s on a real server); the `/reloaded` report must not wait for it.
    func testReloadReportIsSentWhileTheLongPollIsParked() throws {
        let destination = FileManager.default.temporaryDirectory
            .appendingPathComponent("pam-hot-reload-report-\(UUID().uuidString)", isDirectory: true)
        defer { try? FileManager.default.removeItem(at: destination) }
        let parked = expectation(description: "long poll parked")
        parked.assertForOverFulfill = false
        let reported = expectation(description: "reload reported")
        var reportedQuery: [String: String] = [:]
        var reportedAt: UInt64 = 0
        ParkedStatusProtocol.observe { url in
            guard let url, let components = URLComponents(url: url, resolvingAgainstBaseURL: false) else { return }
            if url.path.hasSuffix("/status") {
                parked.fulfill()
            } else if url.path.hasSuffix("/reloaded") {
                reportedQuery = Dictionary(uniqueKeysWithValues: (components.queryItems ?? []).map { ($0.name, $0.value ?? "") })
                reportedAt = DispatchTime.now().uptimeNanoseconds
                reported.fulfill()
            }
        }
        let configuration = URLSessionConfiguration.ephemeral
        configuration.protocolClasses = [ParkedStatusProtocol.self]
        let client = PamHotReloadClient(
            // https: App Transport Security on iOS 26 stops plain HTTP to a
            // named host before a URLProtocol sees it (the dev server itself
            // is loopback HTTP, which ATS allows).
            baseURL: URL(string: "https://hot-reload.test:39100")!,
            destination: destination,
            initialEntryPath: nil,
            configuration: configuration,
            onReload: { _ in },
            onError: { _ in }
        )
        defer { client.close() }
        client.start()
        wait(for: [parked], timeout: 5)

        client.expectReport(version: "abc123", files: 1, bytes: 42)
        let reportStarted = DispatchTime.now().uptimeNanoseconds
        client.reportReloaded(durationNanos: 7_000_000, failed: false)
        wait(for: [reported], timeout: 2)
        guard reportedAt >= reportStarted else { return XCTFail("no /reloaded report") }
        let latencyMs = Double(reportedAt - reportStarted) / 1_000_000
        // CI logs the latency: the report used to wait for the 20 s long poll.
        print(String(format: "[PamHotReload] /reloaded sent %.1f ms after the reload while /status was parked", latencyMs))
        XCTAssertLessThan(latencyMs, 1_000)
        XCTAssertEqual(reportedQuery["version"], "abc123")
        XCTAssertEqual(reportedQuery["outcome"], "1")
        XCTAssertEqual(reportedQuery["ms"], "7")
        XCTAssertEqual(reportedQuery["files"], "1")
        XCTAssertEqual(reportedQuery["bytes"], "42")
    }
}

/// `/status` never answers (a parked long poll); `/reloaded` gets 204.
private final class ParkedStatusProtocol: URLProtocol, @unchecked Sendable {
    private static let lock = NSLock()
    private static var onStart: ((URL?) -> Void)?
    static func observe(_ callback: ((URL?) -> Void)?) {
        lock.lock()
        onStart = callback
        lock.unlock()
    }
    override class func canInit(with request: URLRequest) -> Bool { request.url?.host == "hot-reload.test" }
    override class func canonicalRequest(for request: URLRequest) -> URLRequest { request }
    override func startLoading() {
        Self.lock.lock()
        let callback = Self.onStart
        Self.lock.unlock()
        callback?(request.url)
        guard request.url?.path.hasSuffix("/reloaded") == true, let url = request.url,
              let response = HTTPURLResponse(url: url, statusCode: 204, httpVersion: "HTTP/1.1", headerFields: nil) else { return }
        client?.urlProtocol(self, didReceive: response, cacheStoragePolicy: .notAllowed)
        client?.urlProtocolDidFinishLoading(self)
    }
    override func stopLoading() {}
}
