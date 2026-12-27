import Darwin
import XCTest

/// The scenarios of benchmarks/mobile/contract.json on iOS, with XCTest
/// metrics. The same tests measure the PAM Native showcase and the UIKit app
/// of this project: `TEST_RUNNER_PAM_BENCH_BUNDLE` names the installed app to
/// drive (scripts/ci-ios-native-baseline-benchmark.sh), and every step uses
/// only the contract's accessibility targets.
///
/// Test names map to contract scenarios in xcresult_metrics.py. Every test
/// fails when a target does not show up, so no app reports half a scenario.
final class ContractBenchmarkTests: XCTestCase {
    private static let launchScreen = "Open the technical lab"
    private static let counter = "benchmark-counter"
    private static let listRoute = "benchmark-list-route"
    private static let largeList = "benchmark-large-list"

    private static let startupIterations = 10
    private static let interactionIterations = 5
    private static let patchesPerIteration = 30
    private static let scrollsPerIteration = 6
    private static let idleAfterFirstFrame: TimeInterval = 5
    private static let timeout: TimeInterval = 30

    private var bundle = ""

    override func setUpWithError() throws {
        continueAfterFailure = false
        bundle = ProcessInfo.processInfo.environment["PAM_BENCH_BUNDLE"] ?? ""
        guard !bundle.isEmpty else {
            throw BenchmarkError("PAM_BENCH_BUNDLE must name the installed app to measure")
        }
    }

    /// The system's launch time, until the app's first frame is responsive.
    /// The launch before the measure is not counted: the first launch after
    /// an install also pays for the system's first look at the binary.
    @MainActor
    func testColdStartup() throws {
        let app = XCUIApplication(bundleIdentifier: bundle)
        try launchToContent(app)
        app.terminate()
        measure(metrics: [XCTApplicationLaunchMetric(waitUntilResponsive: true)], options: measureOptions(Self.startupIterations)) {
            app.launch()
        }
    }

    /// From launch to the launch screen's lab button: the PAM app's first
    /// frame is its splash, so the system's launch metric alone stops before
    /// PHP drew anything (Android's timeToFullDisplay waits for content too).
    @MainActor
    func testColdStartupToContent() throws {
        let app = XCUIApplication(bundleIdentifier: bundle)
        try launchToContent(app)
        let options = measureOptions(Self.startupIterations)
        options.invocationOptions = [.manuallyStart, .manuallyStop]
        measure(metrics: [XCTClockMetric()], options: options) {
            app.terminate()
            startMeasuring()
            app.launch()
            let shown = element(Self.launchScreen, in: app).waitForExistence(timeout: Self.timeout)
            stopMeasuring()
            XCTAssertTrue(shown, "\(Self.launchScreen) did not show up after launch")
        }
    }

    /// The launch screen, untouched, 5 s after its content showed up.
    @MainActor
    func testIdleMemory() throws {
        let app = XCUIApplication(bundleIdentifier: bundle)
        try launchToContent(app)
        let options = measureOptions(Self.interactionIterations)
        options.invocationOptions = [.manuallyStart, .manuallyStop]
        measure(metrics: [XCTMemoryMetric(application: app)], options: options) {
            app.terminate()
            app.launch()
            XCTAssertTrue(element(Self.launchScreen, in: app).waitForExistence(timeout: Self.timeout))
            startMeasuring()
            Thread.sleep(forTimeInterval: Self.idleAfterFirstFrame)
            stopMeasuring()
        }
    }

    /// 30 presses of the lab counter, each one a state change on screen.
    ///
    /// The counter is found once, before the measure: `counter.tap()`
    /// resolves its query again on every press, and that snapshot of the
    /// app's accessibility tree runs on the app's main thread, inside the
    /// measured window (the CPU and memory of the scene would be XCTest's).
    /// The presses tap the counter's center, relative to the app; the lab
    /// does not move between them.
    @MainActor
    func testPropertyPatches() throws {
        let app = XCUIApplication(bundleIdentifier: bundle)
        try openLab(app)
        let counter = try require(Self.counter, in: app)
        guard counter.isHittable else {
            throw BenchmarkError("\(Self.counter) is on screen but not hittable at \(counter.frame)")
        }
        let area = counter.frame
        let center = app.coordinate(withNormalizedOffset: .zero)
            .withOffset(CGVector(dx: area.midX, dy: area.midY))
        measure(
            metrics: [XCTClockMetric(), XCTCPUMetric(application: app), XCTMemoryMetric(application: app)],
            options: measureOptions(Self.interactionIterations)
        ) {
            for _ in 0..<Self.patchesPerIteration {
                center.tap()
            }
        }
    }

