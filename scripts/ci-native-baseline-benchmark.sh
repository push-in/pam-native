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
#            then idleMemory again with the memory detail (rooted adb), then
#            coldStartupOtaActive of the PAM app (an OTA update staged with
#            rooted adb; #875);
#   report   compare.py --pam --native, plus the stream updates and the
#            emulator, into results-dir/comparison.md (and the job summary),
#            idle_memory.py (where the idle RAM goes; #732) into
#            results-dir/idle-memory.md, idle_cpu.py (which threads use the
#            CPU of the idle screen; #1076) into results-dir/idle-cpu.md,
#            stages.py --pam (time per stream update, by stage; #730) into
#            results-dir/stages.md and startup.py
#            (the cold-start path to the first full frame; #731) into
#            results-dir/startup.md (first launch), startup-installed.md
#            (a later launch) and startup-ota.md (a later launch with an OTA
#            update active), and scroll_frames.py (what the slow frames of
#            the two scrolls were spent on; #1138) into
#            results-dir/scroll-frames-images.md and scroll-frames-list.md,
#            appended to the summary. Each report's title ends with the
#            emulator's vCPU count (device.txt). Fails, after writing every
#            report, when the idle Pss Total of PAM is more than the #702
#            target (native + 15 MB) above the native app's (#1179).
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
  ota_active || failed=1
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

