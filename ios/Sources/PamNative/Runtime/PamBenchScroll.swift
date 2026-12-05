#if PAM_BENCH && os(iOS)
import Darwin
import UIKit

/// Defined in the bridge of bench builds only (`PAM_BENCH=1`).
@_silgen_name("pam_native_bench_engine_time")
private func pam_native_bench_engine_time(_ out: UnsafeMutablePointer<Int64>)

/// Scroll benchmark, compiled only into bench builds
/// (`SWIFT_ACTIVE_COMPILATION_CONDITIONS=PAM_BENCH`): launched with
/// `-PamBenchScroll <swipes>`, the app waits for its first screen to settle,
/// drives `<swipes>` fling-like swipes on the first virtualized list (half
/// down, half back up; one offset per display frame, so the list virtualizes
/// and mounts rows as under a finger), logs the process CPU time they cost
/// (`[PamBench] scroll ... cpuMs=`) and exits. No XCTest or UI automation runs
/// in the process, so the CPU is the app's own. Driver:
/// `scripts/ios-scroll-bench.sh`.
///
/// The same line carries the first frame time (`firstFrameMs`, process start
/// to the first commit), the memory footprint after the swipes
/// (`footprintMb`, `peakMb`) and, with `-PamBenchReload <n>`, `<n>` in-process
/// reloads of the entry script (the hot reload path without the network):
/// median request-to-commit time (`reloadMs`) and the CPU of the reloads
/// (`reloadCpuMs`).
/// With `-PamBenchLaunch` the app instead logs one `[PamBench] launch` line at
/// its first frame and exits: `firstFrameMs`, `preMainMs` (process start to
/// static initializers, which covers loading the executable and the engine
/// linked into it) and the engine time on the way there, measured in the
/// bridge (`pam_native_bench_engine_time`): `engineInitMs` (engine creation
/// and setup), `engineCommitMs` (commits, relayouts and remounts, host text
/// measurement included), `measureMs` (that host text measurement) and
/// `engineMs` (init + commit - measurement: the engine's own time).
final class PamBenchScroll: NSObject {
    private static var running: PamBenchScroll?

    static func startIfRequested(runtime: PamRuntime, firstFrameMs: Int?) {
        guard running == nil else { return }
        let arguments = ProcessInfo.processInfo.arguments
        if arguments.contains("-PamBenchLaunch") {
            var times = [Int64](repeating: -1, count: 4)
            pam_native_bench_engine_time(&times)
            let ms = { (nanos: Int64) in Double(nanos) / 1_000_000 }
            let line = String(
                format: "[PamBench] launch firstFrameMs=%ld preMainMs=%.2f engineInitMs=%.3f engineCommitMs=%.3f measureMs=%.3f engineMs=%.3f",
                firstFrameMs ?? -1, Double(times[0]) / 1_000, ms(times[1]), ms(times[2]), ms(times[3]),
                ms(times[1] + times[2] - times[3])
            )
            NSLog("%@", line)
            print(line)
            fflush(stdout)
            DispatchQueue.main.asyncAfter(deadline: .now() + 0.5) { exit(0) }
            return
        }
        guard let flag = arguments.firstIndex(of: "-PamBenchScroll"),
              flag + 1 < arguments.count, let swipes = Int(arguments[flag + 1]), swipes > 0 else { return }
        var reloads = 0
        if let reloadFlag = arguments.firstIndex(of: "-PamBenchReload"), reloadFlag + 1 < arguments.count {
            reloads = max(0, Int(arguments[reloadFlag + 1]) ?? 0)
        }
        let bench = PamBenchScroll(swipes: swipes, reloads: reloads, runtime: runtime, firstFrameMs: firstFrameMs ?? -1)
        running = bench
        DispatchQueue.main.asyncAfter(deadline: .now() + 3) { bench.begin() }
    }

    /// Main thread, after every renderer commit.
    static func didCommit() {
        running?.committed()
    }

