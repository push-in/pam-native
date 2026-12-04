#if PAM_BENCH && os(iOS)
import Darwin
import UIKit

/// Scroll benchmark, compiled only into bench builds
/// (`SWIFT_ACTIVE_COMPILATION_CONDITIONS=PAM_BENCH`): launched with
/// `-PamBenchScroll <swipes>`, the app waits for its first screen to settle,
/// drives `<swipes>` fling-like swipes on the first virtualized list (half
/// down, half back up; one offset per display frame, so the list virtualizes
/// and mounts rows as under a finger), logs the process CPU time they cost
/// (`[PamBench] scroll ... cpuMs=`) and exits. No XCTest or UI automation runs
/// in the process, so the CPU is the app's own. Driver:
/// `scripts/ios-scroll-bench.sh`.
final class PamBenchScroll: NSObject {
    private static var running: PamBenchScroll?

    static func startIfRequested() {
        guard running == nil else { return }
        let arguments = ProcessInfo.processInfo.arguments
        guard let flag = arguments.firstIndex(of: "-PamBenchScroll"),
              flag + 1 < arguments.count, let swipes = Int(arguments[flag + 1]), swipes > 0 else { return }
        let bench = PamBenchScroll(swipes: swipes)
        running = bench
        DispatchQueue.main.asyncAfter(deadline: .now() + 3) { bench.begin() }
    }

    private let swipes: Int
    private weak var scrollView: UIScrollView?
    private var link: CADisplayLink?
    private var swipe = 0
    private var swipeStart: CFTimeInterval = 0
    private var fromY: CGFloat = 0
    private var toY: CGFloat = 0
    private var frames = 0
    private var cpuStart: Double = 0
    private var wallStart: CFTimeInterval = 0
    /// One swipe: an ease-out fling of 1.5 viewports, then a short rest.
    private let flingSeconds: CFTimeInterval = 0.6
    private let restSeconds: CFTimeInterval = 0.2

    private init(swipes: Int) {
        self.swipes = swipes
    }

    private func begin() {
        let windows = UIApplication.shared.connectedScenes
            .compactMap { $0 as? UIWindowScene }
            .flatMap(\.windows)
        guard let list = windows.lazy.compactMap({ Self.firstList(in: $0) }).first else {
            NSLog("[PamBench] scroll failed: no PamVirtualListView on screen")
            print("[PamBench] scroll failed: no PamVirtualListView on screen")
            fflush(stdout)
            exit(2)
        }
        scrollView = list
        cpuStart = Self.processCpuMilliseconds()
        wallStart = CACurrentMediaTime()
        startSwipe(at: wallStart)
        let link = CADisplayLink(target: self, selector: #selector(step(_:)))
        link.add(to: .main, forMode: .common)
        self.link = link
    }

    private static func firstList(in view: UIView) -> UIScrollView? {
        if let list = view as? PamVirtualListView, !list.isHidden, list.window != nil { return list }
        for child in view.subviews {
            if let list = firstList(in: child) { return list }
        }
        return nil
    }

    private func startSwipe(at time: CFTimeInterval) {
        guard let scrollView else { return }
        swipeStart = time
        let minY = -scrollView.adjustedContentInset.top
        let maxY = max(minY, scrollView.contentSize.height + scrollView.adjustedContentInset.bottom - scrollView.bounds.height)
        let distance = scrollView.bounds.height * 1.5
        fromY = scrollView.contentOffset.y
        toY = swipe < (swipes + 1) / 2 ? min(maxY, fromY + distance) : max(minY, fromY - distance)
    }

    @objc private func step(_ link: CADisplayLink) {
        guard let scrollView else { return finish() }
        frames += 1
        let elapsed = link.timestamp - swipeStart
        if elapsed < flingSeconds {
            let t = CGFloat(elapsed / flingSeconds)
            let eased = 1 - pow(1 - t, 3)
            scrollView.contentOffset.y = fromY + (toY - fromY) * eased
            return
        }
        scrollView.contentOffset.y = toY
        if elapsed < flingSeconds + restSeconds { return }
        swipe += 1
        if swipe >= swipes { return finish() }
        startSwipe(at: link.timestamp)
    }

    private func finish() {
        link?.invalidate()
        link = nil
        let cpu = Self.processCpuMilliseconds() - cpuStart
        let wall = (CACurrentMediaTime() - wallStart) * 1000
        let line = String(format: "[PamBench] scroll swipes=%ld frames=%ld cpuMs=%.1f wallMs=%.0f", swipes, frames, cpu, wall)
        NSLog("%@", line)
        // `simctl launch --console-pty` (scripts/ios-scroll-bench.sh) reads stdout.
        print(line)
        fflush(stdout)
        DispatchQueue.main.asyncAfter(deadline: .now() + 0.5) { exit(0) }
    }

    /// User plus system CPU time of the whole process (every thread).
    private static func processCpuMilliseconds() -> Double {
        var usage = rusage()
        getrusage(RUSAGE_SELF, &usage)
        let user = Double(usage.ru_utime.tv_sec) * 1000 + Double(usage.ru_utime.tv_usec) / 1000
        let system = Double(usage.ru_stime.tv_sec) * 1000 + Double(usage.ru_stime.tv_usec) / 1000
        return user + system
    }
}
#endif
