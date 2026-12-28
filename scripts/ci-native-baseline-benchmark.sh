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
#            then idleMemory again with the memory detail and a heapprofd
#            profile of each app's idle native heap (rooted adb), then
#            coldStartupOtaActive of the PAM app (an OTA update staged with
#            rooted adb; #875);
#   report   compare.py --pam --native, plus the stream updates and the
#            emulator, into results-dir/comparison.md (and the job summary),
#            idle_memory.py (where the idle RAM goes; #732) into
#            results-dir/idle-memory.md, native_heap.py (who holds the idle
#            native heap; #1225) into results-dir/native-heap.md, idle_cpu.py (which threads use the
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
  local started app order
  # Each app's suite takes ~15 min, and the emulator's host speed drifts within
  # a job: the suite that runs first can get a faster host for all of its
  # scenarios (board #1403). NATIVE_BASELINE_ORDER picks which one goes first;
  # the order is recorded next to the durations.
  order=${NATIVE_BASELINE_ORDER:-native pam}
  if [[ $order != "pam native" && $order != "native pam" ]]; then
    echo "NATIVE_BASELINE_ORDER must be \"pam native\" or \"native pam\", not \"$order\"." >&2
    return 1
  fi
  echo "order=${order/ /,}" > "$results/durations.txt"
  # A failed test still leaves the other scenarios' reports and traces: keep
  # them in the artifact, measure the other app, and fail at the end.
  local failed=0
  for app in $order; do
    started=$(date +%s)
    if [[ $app == pam ]]; then
      "$pam_android/gradlew" -p "$pam_android" "${gradle_args[@]}" :macrobenchmark:connectedBenchmarkAndroidTest \
        || failed=1
      collect "$pam_android" "$results/pam"
    else
      "$root/android/gradlew" -p "$baseline" "${gradle_args[@]}" :macrobenchmark:connectedBenchmarkAndroidTest \
        || failed=1
      collect "$baseline" "$results/native"
    fi
    echo "$app=$(( $(date +%s) - started ))" >> "$results/durations.txt"
  done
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
  native_heap_profiles
  adb unroot || true
  adb wait-for-device
  return "$failed"
}

