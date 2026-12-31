#!/usr/bin/env bash
# iOS scroll CPU benchmark without XCTest or UI automation (macOS, Xcode, one
# booted simulator). The app scrolls itself (PamBenchScroll.swift, compiled
# only with SWIFT_ACTIVE_COMPILATION_CONDITIONS=PAM_BENCH) and logs the
# process CPU time of the swipes, so nothing else in the process costs CPU.
#
#   scripts/ios-scroll-bench.sh build <project> <out.app> [PamNativeEngine.xcframework]
#       ios:prepare the project with this checkout's PHP CLI, optionally swap
#       the engine xcframework (e.g. the published Rust one), then build a
#       Release simulator app for the booted simulator with PAM_BENCH.
#   scripts/ios-scroll-bench.sh run <A.app> <B.app> [rounds=8] [swipes=16] [reloads=6]
#       Installs and launches A and B alternately (ABBA order), each launch
#       with `-PamBenchScroll <swipes> -PamBenchReload <reloads>`, and prints
#       the medians of every metric of the `[PamBench]` line (scroll CPU,
#       first frame, memory footprint, in-process reload) plus the size of
#       each app executable.
#   scripts/ios-scroll-bench.sh launch <A.app> <B.app> [pairs=48]
#       First frame only: <pairs> A/B pairs in ABBA order, each launch after
#       an install and an unmeasured warm-up launch, with `-PamBenchLaunch`.
#       Prints the medians, the engine time on the first-frame path, and the
#       paired bootstrap 95% CI (10,000 resamples of the pairs, fixed seed)
#       of median(A) - median(B) for firstFrameMs and engineMs.
#   scripts/ios-scroll-bench.sh hot-reload <project> [edits=8] [engine.xcframework]
#       Runs `ios:dev` on the booted simulator (optionally with another engine
#       xcframework), saves `<edits>` edits of the entry script and prints
#       what the CLI reports for each: the device's reload time and the
#       change-to-screen total (which includes the /reloaded report, so a
#       report stuck behind the /status long poll shows up as ~20 s).
#
# The first screen must show a virtualized list: for the pam-native-ui
# showcase, copy it and start on the list screen
# (sed -i '' "s/initial: 'catalog'/initial: 'lists'/" index.php).
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
cli=(php "${root}/packages/native/bin/pam-native")

die() { echo "ios-scroll-bench: $*" >&2; exit 1; }
[ "$(uname -s)" = Darwin ] || die "needs macOS with Xcode"
booted() {
    xcrun simctl list devices booted | grep -Eo '[0-9A-F]{8}(-[0-9A-F]{4}){3}-[0-9A-F]{12}' | head -1
}
udid=$(booted)
[ -n "${udid}" ] || die "boot one simulator first (xcrun simctl boot <device>)"
plist() { /usr/libexec/PlistBuddy -c "Print :$2" "$1/Info.plist"; }
# Bounded wait for a command (macOS has no timeout(1)).
bounded() { perl -e 'alarm shift; exec @ARGV or die' "$@"; }

