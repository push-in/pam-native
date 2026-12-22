import XCTest
import UIKit
@testable import PamNative

/// Native time primitives (`clock*`, `progress*`, `reveal*`). Mirrors
/// PamNativeTimeTest and PamNativeTimeInstrumentedTest on Android.
@MainActor
final class PamNativeTimeTests: XCTestCase {
    private let start: Int64 = 1_763_300_000_000

    override func tearDown() {
        PamMotionPolicy.reduceMotionOverride = nil
        super.tearDown()
    }

    func testFormatsEveryClockFormat() {
        XCTAssertEqual(PamClockFormat.format(PamClockFormat.minutesSeconds, wholeSeconds: 42), "0:42")
        XCTAssertEqual(PamClockFormat.format(PamClockFormat.minutesSeconds, wholeSeconds: 3_665), "1:01:05")
        XCTAssertEqual(PamClockFormat.format(PamClockFormat.paddedMinutesSeconds, wholeSeconds: 42), "00:42")
        XCTAssertEqual(PamClockFormat.format(PamClockFormat.paddedMinutesSeconds, wholeSeconds: 4_503), "75:03")
        XCTAssertEqual(PamClockFormat.format(PamClockFormat.hoursMinutesSeconds, wholeSeconds: 42), "0:00:42")
        XCTAssertEqual(PamClockFormat.format(PamClockFormat.seconds, wholeSeconds: 42), "42")
    }

    func testClocksCountUpPauseAndCountDown() {
        let up = PamClockSpec(
            source: PamTimeSource(startedAt: start, offsetMs: 2_000, running: true),
            durationMs: nil, endsAt: nil, format: PamClockFormat.paddedMinutesSeconds
        )
        XCTAssertEqual(up.label(at: start + 42_999), "00:44")
        XCTAssertEqual(up.nextChange(at: start + 42_999), 1)
        let paused = PamClockSpec(
            source: PamTimeSource(startedAt: start, offsetMs: 61_000, running: false),
            durationMs: nil, endsAt: nil, format: PamClockFormat.minutesSeconds
        )
        XCTAssertEqual(paused.label(at: start + 99_000), "1:01")
        XCTAssertEqual(paused.nextChange(at: start + 99_000), -1)
        let deadline = PamClockSpec(
            source: PamTimeSource(startedAt: nil, offsetMs: 0, running: true),
            durationMs: nil, endsAt: start + 5_000, format: PamClockFormat.seconds
        )
        XCTAssertEqual(deadline.label(at: start + 1), "5")
        XCTAssertEqual(deadline.nextChange(at: start + 1), 999)
        XCTAssertEqual(deadline.label(at: start + 5_000), "0")
        XCTAssertEqual(deadline.nextChange(at: start + 5_000), -1)
    }

    func testProgressAndReveal() {
        let bar = PamProgressSpec(source: PamTimeSource(startedAt: start, offsetMs: 0, running: true), durationMs: 30_000)
        XCTAssertEqual(bar.fraction(at: start + 15_000), 0.5, accuracy: 1e-6)
        XCTAssertFalse(bar.moving(at: start + 30_000))
        let typed = PamRevealSpec(charMs: 55, durationMs: 0, key: "a")
        XCTAssertEqual(typed.shown(elapsedMs: 54, count: 5), 0)
        XCTAssertEqual(typed.shown(elapsedMs: 55, count: 5), 1)
        XCTAssertEqual(typed.nextChange(elapsedMs: 275, count: 5), -1)
        XCTAssertEqual(PamNativeTime.graphemeEnds("a👍🏽b"), [1, 5, 6])
    }

    func testClockLabelTicksNativelyAndStopsWhenHidden() throws {
        let window = pamTestWindow(frame: CGRect(x: 0, y: 0, width: 390, height: 844))
        defer { window.isHidden = true }
        let controller = UIViewController()
        window.rootViewController = controller
        window.makeKeyAndVisible()
        // A busy CI simulator can leave the host app's only scene in the
        // background; the binding then (correctly) never ticks.
        try XCTSkipIf(window.windowScene?.activationState == .background, "host scene is in the background")
        let route = UIView(frame: window.bounds)
        controller.view.addSubview(route)
        let label = PamTextView(frame: CGRect(x: 0, y: 100, width: 200, height: 40))
        label.text = "00:00"
        route.addSubview(label)
        PamTimeBinding.sync(
            label,
            clock: PamClockSpec(
                source: PamTimeSource(startedAt: PamNativeTime.nowMs - 5_000, offsetMs: 0, running: true),
                durationMs: nil, endsAt: nil, format: PamClockFormat.paddedMinutesSeconds
            ),
            progress: nil,
            reveal: nil
        )
        XCTAssertEqual(label.text, "00:05")
        XCTAssertTrue(label.pamTimeBinding?.isTicking == true)
        // The label ticks on its own. A loaded CI simulator may fire the next
        // tick late (or skip a second), so assert that it advanced.
        // Run-loop slices as long as the ones these timers passed with before (50 ms).
        pamSpin(until: { label.text != "00:05" }, timeout: 6, step: 0.05)
        if label.text == "00:05", window.windowScene?.activationState == .background {
            // The host scene went to the background mid-test: the binding
            // (correctly) stopped and waits for the screen; it cannot tick.
            PamTimeBinding.clear(label)
            throw XCTSkip("host scene went to the background before the first tick")
        }
        // It advanced past the start; a stalled CI simulator can deliver the
        // first tick many seconds late (00:23 was seen), so no upper bound.
        let shownSeconds = (label.text ?? "").split(separator: ":").compactMap { Int($0) }
        XCTAssertTrue(
            shownSeconds.count == 2 && shownSeconds[0] * 60 + shownSeconds[1] > 5,
            "clock stayed at \(label.text ?? "nil") (scene: \(pamSceneState(window)), "
                + "ticking: \(label.pamTimeBinding?.isTicking == true), waiting: \(label.pamTimeBinding?.isWaiting == true))"
        )
        // A covered route: the next tick (at most a second away, later on a
        // loaded simulator) finds it hidden and stops.
        route.isHidden = true
        let shown = label.text
        pamSpin(until: { label.pamTimeBinding?.isTicking != true }, timeout: 4, step: 0.05)
        XCTAssertFalse(label.pamTimeBinding?.isTicking == true)
        XCTAssertTrue(label.pamTimeBinding?.isWaiting == true)
        XCTAssertEqual(label.text, shown, "a covered clock does not redraw")
        route.isHidden = false
        label.pamTimeBinding?.wake()
        XCTAssertTrue(label.pamTimeBinding?.isTicking == true)
        PamTimeBinding.clear(label)
        XCTAssertEqual(label.text, "00:00")
        XCTAssertNil(label.pamTimeBinding)
    }

