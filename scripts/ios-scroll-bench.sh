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
#   scripts/ios-scroll-bench.sh run <A.app> <B.app> [rounds=8] [swipes=16]
#       Installs and launches A and B alternately (ABBA order), each launch
#       with `-PamBenchScroll <swipes>`, and prints the medians.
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
        -derivedDataPath "${derived}" ONLY_ACTIVE_ARCH=YES CODE_SIGNING_ALLOWED=NO \
        SWIFT_ACTIVE_COMPILATION_CONDITIONS=PAM_BENCH build) >"${derived}.log" 2>&1 \
        || { tail -40 "${derived}.log"; die "xcodebuild failed (${derived}.log)"; }
    app=$(find "${derived}/Build/Products/Release-iphonesimulator" -maxdepth 1 -name '*.app' | head -1)
    [ -n "${app}" ] || die "Xcode produced no .app"
    exe="${app}/$(plist "${app}" CFBundleExecutable)"
    grep -q '\[PamBench\] scroll' "${exe}" \
        || die "PamBenchScroll is not in ${exe}: PAM_BENCH did not reach the PamNative package"
    rm -rf "${out}"
    cp -R "${app}" "${out}"
    rm -rf "${derived}"
    echo "built ${out}: $(nm "${exe}" | grep -c ' T _pam_') _pam_ symbols, $(strings "${exe}" | grep -c '\.rs$' || true) .rs strings"
}

median() { sort -n | awk '{v[NR]=$1} END {if (NR == 0) print "-"; else if (NR % 2) print v[(NR+1)/2]; else print (v[NR/2]+v[NR/2+1])/2}'; }

run() {
    local a=$1 b=$2 rounds=${3:-8} swipes=${4:-16} id results order app line round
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
            sleep 3
            line=$(bounded 300 xcrun simctl launch --console-pty --terminate-running-process \
                "${udid}" "${id}" -PamBenchScroll "${swipes}" 2>&1 | tr -d '\r' | grep '\[PamBench\] scroll' | tail -1 || true)
            case "${line}" in
                *cpuMs=*) ;;
                *) die "round ${round} ${which}: no result (${line:-app printed nothing})" ;;
            esac
            echo "round ${round} ${which}: ${line#*\[PamBench\] }"
            echo "${which} $(sed -E 's/.*frames=([0-9]+) cpuMs=([0-9.]+) wallMs=([0-9]+).*/\1 \2 \3/' <<<"${line}")" >>"${results}"
            sleep 5
        done
    done
    for which in A B; do
        app=${a}; [ "${which}" = B ] && app=${b}
        printf '%s %s: n=%s cpuMs median %s, frames median %s, wallMs median %s\n' "${which}" "$(basename "${app}")" \
            "$(grep -c "^${which} " "${results}")" \
            "$(awk -v w="${which}" '$1 == w {print $3}' "${results}" | median)" \
            "$(awk -v w="${which}" '$1 == w {print $2}' "${results}" | median)" \
            "$(awk -v w="${which}" '$1 == w {print $4}' "${results}" | median)"
    done
    rm -f "${results}"
}

case "${1:-}" in
    build) [ $# -ge 3 ] || die "usage: build <project> <out.app> [engine.xcframework]"; shift; build "$@" ;;
    run) [ $# -ge 3 ] || die "usage: run <A.app> <B.app> [rounds] [swipes]"; shift; run "$@" ;;
    *) die "usage: $0 build <project> <out.app> [engine.xcframework] | run <A.app> <B.app> [rounds=8] [swipes=16]" ;;
esac