build() {
    local project out engine workspace derived app exe
    project=$(cd "$1" && pwd)
    out=$2
    engine=${3:-}
    "${cli[@]}" ios:prepare "${project}"
    workspace="${project}/.pam-native/ios/App"
    if [ -n "${engine}" ]; then
        [ -d "${engine}" ] || die "no xcframework at ${engine}"
        rm -rf "${workspace}/Runtime/PamNativeEngine.xcframework"
        cp -R "${engine}" "${workspace}/Runtime/PamNativeEngine.xcframework"
    fi
    derived=$(mktemp -d)
    (cd "${workspace}" && xcodebuild -project PamNativeApp.xcodeproj -scheme PamNativeApp \
        -configuration Release -destination "platform=iOS Simulator,id=${udid}" \
        -derivedDataPath "${derived}" ONLY_ACTIVE_ARCH=YES CODE_SIGNING_ALLOWED=NO ENABLE_CODE_COVERAGE=NO CLANG_COVERAGE_MAPPING=NO \
        SWIFT_ACTIVE_COMPILATION_CONDITIONS=PAM_BENCH 'GCC_PREPROCESSOR_DEFINITIONS=$(inherited) PAM_BENCH=1' \
        build) >"${derived}.log" 2>&1 \
        || { tail -40 "${derived}.log"; die "xcodebuild failed (${derived}.log)"; }
    app=$(find "${derived}/Build/Products/Release-iphonesimulator" -maxdepth 1 -name '*.app' | head -1)
    [ -n "${app}" ] || die "Xcode produced no .app"
    exe="${app}/$(plist "${app}" CFBundleExecutable)"
    grep -q '\[PamBench\] scroll' "${exe}" \
        || die "PamBenchScroll is not in ${exe}: PAM_BENCH did not reach the PamNative package"
    grep -q '\[PamBench\] launch' "${exe}" \
        || die "the launch benchmark is not in ${exe}"
    rm -rf "${out}"
    cp -R "${app}" "${out}"
    rm -rf "${derived}"
    echo "built ${out}: $(nm "${exe}" | grep -c ' T _pam_') _pam_ symbols, $(strings "${exe}" | grep -c '\.rs$' || true) .rs strings"
}

median() { sort -n | awk '{v[NR]=$1} END {if (NR == 0) print "-"; else if (NR % 2) print v[(NR+1)/2]; else print (v[NR/2]+v[NR/2+1])/2}'; }

run() {
    local a=$1 b=$2 rounds=${3:-8} swipes=${4:-16} reloads=${5:-6} id results order app line round key
    [ "${rounds}" -ge 8 ] || die "use at least 8 rounds"
    id=$(plist "${a}" CFBundleIdentifier)
    [ "$(plist "${b}" CFBundleIdentifier)" = "${id}" ] || die "A and B must share a bundle id"
    results=$(mktemp)
    for round in $(seq 1 "${rounds}"); do
        if [ $((round % 2)) = 1 ]; then order="A B"; else order="B A"; fi
        for which in ${order}; do
            app=${a}; [ "${which}" = B ] && app=${b}
            xcrun simctl terminate "${udid}" "${id}" >/dev/null 2>&1 || true
            xcrun simctl uninstall "${udid}" "${id}" >/dev/null 2>&1 || true
            xcrun simctl install "${udid}" "${app}"
            # One unmeasured launch first: the first launch after an install
            # also pays for the system's first look at the new binary, which
            # is noise for both apps; firstFrameMs is the second launch.
            xcrun simctl launch "${udid}" "${id}" >/dev/null
            sleep 6
            xcrun simctl terminate "${udid}" "${id}" >/dev/null 2>&1 || true
            sleep 3
            line=$(bounded 300 xcrun simctl launch --console-pty --terminate-running-process \
                "${udid}" "${id}" -PamBenchScroll "${swipes}" -PamBenchReload "${reloads}" 2>&1 | tr -d '\r' | grep '\[PamBench\] scroll' | tail -1 || true)
            case "${line}" in
                *cpuMs=*) ;;
                *) die "round ${round} ${which}: no result (${line:-app printed nothing})" ;;
            esac
            echo "round ${round} ${which}: ${line#*\[PamBench\] }"
            # One "<A|B> <key> <value>" row per metric of the line.
            tr ' ' '\n' <<<"${line#*\[PamBench\] scroll }" | awk -F= -v w="${which}" 'NF == 2 {print w, $1, $2}' >>"${results}"
            sleep 5
        done
    done
    for which in A B; do
        app=${a}; [ "${which}" = B ] && app=${b}
        printf '%s %s: n=%s executableBytes=%s' "${which}" "$(basename "${app}")" \
            "$(awk -v w="${which}" '$1 == w && $2 == "cpuMs"' "${results}" | wc -l | tr -d ' ')" \
            "$(stat -f %z "${app}/$(plist "${app}" CFBundleExecutable)")"
        for key in cpuMs frames wallMs firstFrameMs footprintMb peakMb reloadMs reloadCpuMs; do
            # median/mean
            printf ' %s=%s/%s' "${key}" \
                "$(awk -v w="${which}" -v k="${key}" '$1 == w && $2 == k {print $3}' "${results}" | median)" \
                "$(awk -v w="${which}" -v k="${key}" '$1 == w && $2 == k {s += $3; n++} END {if (n) printf "%.2f", s / n; else print "-"}' "${results}")"
        done
        printf '\n'
    done
    rm -f "${results}"
}

