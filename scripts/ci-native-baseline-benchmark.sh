#!/usr/bin/env bash
# usage: scripts/ci-native-baseline-benchmark.sh build|measure|report [results-dir]
#
# PAM Native against a platform-native app on benchmarks/mobile/contract.json
# (board #706). Both apps run the same macrobenchmark class
# (android/macrobenchmark PamNativeBenchmark) on the same emulator, one after
# the other:
#   - PAM:    examples/showcase, prepared by pam-native (benchmark build, R8);
#   - native: benchmarks/baseline/android :contract (Compose + Material 3, R8).
#
#   build    photos, showcase prepare, both apps and their test APKs, and the
#            native app's dependency tree (it must not contain PAM);
#   measure  inside the emulator: both benchmarks, reports in results-dir,
#            then idleMemory again with the memory detail (rooted adb);
#   report   compare.py --pam --native, plus the stream updates and the
#            emulator, into results-dir/comparison.md (and the job summary),
#            idle_memory.py (where the idle RAM goes; #732) into
#            results-dir/idle-memory.md, stages.py --pam (time per stream
#            update, by stage; #730) into results-dir/stages.md and startup.py
#            (the cold-start path to the first full frame; #731) into
#            results-dir/startup.md (first launch) and startup-installed.md
#            (a later launch), appended to the summary.
#
# An emulator measures proportions, not absolute device numbers.
set -euo pipefail

root=$(cd "$(dirname "$0")/.." && pwd)
results=${2:-"$root/build/native-baseline"}
showcase="$root/examples/showcase"
baseline="$root/benchmarks/baseline/android"
pam_android="$showcase/.pam-native/android"
gradle_args=(
  --no-daemon
  -Pandroid.testInstrumentationRunnerArguments.androidx.benchmark.suppressErrors=EMULATOR
  -Pandroid.testInstrumentationRunnerArguments.pamContractScenarios=all
  -Pandroid.testInstrumentationRunnerArguments.class=dev.pam.nativeapp.benchmark.PamNativeBenchmark
)

require_benchmark_class() {
  local apk=$1/macrobenchmark/build/outputs/apk/benchmark/macrobenchmark-benchmark.apk
  if ! unzip -p "$apk" 'classes*.dex' | grep -aq 'Ldev/pam/nativeapp/benchmark/PamNativeBenchmark;'; then
    echo "$apk has no PamNativeBenchmark class: the macrobenchmark would run zero tests." >&2
    exit 1
  fi
}

build() {
  # The photos are deterministic for one Pillow version (seeded drawing, JPEG
  # quality 85): pin it so both apps and every run decode the same bytes.
  local venv=${RUNNER_TEMP:-/tmp}/native-baseline-photos
  python3 -m venv "$venv"
  "$venv/bin/pip" install --quiet 'pillow==13.0.0'
  "$venv/bin/python" -I "$root/benchmarks/mount-scenarios/generate-photos.py" "$showcase/assets/photos"
  "$venv/bin/python" -I "$root/benchmarks/mount-scenarios/generate-photos.py" "$baseline/contract/build/contract-photos/photos"
  composer install --working-dir="$showcase" --no-interaction --prefer-dist --no-progress
  PAM_HOME="$root" PAM_NATIVE_HOME="$root" php "$root/packages/native/bin/pam-native" prepare "$showcase"
  "$root/scripts/ci-gradle-retry.sh" "$pam_android/gradlew" -p "$pam_android" "${gradle_args[@]}" \
    :app:assembleBenchmark :macrobenchmark:assembleBenchmark
  "$root/scripts/ci-gradle-retry.sh" "$root/android/gradlew" -p "$baseline" "${gradle_args[@]}" \
    :contract:assembleBenchmark :macrobenchmark:assembleBenchmark
  # A test APK without the benchmark class still "passes" with zero tests.
  require_benchmark_class "$pam_android"
  require_benchmark_class "$baseline"
  mkdir -p "$results"
  "$root/android/gradlew" -p "$baseline" --no-daemon -q :contract:dependencies \
    --configuration benchmarkRuntimeClasspath > "$results/native-dependencies.txt"
  if grep -Eiq 'dev\.pam|pushinbr|pam-native' "$results/native-dependencies.txt"; then
    echo "The platform-native app depends on PAM:" >&2
    grep -Ei 'dev\.pam|pushinbr|pam-native' "$results/native-dependencies.txt" >&2
    exit 1
  fi
}

collect() {
  local project=$1 target=$2
  rm -rf "$target"
  mkdir -p "$target"
  cp -R "$project/macrobenchmark/build/outputs/connected_android_test_additional_output/." "$target/" \
    || echo "No benchmark output in $project" >&2
  cp -R "$project/macrobenchmark/build/outputs/androidTest-results/connected/." "$target/" 2>/dev/null || true
}