    func testFillAddedToAShownScreenTakesItsWidthOnLayout() throws {
        PamMotionPolicy.reduceMotionOverride = false
        let window = pamTestWindow(frame: CGRect(x: 0, y: 0, width: 390, height: 844))
        defer { window.isHidden = true }
        let controller = UIViewController()
        window.rootViewController = controller
        window.makeKeyAndVisible()
        try XCTSkipIf(window.windowScene?.activationState == .background, "host scene is in the background")
        let renderer = PamRenderer(hostView: controller.view) { _, _, _ in }
        renderer.commit([[
            .create(NodeSpec(id: 1, parent: 0, index: 0, kind: .screen, properties: [:])),
            .create(NodeSpec(id: 2, parent: 1, index: 0, kind: .view,
                properties: [PamConstants.backgroundColor: .integer(0xFF202020)])),
            .layout(id: 1, frame: Frame(x: 0, y: 0, width: 390, height: 844)),
            .layout(id: 2, frame: Frame(x: 0, y: 100, width: 390, height: 200)),
            .setRoot(1),
        ]])
        // The case of #1008 needs a screen that is already shown: until the
        // root's entry ends (hidden or transparent ancestor), a new fill
        // waits and takes its width when it is woken, with or without the fix.
        let track = try XCTUnwrap(controller.view.viewWithTag(2))
        pamSpin(until: { track.window != nil && !PamRouteCoverage.isCovered(track) }, timeout: 5, step: 0.02)
        try XCTSkipIf(window.windowScene?.activationState == .background, "host scene went to the background")
        XCTAssertFalse(PamRouteCoverage.isCovered(track), "the screen was never shown (scene: \(pamSceneState(window)))")
        // Added to the shown screen, the fill is bound before its layout
        // (width 0). Board #1008: its first tick came after half its
        // duration (3 s here), and its shift, worked out for width 0, left
        // it scaled about its centre. 6 s over 300 pt is under 33 ms a
        // point at any screen scale, so the fill ticks on the display link.
        renderer.commit([[
            .create(NodeSpec(id: 3, parent: 2, index: 0, kind: .view, properties: [
                PamConstants.backgroundColor: .integer(0xFFFF0000),
                PamConstants.progressStartedAt: .integer(PamNativeTime.nowMs - 3_000),
                PamConstants.progressDurationMs: .integer(6_000),
            ])),
            .layout(id: 3, frame: Frame(x: 0, y: 0, width: 300, height: 8)),
        ]])
        let fill = try XCTUnwrap(controller.view.viewWithTag(3))
        let binding = try XCTUnwrap(fill.pamTimeBinding)
        let fraction = fill.transform.a
        XCTAssertGreaterThan(fraction, 0.45)
        XCTAssertLessThan(fraction, 0.95)
        XCTAssertEqual(fill.transform.tx, -(1 - fraction) * 300 / 2, accuracy: 0.5, "the fill grows from its leading edge")
        XCTAssertTrue(
            binding.ticksEveryFrame,
            "a 300 pt fill of 6 s moves every frame from the start (ticking: \(binding.isTicking), "
                + "waiting: \(binding.isWaiting), scale: \(fill.contentScaleFactor), scene: \(pamSceneState(window)))"
        )
        renderer.commit([[.update(id: 3, key: PamConstants.progressRunning, value: .flag(false))]])
        XCTAssertFalse(binding.isTicking)
        PamTimeBinding.clear(fill)
    }

    func testRevealClipsUntilComplete() {
        PamMotionPolicy.reduceMotionOverride = false
        let window = pamTestWindow(frame: CGRect(x: 0, y: 0, width: 390, height: 844))
        defer { window.isHidden = true }
        let controller = UIViewController()
        window.rootViewController = controller
        window.makeKeyAndVisible()
        let label = PamTextView(frame: CGRect(x: 0, y: 100, width: 300, height: 40))
        label.text = "Hello"
        controller.view.addSubview(label)
        PamTimeBinding.sync(label, clock: nil, progress: nil, reveal: PamRevealSpec(charMs: 40, durationMs: 0, key: "a"))
        XCTAssertEqual(label.revealEnd, 0)
        // 5 characters at 40 ms: done after 200 ms, later on a loaded simulator.
        pamSpin(until: { label.revealEnd == -1 }, timeout: 4, step: 0.05)
        XCTAssertEqual(label.revealEnd, -1, "reveal stopped at \(label.revealEnd) (scene: \(pamSceneState(window)))")
        XCTAssertFalse(label.pamTimeBinding?.isTicking == true)
    }
}