# One measured launch (after install and a warm-up launch); prints the line.
launch_once() {
    local app=$1 id=$2 line
    xcrun simctl terminate "${udid}" "${id}" >/dev/null 2>&1 || true
    xcrun simctl uninstall "${udid}" "${id}" >/dev/null 2>&1 || true
    xcrun simctl install "${udid}" "${app}"
    xcrun simctl launch "${udid}" "${id}" >/dev/null
    sleep 6
    xcrun simctl terminate "${udid}" "${id}" >/dev/null 2>&1 || true
    sleep 3
    line=$(bounded 120 xcrun simctl launch --console-pty --terminate-running-process \
        "${udid}" "${id}" -PamBenchLaunch 2>&1 | tr -d '\r' | grep '\[PamBench\] launch' | tail -1 || true)
    case "${line}" in
        *engineMs=*) echo "${line#*\[PamBench\] launch }" ;;
        *) die "no launch result (${line:-app printed nothing})" ;;
    esac
}

launch() {
    local a=$1 b=$2 pairs=${3:-48} id results pair order which app line
    [ "${pairs}" -ge 8 ] || die "use at least 8 pairs"
    id=$(plist "${a}" CFBundleIdentifier)
    [ "$(plist "${b}" CFBundleIdentifier)" = "${id}" ] || die "A and B must share a bundle id"
    results=$(mktemp)
    for pair in $(seq 1 "${pairs}"); do
        if [ $((pair % 2)) = 1 ]; then order="A B"; else order="B A"; fi
        for which in ${order}; do
            app=${a}; [ "${which}" = B ] && app=${b}
            line=$(launch_once "${app}" "${id}")
            echo "pair ${pair} ${which}: ${line}"
            echo "${pair} ${which} ${line}" >>"${results}"
            sleep 3
        done
    done
    python3 - "${results}" <<'PY'
import random
import statistics
import sys

pairs = {}
for row in open(sys.argv[1]):
    pair, which, *fields = row.split()
    pairs.setdefault(int(pair), {})[which] = {k: float(v) for k, v in (f.split("=") for f in fields)}
pairs = [p for _, p in sorted(pairs.items()) if "A" in p and "B" in p]
random.seed(20261205)
for key in ("firstFrameMs", "preMainMs", "engineInitMs", "engineCommitMs", "measureMs", "engineMs"):
    a = [p["A"][key] for p in pairs]
    b = [p["B"][key] for p in pairs]
    observed = statistics.median(a) - statistics.median(b)
    diffs = []
    for _ in range(10000):
        sample = [random.randrange(len(pairs)) for _ in pairs]
        diffs.append(statistics.median(a[i] for i in sample) - statistics.median(b[i] for i in sample))
    diffs.sort()
    low, high = diffs[249], diffs[9749]
    better = sum(1 for x, y in zip(a, b) if x < y)
    print(f"launch {key}: n={len(pairs)} A median={statistics.median(a):.3f} B median={statistics.median(b):.3f} "
          f"diff(A-B)={observed:+.3f} CI95=[{low:+.3f}, {high:+.3f}] A better in {better}/{len(pairs)} pairs")
PY
    rm -f "${results}"
}