    private let swipes: Int
    private let reloads: Int
    private weak var runtime: PamRuntime?
    private let firstFrameMs: Int
    private var scrollLine = ""
    private var reloadTimes: [Double] = []
    private var reloadCpu: Double = 0
    private var reloadStart: CFTimeInterval = 0
    private var reloadCpuStart: Double = 0
    private var awaitingReloadCommit = false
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

    private init(swipes: Int, reloads: Int, runtime: PamRuntime, firstFrameMs: Int) {
        self.swipes = swipes
        self.reloads = reloads
        self.runtime = runtime
        self.firstFrameMs = firstFrameMs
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
        let memory = Self.footprintMegabytes()
        scrollLine = String(
            format: "[PamBench] scroll swipes=%ld frames=%ld cpuMs=%.1f wallMs=%.0f firstFrameMs=%ld footprintMb=%.2f peakMb=%.2f",
            swipes, frames, cpu, wall, firstFrameMs, memory.current, memory.peak
        )
        guard reloads > 0 else { return report(scrollLine) }
        DispatchQueue.main.asyncAfter(deadline: .now() + 1) { [weak self] in self?.nextReload() }
    }

    private func nextReload() {
        guard reloadTimes.count < reloads, let runtime else {
            let sorted = reloadTimes.sorted()
            let median = sorted.isEmpty ? -1 : (sorted.count % 2 == 1
                ? sorted[sorted.count / 2]
                : (sorted[sorted.count / 2 - 1] + sorted[sorted.count / 2]) / 2)
            return report(scrollLine + String(format: " reloads=%ld reloadMs=%.1f reloadCpuMs=%.1f", reloadTimes.count, median, reloadCpu))
        }
        reloadCpuStart = Self.processCpuMilliseconds()
        reloadStart = CACurrentMediaTime()
        awaitingReloadCommit = true
        guard runtime.benchReload() else {
            return report("[PamBench] scroll failed: the runtime has no entry to reload")
        }
        // A reload that never commits fails the round instead of hanging it.
        let expected = reloadTimes.count
        DispatchQueue.main.asyncAfter(deadline: .now() + 30) { [weak self] in
            guard let self, self.awaitingReloadCommit, self.reloadTimes.count == expected else { return }
            self.report("[PamBench] scroll failed: reload \(expected + 1) did not commit in 30 s")
        }
    }

    private func committed() {
        guard awaitingReloadCommit else { return }
        awaitingReloadCommit = false
        reloadTimes.append((CACurrentMediaTime() - reloadStart) * 1000)
        // The CPU window keeps the layout and mounts that follow the commit.
        DispatchQueue.main.asyncAfter(deadline: .now() + 0.8) { [weak self] in
            guard let self else { return }
            self.reloadCpu += Self.processCpuMilliseconds() - self.reloadCpuStart
            DispatchQueue.main.asyncAfter(deadline: .now() + 0.4) { [weak self] in self?.nextReload() }
        }
    }

    private func report(_ line: String) {
        NSLog("%@", line)
        // `simctl launch --console-pty` (scripts/ios-scroll-bench.sh) reads stdout.
        print(line)
        fflush(stdout)
        DispatchQueue.main.asyncAfter(deadline: .now() + 0.5) { exit(0) }
    }

    /// `phys_footprint` (what Xcode and jetsam count) and its peak, in MiB.
    private static func footprintMegabytes() -> (current: Double, peak: Double) {
        var info = task_vm_info_data_t()
        var count = mach_msg_type_number_t(MemoryLayout<task_vm_info_data_t>.size / MemoryLayout<integer_t>.size)
        let result = withUnsafeMutablePointer(to: &info) {
            $0.withMemoryRebound(to: integer_t.self, capacity: Int(count)) {
                task_info(mach_task_self_, task_flavor_t(TASK_VM_INFO), $0, &count)
            }
        }
        guard result == KERN_SUCCESS else { return (-1, -1) }
        return (Double(info.phys_footprint) / 1_048_576, Double(info.ledger_phys_footprint_peak) / 1_048_576)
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
