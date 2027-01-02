#!/usr/bin/env bash
# usage: scripts/ci-ios-native-baseline-benchmark.sh build|run|report [results-dir] [rounds]
#
# PAM Native against a plain UIKit app on benchmarks/mobile/contract.json, on
# iOS (board #725). The same XCTest UI tests
# (benchmarks/ios-native-baseline/UITests) measure both apps on one
# simulator:
#   - PAM:    examples/showcase, ios:prepare with this checkout's engine and
#             SDK, Release build;
#   - native: benchmarks/ios-native-baseline (UIKit, no PAM), Release build.
#
#   build    the iOS engine of this checkout, the showcase app and the UIKit
#            app with its UI test runner, and the frame probe
#            (benchmarks/ios-native-baseline/Probe/FrameProbe.m) the scroll
#            test injects into both apps; refuses a native app that links PAM;
#   run      on one simulator, every scenario of both apps in ABBA order
#            (rounds of A B / B A, default 2), each test after a reinstall so
#            no app starts from a screen a previous test left; the XCTest
#            metrics of each run go to results-dir/metrics;
#   report   xcresult_metrics.py per app, then compare.py --native with the
#            iOS contract into results-dir/comparison.md (and the job summary).
#
# A simulator measures proportions, not device numbers. macOS with Xcode only.
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
results=${2:-"$root/build/ios-native-baseline"}
rounds=${3:-2}
showcase="$root/examples/showcase"
baseline="$root/benchmarks/ios-native-baseline"
php=${PAM_NATIVE_PHP:-php}
pam_bundle=dev.pam.showcase
native_bundle=dev.pam.bench.contract
tests=(testColdStartup testColdStartupToContent testIdleMemory testPropertyPatches testVirtualizedListScroll)

die() { echo "ios-native-baseline: $*" >&2; exit 1; }

require_macos() {
  [[ $(uname -s) == Darwin ]] || die "needs macOS with Xcode"
}