# `ios:dev` with <edits> saves of the entry script; prints the CLI's reload lines.
hot_reload() {
    local project=$1 edits=${2:-8} engine=${3:-} cache log pid entry marker key i before line
    project=$(cd "${project}" && pwd)
    entry="${project}/index.php"
    cache=$(mktemp -d)
    if [ -n "${engine}" ]; then
        # ios:dev takes the engine whose marker matches these sources: give
        # the other engine this checkout's marker.
        marker=$(cat "${PAM_NATIVE_ENGINE_CACHE:?set PAM_NATIVE_ENGINE_CACHE to the engine cache of this checkout}"/ios/*/PamNativeEngine.xcframework/pam-native-engine-version)
        key=$(basename "$(dirname "$(ls -d "${PAM_NATIVE_ENGINE_CACHE}"/ios/*/PamNativeEngine.xcframework | head -1)")")
        mkdir -p "${cache}/ios/${key}"
        cp -R "${engine}" "${cache}/ios/${key}/PamNativeEngine.xcframework"
        printf '%s\n' "${marker}" >"${cache}/ios/${key}/PamNativeEngine.xcframework/pam-native-engine-version"
        cp -R "${PAM_NATIVE_ENGINE_CACHE}/ios-runtime" "${cache}/ios-runtime" 2>/dev/null || true
    else
        cache=${PAM_NATIVE_ENGINE_CACHE:-${cache}}
    fi
    log=$(mktemp)
    cp "${entry}" "${log}.entry"
    PAM_NATIVE_ENGINE_CACHE=${cache} "${cli[@]}" ios:dev "${project}" >"${log}" 2>&1 &
    pid=$!
    cleanup_dev() {
        kill "${pid}" 2>/dev/null || true
        wait "${pid}" 2>/dev/null || true
        cp "${log}.entry" "${entry}"
    }
    trap cleanup_dev EXIT
    # Build, install and launch, then the app's first /status poll.
    for i in $(seq 1 900); do
        grep -q 'sync: indexed' "${log}" && break
        kill -0 "${pid}" 2>/dev/null || { cat "${log}"; die "ios:dev exited"; }
        sleep 1
    done
    grep -q 'sync: indexed' "${log}" || { tail -40 "${log}"; die "ios:dev did not start"; }
    sleep 15
    for i in $(seq 1 "${edits}"); do
        before=$(grep -c ' reload ' "${log}" || true)
        printf '\n// pam bench hot reload edit %s\n' "${i}" >>"${entry}"
        for _ in $(seq 1 60); do
            [ "$(grep -c ' reload ' "${log}" || true)" -gt "${before}" ] && break
            sleep 1
        done
        line=$(grep ' reload ' "${log}" | tail -1)
        [ "$(grep -c ' reload ' "${log}" || true)" -gt "${before}" ] || { tail -40 "${log}"; die "edit ${i}: no reload report in 60 s"; }
        echo "edit ${i}: ${line}"
        sleep 3
    done
    trap - EXIT
    cleanup_dev
    grep ' reload ' "${log}" | sed -nE 's/.*updated in ([0-9]+) ms.*change to screen ([0-9]+) ms.*/\1 \2/p' >"${log}.ms"
    printf 'hot reload %s: n=%s deviceMs=%s changeToScreenMs=%s\n' "${engine:-checkout engine}" \
        "$(wc -l <"${log}.ms" | tr -d ' ')" \
        "$(awk '{print $1}' "${log}.ms" | median)" "$(awk '{print $2}' "${log}.ms" | median)"
    rm -f "${log}" "${log}.entry" "${log}.ms"
}

case "${1:-}" in
    build) [ $# -ge 3 ] || die "usage: build <project> <out.app> [engine.xcframework]"; shift; build "$@" ;;
    run) [ $# -ge 3 ] || die "usage: run <A.app> <B.app> [rounds] [swipes] [reloads]"; shift; run "$@" ;;
    launch) [ $# -ge 3 ] || die "usage: launch <A.app> <B.app> [pairs]"; shift; launch "$@" ;;
    hot-reload) [ $# -ge 2 ] || die "usage: hot-reload <project> [edits] [engine.xcframework]"; shift; hot_reload "$@" ;;
    *) die "usage: $0 build <project> <out.app> [engine.xcframework] | run <A.app> <B.app> [rounds=8] [swipes=16] [reloads=6] | hot-reload <project> [edits=8] [engine.xcframework]" ;;
esac
