- Benchmarks: an iOS platform-native baseline. `benchmarks/ios-native-baseline`
  holds the showcase's gallery, lab and 10,000-row list in plain UIKit and
  XCTest UI tests that measure it and the showcase on one simulator
  (launch, launch to content, 30 property patches, scroll hitch ratio, idle
  memory). The simulator records no hitch signposts, so the scroll test
  injects a `CADisplayLink` frame probe (`Probe/FrameProbe.m`, the same
  binary into both apps, nothing in the runtime) and reports its hitch time
  ratio as an XCTest metric. `scripts/ci-ios-native-baseline-benchmark.sh
  build|run|report` runs both apps in ABBA order, and `xcresult_metrics.py`
  turns the XCTest metrics into reports for `compare.py --native`. A contract
  can now choose the statistics of that table (`statistics`; the iOS one adds
  P90) and list metrics compared only when both reports have them
  (`optionalMetrics`; the device-only scroll signposts).