# coldStartupOtaActive (board #875): a later cold start with an OTA update
# active. The update is the release the app extracted itself, packed again
# (benchmarks/mobile/ota_bundle.py) and installed in files/pam/updates as
# UpdateSlotManager::activate() leaves it, so only the host's OTA path
# differs from coldStartupInstalled. Installing it in the app's private
# directory needs a rooted adb; the measured launches run unrooted, like the
# others (as root, Macrobenchmark would drop the page cache before each one).
# Gradle reinstalls the app with its data (install -r) and here leaves it
# installed after the run, so the update is still there to check.
ota_active() {
  local package=dev.pam.showcase
  local data=/data/user/0/$package/files/pam
  local staged=${RUNNER_TEMP:-/tmp}/pam-ota-active
  local run=("${gradle_args[@]/%PamNativeBenchmark/PamNativeBenchmark#coldStartupOtaActive}")
  run+=(
    -Pandroid.testInstrumentationRunnerArguments.pamOtaActive=true
    -Pandroid.injected.androidTest.leaveApksInstalledAfterRun=true
  )
  local apks activity release version digest failed=0
  apks=("$pam_android"/app/build/outputs/apk/benchmark/*.apk)
  if [[ ${#apks[@]} != 1 || ! -f ${apks[0]} ]]; then
    echo "Expected one benchmark APK of the PAM app, found: ${apks[*]}" >&2
    return 1
  fi
  rm -rf "$staged"
  mkdir -p "$staged"
  adb install -r "${apks[0]}"
  adb shell pm clear "$package"
  activity=$(adb shell cmd package resolve-activity --brief -c android.intent.category.LAUNCHER "$package" | tail -1 | tr -d '\r')
  adb shell am start -W -n "$activity"
  sleep 2
  adb shell am force-stop "$package"
  adb root
  adb wait-for-device
  if [[ $(adb shell id -u | tr -d '\r') != 0 ]]; then
    echo "adb root did not take: no OTA update for coldStartupOtaActive." >&2
    return 1
  fi
  release=$(adb shell "ls -d $data/releases/*/" | tr -d '\r')
  version=$(basename "$release")
  if [[ $(wc -l <<< "$release") != 1 || $release != "$data/releases/$version/" || ! $version =~ ^[A-Za-z0-9._-]+$ ]]; then
    echo "Expected one extracted release in $data/releases, found: $release" >&2
    adb unroot || true
    return 1
  fi
  adb pull "$data/releases/$version" "$staged/"
  read -r digest _ < <(python3 -I "$root/benchmarks/mobile/ota_bundle.py" "$staged/$version" "$staged/update") || true
  if [[ ! ${digest:-} =~ ^[a-f0-9]{64}$ ]]; then
    echo "Could not pack $data/releases/$version as an OTA update." >&2
    adb unroot || true
    return 1
  fi
  adb push "$staged/update/active.bundle" "$staged/update/active.json" /data/local/tmp/
  # Owner and SELinux label of the app's own files, as if the app wrote them.
  adb shell "set -e; owner=\$(stat -c %u:%g $data); mkdir -p $data/updates
    mv /data/local/tmp/active.bundle /data/local/tmp/active.json $data/updates/
    chown -R \$owner $data/updates; chmod 700 $data/updates; chmod 600 $data/updates/active.*
    restorecon -R $data/updates"
  adb unroot || true
  adb wait-for-device
  "$pam_android/gradlew" -p "$pam_android" "${run[@]}" :macrobenchmark:connectedBenchmarkAndroidTest \
    || failed=1
  collect "$pam_android" "$results/pam-ota"
  # Measured only if the host ran the update: verified (not quarantined as
  # failed.bundle) and extracted to its slot, which the first launch did.
  adb root
  adb wait-for-device
  if ! adb shell "test -f $data/updates/active.bundle && test ! -e $data/updates/failed.bundle \
      && test -f $data/ota-releases/$digest/.pam-release"; then
    echo "The OTA update $digest did not run: coldStartupOtaActive measured the store bundle." >&2
    adb shell "ls -la $data/updates $data/ota-releases" >&2 || true
    failed=1
  fi
  adb unroot || true
  adb wait-for-device
  adb uninstall "$package" || true
  return "$failed"
}

report() {
  local target_missed=0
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
  # Idle memory is the one #702 target the emulator measures without noise
  # (Pss Total within ~100 KiB between runs of the same code): over the
  # target, the job fails once the other reports are written.
  python3 "$root/benchmarks/mobile/idle_memory.py" \
    --pam "$results/pam-idle-memory" --native "$results/native-idle-memory" \
    --output "$results/idle-memory.md" --json "$results/idle-memory.json" \
    --fail-above-target || target_missed=1
  python3 "$root/benchmarks/mobile/idle_cpu.py" \
    --pam "$results/pam" --native "$results/native" \
    --output "$results/idle-cpu.md" --json "$results/idle-cpu.json"
  python3 "$root/benchmarks/mobile/stages.py" --pam "$results/pam" --output "$results/stages.md"
  python3 "$root/benchmarks/mobile/startup.py" \
    --pam "$results/pam" --native "$results/native" --output "$results/startup.md"
  python3 "$root/benchmarks/mobile/startup.py" --scenario coldStartupInstalled \
    --pam "$results/pam" --native "$results/native" --output "$results/startup-installed.md"
  python3 "$root/benchmarks/mobile/startup.py" --scenario coldStartupOtaActive \
    --native-scenario coldStartupInstalled \
    --pam "$results/pam-ota" --native "$results/native" --output "$results/startup-ota.md"
  python3 "$root/benchmarks/mobile/scroll_frames.py" --scenario listWithImages \
    --pam "$results/pam" --native "$results/native" \
    --output "$results/scroll-frames-images.md" --json "$results/scroll-frames-images.json"
  python3 "$root/benchmarks/mobile/scroll_frames.py" --scenario virtualizedListScroll \
    --pam "$results/pam" --native "$results/native" \
    --output "$results/scroll-frames-list.md" --json "$results/scroll-frames-list.json"
  local reports=(comparison idle-memory idle-cpu stages startup startup-installed startup-ota
    scroll-frames-images scroll-frames-list)
  # Numbers from emulators with different vCPU counts do not compare (ADR
  # 0047): every report's title says which one measured it.
  local cpus
  cpus=$(sed -n 's/^cpus=\([0-9][0-9]*\)$/\1/p' "$results/device.txt")
  if [[ -n $cpus ]]; then
    for report in "${reports[@]}"; do
      sed -i "0,/^#/s/^\(#\{1,\} .*\)$/\1 ($cpus vCPUs)/" "$results/$report.md"
    done
  fi
  if [[ -n ${GITHUB_STEP_SUMMARY:-} ]]; then
    for report in "${reports[@]}"; do cat "$results/$report.md"; done >> "$GITHUB_STEP_SUMMARY"
  fi
  for report in "${reports[@]}"; do cat "$results/$report.md"; done
  return "$target_missed"
}

case ${1:-} in
  build) build ;;
  measure) measure ;;
  report) report ;;
  *) echo "usage: $0 build|measure|report [results-dir]" >&2; exit 64 ;;
esac