    /// Six fast flings through the 10,000-row list. The frame probe
    /// (Probe/FrameProbe.m, injected into the app) gives the hitch time ratio
    /// on the simulator; UIKit's scroll signposts give it on a device only.
    ///
    /// The list is found once, before the measure: `list.swipeUp` resolves
    /// its query again on every swipe, and that snapshot of the app's
    /// accessibility tree runs on the app's main thread, inside the measured
    /// window (about 90 s of CPU per iteration in the UIKit app). The
    /// flings drag between two points of the list's frame, relative to the
    /// app, which XCTest resolves without searching the tree.
    @MainActor
    func testVirtualizedListScroll() throws {
        let app = XCUIApplication(bundleIdentifier: bundle)
        let frames = try FrameProbeMetric(app: app, scrolling: Self.largeList)
        try openLab(app)
        try require(Self.listRoute, in: app).tap()
        let area = try require(Self.largeList, in: app).frame
        frames.swipeArea = "\(area)"
        let origin = app.coordinate(withNormalizedOffset: .zero)
        let from = origin.withOffset(CGVector(dx: area.midX, dy: area.minY + area.height * 0.8))
        let to = origin.withOffset(CGVector(dx: area.midX, dy: area.minY + area.height * 0.2))
        measure(
            metrics: [frames, XCTOSSignpostMetric.scrollingAndDecelerationMetric, XCTCPUMetric(application: app)],
            options: measureOptions(Self.interactionIterations)
        ) {
            for _ in 0..<Self.scrollsPerIteration {
                from.press(forDuration: 0.01, thenDragTo: to, withVelocity: .fast, thenHoldForDuration: 0)
            }
        }
    }

    private func measureOptions(_ iterations: Int) -> XCTMeasureOptions {
        let options = XCTMeasureOptions()
        options.iterationCount = iterations
        return options
    }

    /// The contract's targets are accessibility labels (the showcase sets
    /// `accessibilityLabel`, Android reads them as content descriptions).
    @MainActor
    private func element(_ label: String, in app: XCUIApplication) -> XCUIElement {
        app.descendants(matching: .any)
            .matching(NSPredicate(format: "label == %@ OR identifier == %@", label, label))
            .firstMatch
    }

    @MainActor
    @discardableResult
    private func require(_ label: String, in app: XCUIApplication) throws -> XCUIElement {
        let target = element(label, in: app)
        guard target.waitForExistence(timeout: Self.timeout) else {
            throw BenchmarkError("benchmark target \(label) was not found")
        }
        return target
    }

    @MainActor
    private func launchToContent(_ app: XCUIApplication) throws {
        app.launch()
        try require(Self.launchScreen, in: app)
    }

    /// The script reinstalls the app before each test, so a launch opens the
    /// launch screen (the showcase's Router restores a persisted stack).
    @MainActor
    private func openLab(_ app: XCUIApplication) throws {
        try launchToContent(app)
        element(Self.launchScreen, in: app).tap()
        try require(Self.counter, in: app)
    }
}

/// The hitch time ratio of Probe/FrameProbe.m, as an XCTest metric of the
/// measured app. The script builds the probe for the simulator and names it
/// in `TEST_RUNNER_PAM_BENCH_FRAME_PROBE_DYLIB`, with a directory for its
/// output in `TEST_RUNNER_PAM_BENCH_FRAME_PROBE_DIR`. Each measured iteration
/// gets a number, starts and stops the probe with a Darwin notification and
/// waits for the probe's answer to both, so the windows of two iterations
/// never overlap; its measurements come from the JSON of its own number
/// (XCTest copies the metric and may ask for every iteration's measurements
/// only after the last one ran). An iteration the probe did not answer fails
/// the test, so a probe that was not loaded never reads as zero hitches. With `scrolling`, the probe also
/// follows the scroll view with that accessibility label, and an iteration
/// whose swipes did not move it fails: a swipe that missed the list must not
/// read as a smooth scroll.
final class FrameProbeMetric: NSObject, XCTMetric {
    static let startName = "dev.pam.bench.frames.start"
    static let stopName = "dev.pam.bench.frames.stop"
    private static let answerTimeout: TimeInterval = 5

    private let output: URL
    private let scrolling: String?
    private let iterations: Iterations
    private var current: Int?

    /// Shared by the metric and its copies: the next iteration's number, the
    /// iterations the probe started, and the stopped ones whose measurements
    /// XCTest has not asked for yet, oldest first.
    private final class Iterations {
        var next = 0
        var started: Set<Int> = []
        var unreported: [Int] = []
        var swipeArea = ""
    }

    /// Where the test swipes (the list's frame as XCTest sees it), quoted
    /// when the list did not move: compare it with the probe's `scrollView`.
    var swipeArea: String {
        get { iterations.swipeArea }
        set { iterations.swipeArea = newValue }
    }

    @MainActor
    init(app: XCUIApplication, scrolling: String? = nil) throws {
        let environment = ProcessInfo.processInfo.environment
        guard let dylib = environment["PAM_BENCH_FRAME_PROBE_DYLIB"], FileManager.default.fileExists(atPath: dylib) else {
            throw BenchmarkError("PAM_BENCH_FRAME_PROBE_DYLIB must name the simulator build of Probe/FrameProbe.m")
        }
        guard let directory = environment["PAM_BENCH_FRAME_PROBE_DIR"], !directory.isEmpty else {
            throw BenchmarkError("PAM_BENCH_FRAME_PROBE_DIR must name a directory for the frame probe output")
        }
        try FileManager.default.createDirectory(atPath: directory, withIntermediateDirectories: true)
        let file = URL(fileURLWithPath: directory).appendingPathComponent("frames-\(UUID().uuidString).json")
        output = file
        self.scrolling = scrolling
        iterations = Iterations()
        super.init()
        app.launchEnvironment["DYLD_INSERT_LIBRARIES"] = dylib
        app.launchEnvironment["PAM_BENCH_FRAME_PROBE"] = file.path
        if let scrolling {
            app.launchEnvironment["PAM_BENCH_FRAME_PROBE_SCROLL_LABEL"] = scrolling
        }
    }