build() {
  require_macos
  local products="$results/build" derived version zip key app exe
  rm -rf "$products"
  mkdir -p "$products"
  composer install --working-dir="$showcase" --no-interaction --prefer-dist --no-progress
  # The engine of this checkout, where ios:prepare looks it up.
  export PAM_NATIVE_ENGINE_CACHE="$products/engines"
  # shellcheck disable=SC2016 # PHP code, not shell
  version=$("$php" -r 'require $argv[1]; echo Pam\Native\Protocol::SDK_VERSION;' "$root/packages/native/src/Protocol.php")
  zip=$("$root/scripts/build-ios-engine.sh" "$version" "$products/engine" | tail -1)
  key=$(basename "$zip" .zip)
  key=${key#pam-native-ios-engine-}
  mkdir -p "$PAM_NATIVE_ENGINE_CACHE/ios/$key"
  unzip -q "$zip" -d "$PAM_NATIVE_ENGINE_CACHE/ios/$key"
  PAM_HOME="$root" PAM_NATIVE_HOME="$root" "$php" "$root/packages/native/bin/pam-native" ios:prepare "$showcase"

  derived="$products/pam"
  (cd "$showcase/.pam-native/ios/App" && xcodebuild -project PamNativeApp.xcodeproj -scheme PamNativeApp \
    -configuration Release -destination 'generic/platform=iOS Simulator' \
    -derivedDataPath "$derived" CODE_SIGNING_ALLOWED=NO build) > "$products/pam-xcodebuild.log" 2>&1 \
    || { tail -60 "$products/pam-xcodebuild.log"; die "the showcase did not build"; }
  app=$(find "$derived/Build/Products/Release-iphonesimulator" -maxdepth 1 -name '*.app' | head -1)
  [[ -n $app ]] || die "Xcode produced no showcase .app"
  rm -rf "$products/PamShowcase.app"
  cp -R "$app" "$products/PamShowcase.app"
  [[ $(/usr/libexec/PlistBuddy -c 'Print :CFBundleIdentifier' "$products/PamShowcase.app/Info.plist") == "$pam_bundle" ]] \
    || die "the showcase is not $pam_bundle"

  (cd "$baseline" && xcodebuild -project ContractBaseline.xcodeproj -scheme ContractBenchmarkUITests \
    -configuration Release -destination 'generic/platform=iOS Simulator' \
    -derivedDataPath "$products/native" build-for-testing) > "$products/native-xcodebuild.log" 2>&1 \
    || { tail -60 "$products/native-xcodebuild.log"; die "the UIKit app or its UI tests did not build"; }
  app="$products/native/Build/Products/Release-iphonesimulator/ContractBaseline.app"
  [[ -d $app ]] || die "Xcode produced no ContractBaseline.app"
  # The baseline must not carry any part of PAM (engine, PHP, SDK).
  exe="$app/ContractBaseline"
  if otool -L "$exe" | tail -n +2 | grep -Eiq 'pam|php' || nm "$exe" | grep -Eq ' _(pam|php|zend)_'; then
    die "the UIKit app links PAM or PHP: $(otool -L "$exe" | tr '\n' ' ')"
  fi
  # The frame probe the scroll test injects into both apps (the simulator
  # records no hitch signposts): one binary for PAM and native.
  xcrun --sdk iphonesimulator clang -dynamiclib -fobjc-arc -O2 -Wall -Werror \
    -arch arm64 -arch x86_64 -mios-simulator-version-min=15.0 \
    -framework Foundation -framework CoreGraphics -framework QuartzCore -framework UIKit \
    -o "$products/FrameProbe.dylib" "$baseline/Probe/FrameProbe.m"
  codesign --force --sign - "$products/FrameProbe.dylib"
  find "$products/native/Build/Products" -maxdepth 1 -name '*.xctestrun' | head -1 > "$products/xctestrun.txt"
  [[ -s "$products/xctestrun.txt" ]] || die "build-for-testing wrote no .xctestrun"
  {
    echo "showcase=$(du -sk "$products/PamShowcase.app" | cut -f1) KiB"
    echo "native=$(du -sk "$app" | cut -f1) KiB"
  } > "$results/app-sizes.txt"
}

simulator() {
  local udid
  udid=$(xcrun simctl list devices booted | grep -Eo '[0-9A-F]{8}(-[0-9A-F]{4}){3}-[0-9A-F]{12}' | head -1 || true)
  if [[ -z $udid ]]; then
    udid=$(xcrun simctl list devices available | awk -F '[()]' '/iPhone/ { print $2; exit }')
    [[ -n $udid ]] || die "no iPhone simulator available"
    xcrun simctl boot "$udid"
  fi
  xcrun simctl bootstatus "$udid" -b > /dev/null
  echo "$udid"
}

# One scenario of one app, from a fresh install (no state, no persisted
# navigation stack), into results/metrics/<app>-r<round>-<test>.json.
measure_once() {
  local udid=$1 which=$2 round=$3 test=$4 bundle app result
  if [[ $which == pam ]]; then
    bundle=$pam_bundle
    app="$results/build/PamShowcase.app"
  else
    bundle=$native_bundle
    app="$results/build/native/Build/Products/Release-iphonesimulator/ContractBaseline.app"
  fi
  xcrun simctl terminate "$udid" "$bundle" > /dev/null 2>&1 || true
  xcrun simctl uninstall "$udid" "$bundle" > /dev/null 2>&1 || true
  xcrun simctl install "$udid" "$app"
  result="$results/xcresult/$which-r$round-$test.xcresult"
  rm -rf "$result" "$results/probe"
  mkdir -p "$results/probe"
  if ! TEST_RUNNER_PAM_BENCH_BUNDLE=$bundle \
    TEST_RUNNER_PAM_BENCH_FRAME_PROBE_DYLIB="$results/build/FrameProbe.dylib" \
    TEST_RUNNER_PAM_BENCH_FRAME_PROBE_DIR="$results/probe" \
    xcodebuild test-without-building \
    -xctestrun "$(cat "$results/build/xctestrun.txt")" \
    -destination "platform=iOS Simulator,id=$udid" \
    -only-testing:"ContractBenchmarkUITests/ContractBenchmarkTests/$test" \
    -parallel-testing-enabled NO -disable-concurrent-destination-testing \
    -resultBundlePath "$result" > "$results/logs/$which-r$round-$test.log" 2>&1; then
    tail -30 "$results/logs/$which-r$round-$test.log" >&2
    probe_windows "$which" "$round" "$test" >&2
    echo "ios-native-baseline: $which $test (round $round) failed" >&2
    return 1
  fi
  xcrun xcresulttool get test-results metrics --path "$result" > "$results/metrics/$which-r$round-$test.json"
  # Every metric XCTest recorded, with its unit and run count, in the log:
  # the artifact is not always at hand when a column comes out empty.
  echo "$which r$round $test:"
  probe_windows "$which" "$round" "$test"
  python3 "$baseline/xcresult_metrics.py" --describe "$results/metrics/$which-r$round-$test.json" | sed 's/^/  /'
}

# The frame probe's JSON of every measured iteration (frames, window, hitches,
# scroll distance and the list's state), in the log: when a column looks off
# or a swipe did not scroll, this says which window and why.
probe_windows() {
  local which=$1 round=$2 test=$3 file
  for file in "$results/probe"/*.json.[0-9]*; do
    [[ -f $file && $file != *.started ]] || continue
    echo "  probe $which r$round $test #${file##*.}: $(cat "$file")"
  done
}

run() {
  require_macos
  [[ $rounds =~ ^[1-9][0-9]*$ ]] || die "rounds must be a positive number"
  local udid round order which test failed=0 started
  udid=$(simulator)
  rm -rf "$results/metrics" "$results/xcresult" "$results/logs" "$results/probe"
  mkdir -p "$results/metrics" "$results/xcresult" "$results/logs" "$results/probe"
  {
    xcodebuild -version | tr '\n' ' '
    echo
    xcrun simctl list devices booted | grep "$udid"
    xcrun simctl list runtimes | grep -i ios | tail -1
  } > "$results/device.txt"
  started=$(date +%s)
  for round in $(seq 1 "$rounds"); do
    # ABBA: odd rounds PAM first, even rounds native first.
    if (( round % 2 )); then order="pam native"; else order="native pam"; fi
    for which in $order; do
      for test in "${tests[@]}"; do
        # A failed scenario keeps the others' results in the artifact; the
        # step fails at the end, and report refuses the missing runs.
        measure_once "$udid" "$which" "$round" "$test" || failed=1
      done
    done
  done
  echo "seconds=$(( $(date +%s) - started )) rounds=$rounds" > "$results/durations.txt"
  return "$failed"
}

report() {
  local which failed=0
  # Both apps are converted before failing, so one log shows what each lacks.
  for which in pam native; do
    if ! compgen -G "$results/metrics/$which-*.json" > /dev/null; then
      echo "ios-native-baseline: no $which metrics in $results/metrics" >&2
      failed=1
      continue
    fi
    python3 "$baseline/xcresult_metrics.py" "$results/metrics/$which"-*.json --output "$results/$which.json" || failed=1
  done
  (( failed == 0 )) || die "the XCTest results do not cover the contract (see above)"
  python3 "$root/benchmarks/mobile/compare.py" --contract "$baseline/contract.json" \
    --pam "$results/pam.json" --native "$results/native.json" --output "$results/comparison.md"
  {
    echo "## Run"
    echo
    echo "- Simulator: \`$(sed -n 2p "$results/device.txt" | xargs)\`, $(sed -n 3p "$results/device.txt" | xargs)"
    echo "- Xcode: $(head -1 "$results/device.txt")"
    echo "- ABBA $(cat "$results/durations.txt" 2>/dev/null || echo 'duration unknown')"
    echo "- App sizes: $(tr '\n' ' ' < "$results/app-sizes.txt" 2>/dev/null || echo unknown)"
    echo "- \`memoryPeakPhysicalKb\` is XCTMemoryMetric's peak physical memory of the app"
    echo "  in the measured window; \`timeToFullDisplayMs\` runs from launch to the"
    echo "  launch screen's lab button, as XCUITest sees it (both apps pay the same"
    echo "  query overhead)."
  } >> "$results/comparison.md"
  if [[ -n ${GITHUB_STEP_SUMMARY:-} ]]; then
    cat "$results/comparison.md" >> "$GITHUB_STEP_SUMMARY"
  fi
  cat "$results/comparison.md"
}

case ${1:-} in
  build) mkdir -p "$results"; build ;;
  run) run ;;
  report) report ;;
  *) echo "usage: $0 build|run|report [results-dir] [rounds]" >&2; exit 64 ;;
esac
