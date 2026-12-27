# iOS platform-native baseline

PAM Native against a plain UIKit app on the scenarios of
`benchmarks/mobile/contract.json`, on one iOS simulator (board #725, phase 0
of #702). The Android counterpart is `benchmarks/baseline/android`.

- `App/ContractApp.swift`: the showcase's gallery (launch screen), lab and
  10,000-row list in UIKit (Swift, no SwiftUI, no PAM), with the contract's
  accessibility labels. Keep it in step with `examples/showcase` and the
  Compose `:contract` app.
- `UITests/ContractBenchmarkTests.swift`: one XCTest per scenario, measured
  with Apple's metrics. `TEST_RUNNER_PAM_BENCH_BUNDLE` names the installed
  app, so the same test bundle drives the showcase (`dev.pam.showcase`) and
  the UIKit app (`dev.pam.bench.contract`).
- `contract.json`: which XCTest metric each scenario reports. Ids, iterations
  and payloads are those of the mobile contract (`test_xcresult_metrics.py`
  checks it, and that the Swift constants match).
- `xcresult_metrics.py`: turns `xcrun xcresulttool get test-results metrics`
  JSON into the report format `benchmarks/mobile/compare.py` reads. Each
  contract metric belongs to the test in the table below; every result
  bundle of that test must hold the contract's iterations of it, or the
  conversion fails and prints what XCTest recorded in that bundle (display
  name, unit, identifier, run count). A metric matches on its display name,
  with or without a qualifier in parentheses, or on its XCTest identifier.
  `--describe <files>` prints the same listing for any metrics file.

| Scenario | Test | Metrics |
| --- | --- | --- |
| `coldStartup` | `testColdStartup` | `launchDurationMs`: `XCTApplicationLaunchMetric(waitUntilResponsive: true)`, 10 launches |
| `coldStartup` | `testColdStartupToContent` | `timeToFullDisplayMs`: `XCTClockMetric` from `launch()` to the launch screen's lab button, 10 launches |
| `propertyPatches` | `testPropertyPatches` | `clockMs`, `cpuTimeMs`, `memoryPeakPhysicalKb` (the lab's resident memory, peak) and `memoryPhysicalDeltaKb` (what the 30 presses added) of 30 counter presses on a coordinate resolved before the measure, 5 iterations |
| `virtualizedListScroll` | `testVirtualizedListScroll` | `frameProbeHitchTimeRatioMsPerS` (the frame probe below) and `cpuTimeMs` of 6 fast flings, 5 iterations; on a device also `hitchTimeRatioMsPerS` (UIKit scroll signposts, `XCTOSSignpostMetric.scrollingAndDecelerationMetric`) |
| `idleMemory` | `testIdleMemory` | `memoryPeakPhysicalKb` of the launch screen in the 5 s after its content showed, 5 cold launches |

A simulator records only the duration of the scroll signposts: hitch time
ratio, hitch count and frame rate need a physical device. So the scroll test
measures frames inside the app. `Probe/FrameProbe.m` is a small library the
script builds for the simulator; `FrameProbeMetric` (in the UI tests) loads
it into the measured app with `DYLD_INSERT_LIBRARIES`, the same binary into
both apps, and starts and stops it around each iteration with the Darwin
notifications `dev.pam.bench.frames.start` and `.stop`. While started, a
`CADisplayLink` on the main run loop counts every callback that comes more
than half a frame after the previous callback's `targetTimestamp` as a
hitch, of that delay; the ratio is the hitches' total over the window, in ms
per s, as XCTest defines it. A late callback is a main thread that missed a
frame (a commit hitch); a frame committed on time and drawn late by the
render server is not seen. Each measured iteration is its own numbered
window: the UI test waits for the probe to acknowledge both its start and its
stop, so no window spans two iterations. The probe writes one JSON per
iteration to `results/probe` (the script prints them in the log), and the
metric reports them to XCTest (`(frame probe)` display names,
`dev.pam.bench.frameProbe.*` identifiers). An iteration the probe does not
answer fails the test. The probe also follows the scroll view
labeled `benchmark-large-list` (a `UITableView` in the UIKit app, the
showcase's `PamVirtualListView`) and reports how far it moved
(`frameProbeScrollDistancePt`); an iteration whose swipes did not move it
fails, so a swipe that missed the list never reads as a smooth, cheap scroll.
The JSON also carries the list's state at the start of the window (`scrollView`:
how many shown scroll views carry the label and how many a hidden or
transparent ancestor keeps out of sight, class, frame, accessibility
frame, content size, insets, whether scrolling and touches are on, what a touch
at its center hits) and how many frames it spent tracking, dragging or
decelerating, so a failed iteration says why the list did not move.
Neither app's sources nor the PAM
runtime contain the probe. `optionalMetrics` in `contract.json` are compared
when both reports carry them, and never required.

The PAM app's first frame is its splash, before PHP draws: `launchDurationMs`
alone would stop there, so `timeToFullDisplayMs` waits for the content, like
Android's `timeToFullDisplay`. Both apps pay the same XCUITest query
overhead in it. The PHP state stream and the photo list
(`phpStateStream`, `listWithImages`) are not in this baseline yet.

## Run

macOS with Xcode, PHP 8.5 and Composer:

```bash
scripts/ci-ios-native-baseline-benchmark.sh build results    # engine, both apps, UI test runner
scripts/ci-ios-native-baseline-benchmark.sh run results 2    # ABBA: PAM, native, native, PAM
scripts/ci-ios-native-baseline-benchmark.sh report results   # results/comparison.md
```

`build` also builds the frame probe, and fails when the UIKit app links PAM
or PHP. `run` reinstalls the app
before each test, so no test starts on a screen another one left (the
showcase's Router restores its persisted stack), and keeps every result
bundle in `results/xcresult` and its metrics in `results/metrics`
(`<app>-r<round>-<test>.json`), and logs every metric each test recorded. A
failed test fails the step after the other runs finished. `report` converts
both apps before it fails, so one log shows what each lacks, then writes
`results/pam.json` and `results/native.json` and runs
`compare.py --contract benchmarks/ios-native-baseline/contract.json`, which
prints the median, P90 and maximum of each metric and PAM ÷ native.

A simulator runs on the Mac's CPU and GPU: read the ratio between the two
apps, not the absolute values. Device numbers come from a physical iPhone.

Tests: `python3 -m unittest benchmarks/ios-native-baseline/test_xcresult_metrics.py`.
`fixtures/xcresulttool-metrics.json` follows the `xcresulttool` metrics
schema (`testIdentifier`, `testRuns[].metrics[]` with `displayName`,
`unitOfMeasurement` and `measurements`).