    private init(output: URL, scrolling: String?, iterations: Iterations) {
        self.output = output
        self.scrolling = scrolling
        self.iterations = iterations
        super.init()
    }

    func copy(with zone: NSZone? = nil) -> Any {
        FrameProbeMetric(output: output, scrolling: scrolling, iterations: iterations)
    }

    /// The probe's JSON for iteration `number` (`<output>.<number>`).
    private func result(_ number: Int) -> URL {
        URL(fileURLWithPath: "\(output.path).\(number)")
    }

    func willBeginMeasuring() {
        let number = iterations.next
        iterations.next += 1
        current = number
        let marker = URL(fileURLWithPath: result(number).path + ".started")
        try? FileManager.default.removeItem(at: marker)
        try? FileManager.default.removeItem(at: result(number))
        try? "\(number)".write(toFile: output.path + ".next", atomically: true, encoding: .utf8)
        Self.post(Self.startName)
        if Self.wait(for: marker) {
            iterations.started.insert(number)
        }
    }

    func didStopMeasuring() {
        guard let number = current else { return }
        current = nil
        Self.post(Self.stopName)
        // The next iteration starts only after the probe closed this window.
        _ = Self.wait(for: result(number))
        iterations.unreported.append(number)
    }

    /// A Darwin notification, which Probe/FrameProbe.m receives with
    /// notify_register_dispatch in the app. The Darwin notify center of
    /// CoreFoundation posts through notify(3); `notify_post` itself is not
    /// visible to Swift through `import Darwin` in the iOS SDK.
    private static func post(_ name: String) {
        CFNotificationCenterPostNotification(
            CFNotificationCenterGetDarwinNotifyCenter(),
            CFNotificationName(name as CFString),
            nil,
            nil,
            true
        )
    }

    func reportMeasurements(
        from startTime: XCTPerformanceMeasurementTimestamp,
        to endTime: XCTPerformanceMeasurementTimestamp
    ) throws -> [XCTPerformanceMeasurement] {
        guard !iterations.unreported.isEmpty else {
            throw BenchmarkError("XCTest asked for frame probe measurements of an iteration that did not stop")
        }
        let number = iterations.unreported.removeFirst()
        guard iterations.started.contains(number) else {
            throw BenchmarkError("the frame probe did not start in the app (DYLD_INSERT_LIBRARIES not honored?)")
        }
        let file = result(number)
        guard Self.wait(for: file) else {
            throw BenchmarkError("the frame probe wrote no result to \(file.path)")
        }
        let data = try Data(contentsOf: file)
        let object = try JSONSerialization.jsonObject(with: data) as? [String: Any] ?? [:]
        let values = object.compactMapValues { $0 as? Double }
        guard let frames = values["frames"], frames > 1 else {
            throw BenchmarkError("the frame probe saw no frames: \(String(decoding: data, as: UTF8.self))")
        }
        if let scrolling {
            let scrolled = values["scrolledPt"] ?? -1
            guard scrolled >= 0 else {
                throw BenchmarkError("the frame probe found no scroll view labeled \(scrolling) on screen")
            }
            guard scrolled >= 1 else {
                throw BenchmarkError(
                    "the swipes in \(swipeArea) did not scroll \(scrolling): \(String(decoding: data, as: UTF8.self))"
                )
            }
        }
        func value(_ key: String, _ name: String, _ unit: String) -> XCTPerformanceMeasurement {
            XCTPerformanceMeasurement(
                identifier: "dev.pam.bench.frameProbe.\(key)",
                displayName: "\(name) (frame probe)",
                doubleValue: values[key] ?? 0,
                unitSymbol: unit
            )
        }
        return [
            value("hitchTimeRatioMsPerS", "Hitch Time Ratio", "ms per s"),
            value("hitchTimeMs", "Hitches Total Duration", "ms"),
            value("hitches", "Number of Hitches", "hitches"),
            value("frames", "Frame Count", "frames"),
            value("maxDelayMs", "Longest Frame Delay", "ms"),
            value("scrolledPt", "Scroll Distance", "pt"),
        ]
    }

    private static func wait(for file: URL) -> Bool {
        let deadline = Date().addingTimeInterval(answerTimeout)
        while Date() < deadline {
            if FileManager.default.fileExists(atPath: file.path) {
                return true
            }
            Thread.sleep(forTimeInterval: 0.02)
        }
        return false
    }
}

private struct BenchmarkError: Error, CustomStringConvertible {
    let description: String

    init(_ description: String) {
        self.description = description
    }
}
