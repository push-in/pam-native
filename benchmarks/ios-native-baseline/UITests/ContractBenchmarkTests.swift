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
    @MainActor
    func testPropertyPatches() throws {
        let app = XCUIApplication(bundleIdentifier: bundle)
        try openLab(app)
        let counter = try require(Self.counter, in: app)
        measure(
            metrics: [XCTClockMetric(), XCTCPUMetric(application: app), XCTMemoryMetric(application: app)],
            options: measureOptions(Self.interactionIterations)
        ) {
            for _ in 0..<Self.patchesPerIteration {
                counter.tap()
            }
        }
    }

    /// Six fast flings through the 10,000-row list; UIKit's scroll signposts
    /// give the hitch time ratio.
    @MainActor
    func testVirtualizedListScroll() throws {
        let app = XCUIApplication(bundleIdentifier: bundle)
        try openLab(app)
        try require(Self.listRoute, in: app).tap()
        let list = try require(Self.largeList, in: app)
        measure(
            metrics: [XCTOSSignpostMetric.scrollingAndDecelerationMetric, XCTCPUMetric(application: app)],
            options: measureOptions(Self.interactionIterations)
        ) {
            for _ in 0..<Self.scrollsPerIteration {
                list.swipeUp(velocity: .fast)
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

private struct BenchmarkError: Error, CustomStringConvertible {
    let description: String

    init(_ description: String) {
        self.description = description
    }
}