measure() {
  # contract.json deviceRequirements: airplane mode, no animation shortcuts.
  adb shell cmd connectivity airplane-mode enable || true
  adb shell settings put global hide_error_dialogs 1
  local started
  started=$(date +%s)
  # A failed test still leaves the other scenarios' reports and traces: keep
  # them in the artifact, measure the other app, and fail at the end.
  local failed=0
  "$pam_android/gradlew" -p "$pam_android" "${gradle_args[@]}" :macrobenchmark:connectedBenchmarkAndroidTest \
    || failed=1
  collect "$pam_android" "$results/pam"
  echo "pam=$(( $(date +%s) - started ))" > "$results/durations.txt"
  started=$(date +%s)
  "$root/android/gradlew" -p "$baseline" "${gradle_args[@]}" :macrobenchmark:connectedBenchmarkAndroidTest \
    || failed=1
  collect "$baseline" "$results/native"
  echo "native=$(( $(date +%s) - started ))" >> "$results/durations.txt"
  idle_memory_detail || failed=1
  adb shell getprop ro.build.fingerprint > "$results/device.txt"
  adb shell getprop ro.product.cpu.abi >> "$results/device.txt"
  echo "cpus=$(adb shell nproc | tr -d '\r')" >> "$results/device.txt"
  return "$failed"
}

# idleMemory again, with pamIdleMemoryDetail=true: smaps, meminfo and a heap
# dump at the idle point (board #732). /proc/<pid>/smaps of another app needs
# a rooted adb (google_apis images allow it). Separate from the runs above,
# which stay unrooted: as root, Macrobenchmark drops the page cache before
# each cold start and the startup numbers would no longer compare.
idle_memory_detail() {
  local detail=("${gradle_args[@]/%PamNativeBenchmark/PamNativeBenchmark#idleMemory}")
  detail+=(-Pandroid.testInstrumentationRunnerArguments.pamIdleMemoryDetail=true)
  local failed=0
  adb root
  adb wait-for-device
  if [[ $(adb shell id -u) != 0 ]]; then
    echo "adb root did not take: no smaps for the idle memory breakdown." >&2
    return 1
  fi
  "$pam_android/gradlew" -p "$pam_android" "${detail[@]}" :macrobenchmark:connectedBenchmarkAndroidTest \
    || failed=1
  collect "$pam_android" "$results/pam-idle-memory"
  "$root/android/gradlew" -p "$baseline" "${detail[@]}" :macrobenchmark:connectedBenchmarkAndroidTest \
    || failed=1
  collect "$baseline" "$results/native-idle-memory"
  adb unroot || true
  adb wait-for-device
  return "$failed"
}

report() {
  python3 "$root/benchmarks/mobile/compare.py" \
    --pam "$results/pam" --native "$results/native" --output "$results/comparison.md"
  {
    echo
    echo "## Run"
    echo
    echo "- Emulator: \`$(head -1 "$results/device.txt")\` ($(sed -n 2p "$results/device.txt"), $(sed -n 3p "$results/device.txt"))"
    echo "- Benchmark time in seconds: $(tr '\n' ' ' < "$results/durations.txt")"
    echo "- Native app dependencies: \`native-dependencies.txt\` in the artifact (no PAM package)."
  } >> "$results/comparison.md"
  python3 "$root/benchmarks/mobile/idle_memory.py" \
    --pam "$results/pam-idle-memory" --native "$results/native-idle-memory" \
    --output "$results/idle-memory.md" --json "$results/idle-memory.json"
  python3 "$root/benchmarks/mobile/stages.py" --pam "$results/pam" --output "$results/stages.md"
  python3 "$root/benchmarks/mobile/startup.py" \
    --pam "$results/pam" --native "$results/native" --output "$results/startup.md"
  python3 "$root/benchmarks/mobile/startup.py" --scenario coldStartupInstalled \
    --pam "$results/pam" --native "$results/native" --output "$results/startup-installed.md"
  local reports=(comparison idle-memory stages startup startup-installed)
  if [[ -n ${GITHUB_STEP_SUMMARY:-} ]]; then
    for report in "${reports[@]}"; do cat "$results/$report.md"; done >> "$GITHUB_STEP_SUMMARY"
  fi
  for report in "${reports[@]}"; do cat "$results/$report.md"; done
}

case ${1:-} in
  build) build ;;
  measure) measure ;;
  report) report ;;
  *) echo "usage: $0 build|measure|report [results-dir]" >&2; exit 64 ;;
esac