# Who holds the native malloc memory at the idle point (board #1225): one
# heapprofd recording per app, from a cold launch to 5 s after its first frame
# (the idle point of idleMemory), stopped there so the unreleased allocations
# are what the app holds. Runs under the rooted adb of idle_memory_detail. A
# diagnostic: a failure leaves a warning and a missing.txt with the cause,
# which the report quotes, but does not fail the job.
native_heap_profiles() {
  local app name package module out config trace pid activity apks
  # connectedBenchmarkAndroidTest uninstalls the app when it ends: install the
  # benchmark APK again and launch it once, so the profiled launch is a later
  # cold start (release already extracted), like the idleMemory iterations.
  for app in "pam:dev.pam.showcase:$pam_android/app" "native:dev.pam.bench.contract:$baseline/contract"; do
    IFS=: read -r name package module <<< "$app"
    out=$results/$name-native-heap
    trace=/data/misc/perfetto-traces/native-heap-$name.pftrace
    rm -rf "$out"
    mkdir -p "$out"
    apks=("$module"/build/outputs/apk/benchmark/*.apk)
    if [[ ${#apks[@]} != 1 || ! -f ${apks[0]} ]]; then
      native_heap_missing "$out" "expected one benchmark APK in $module, found: ${apks[*]}"
      continue
    fi
    if ! adb install -r "${apks[0]}" > /dev/null; then
      native_heap_missing "$out" "adb install of $(basename "${apks[0]}") failed"
      continue
    fi
    activity=$(adb shell cmd package resolve-activity --brief -c android.intent.category.LAUNCHER "$package" | tail -1 | tr -d '\r')
    adb shell am start -W -n "$activity" > /dev/null
    sleep 2
    config="buffers { size_kb: 65536 fill_policy: DISCARD }
data_sources { config { name: \"android.heapprofd\" heapprofd_config {
  process_cmdline: \"$package\" sampling_interval_bytes: 4096
  shmem_size_bytes: 8388608 block_client: true } } }
duration_ms: 60000"
    adb shell am force-stop "$package"
    adb shell rm -f "$trace"
    # --background-wait returns once heapprofd is set up, so the launch below
    # is profiled from the start of the process.
    pid=$(adb shell "echo '$config' | perfetto --txt -c - -o $trace --background-wait" | tr -d '\r' | tail -1) || true
    if [[ ! $pid =~ ^[0-9]+$ ]]; then
      native_heap_missing "$out" "perfetto did not start for $package ($pid)"
      continue
    fi
    adb shell am start -W -n "$activity" > /dev/null
    sleep 5
    adb shell kill -TERM "$pid" || true
    for _ in $(seq 60); do
      adb shell "kill -0 $pid 2> /dev/null" || break
      sleep 1
    done
    adb shell am force-stop "$package"
    if ! adb pull "$trace" "$out/heap.pftrace" > /dev/null; then
      native_heap_missing "$out" "no trace to pull for $package"
    fi
    adb shell rm -f "$trace"
  done
}

native_heap_missing() {
  echo "::warning::native heap profile: $2"
  echo "$2" > "$1/missing.txt"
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

# The Perfetto release the AndroidX traces are read with (v59.1), for
# native_heap.py; pinned by the sha256 of its linux-amd64.zip. The zip stores
# trace_processor_shell without the executable bit (mode 0644).
perfetto_version=v59.1
perfetto_sha256=7deb8c2572c6ae7ec80cd719d388041079827b0c44a1659694d5d88faa4f501e

# native-heap.md (board #1225) from the heapprofd traces of measure, the
# engine's frames named with the unstripped libraries of the build. A
# diagnostic: whatever fails, the report says so and the job goes on.
native_heap_report() {
  local tools=${RUNNER_TEMP:-/tmp}/perfetto-$perfetto_version symbolizer
  if [[ ! -x $tools/linux-amd64/trace_processor_shell ]]; then
    mkdir -p "$tools"
    if ! curl -fsSL --retry 3 -o "$tools/linux-amd64.zip" \
        "https://github.com/google/perfetto/releases/download/$perfetto_version/linux-amd64.zip" \
      || ! echo "$perfetto_sha256  $tools/linux-amd64.zip" | sha256sum -c --quiet \
      || ! unzip -q -o "$tools/linux-amd64.zip" linux-amd64/trace_processor_shell -d "$tools" \
      || ! chmod +x "$tools/linux-amd64/trace_processor_shell"; then
      printf '# Native heap at the idle point, PAM Native vs native\n\nNo Perfetto %s trace_processor (download or sha256 failed).\n' \
        "$perfetto_version" > "$results/native-heap.md"
      return 0
    fi
  fi
  symbolizer=$(compgen -G "${ANDROID_HOME:-${ANDROID_SDK_ROOT:-/nonexistent}}/ndk/*/toolchains/llvm/prebuilt/linux-x86_64/bin/llvm-symbolizer" | tail -1) || true
  python3 "$root/benchmarks/mobile/native_heap.py" \
    --pam "$results/pam-native-heap" --native "$results/native-native-heap" \
    --trace-processor "$tools/linux-amd64/trace_processor_shell" \
    ${symbolizer:+--symbolizer "$symbolizer"} --symbols "$pam_android/app/build/intermediates" \
    --output "$results/native-heap.md" --json "$results/native-heap.json" \
    || printf '# Native heap at the idle point, PAM Native vs native\n\nnative_heap.py failed: see the report log.\n' \
      > "$results/native-heap.md"
}

report() {
  local target_missed=0 compared=0
  # Numbers from emulators with different vCPU counts do not compare (ADR
  # 0047): every report's title says which one measured it.
  local cpus
  cpus=$(sed -n 's/^cpus=\([0-9][0-9]*\)$/\1/p' "$results/device.txt")
  # The #702 goals are set at 4 vCPUs. There, a PHP state stream that shows a
  # new state on fewer frames than the native app (board #1313) fails the job
  # once the other reports are written; fewer vCPUs are a stress pass that
  # only reports.
  local new_state_gate=()
  if [[ -n $cpus ]] && ((cpus >= 4)); then
    new_state_gate=(--fail-below-new-state-ratio)
  fi
  python3 "$root/benchmarks/mobile/compare.py" \
    --pam "$results/pam" --native "$results/native" --output "$results/comparison.md" \
    "${new_state_gate[@]}" || compared=$?
  # 3: the report is written and only the new-state floor was missed.
  if ((compared == 3)); then
    target_missed=1
  elif ((compared != 0)); then
    return "$compared"
  fi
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
  native_heap_report
  local reports=(comparison idle-memory native-heap idle-cpu stages startup startup-installed startup-ota
    scroll-frames-images scroll-frames-list)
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
