#!/usr/bin/env bash
# usage: scripts/ci-android-launch-check.sh <apk> <application id> [log file]
# On the running emulator: installs the APK on a clean slate, opens its
# launcher activity and fails unless, 15 s later, the app's process is still
# alive, it drew its first PAM frame and no log line of its processes
# reports a native library that did not load (dlopen failed,
# UnsatisfiedLinkError), a fatal signal or a PAM Native runtime error.
#
# The APK has to embed a PAM bundle (assets/pam/manifest.sha256: see
# scripts/ci-stage-android-bundle.php): without one the app stops on the
# missing manifest before PHP runs, and a check that only looked for a live
# process passed or failed on whether the system killed the error screen
# (board #1035). Such an APK fails here before anything is installed. Any
# earlier install of the package is removed first, so no release extracted
# by another step is reused. A debug build logs "PamNativePerf: firstFrameMs="
# once PHP mounted its first screen: that line is the proof PHP ran.
#
# Lines of other processes do not count: a system process of the image may
# crash without the app being at fault. The emulator's whole log is kept in
# the log file (default
# android/app/build/outputs/launch-check/android-launch-logcat.txt) for the
# job's artifact. It stays below android/: the release's publish job merges
# every pam-native-* artifact into dist/ and attaches its top-level files.
set -euo pipefail

apk=$1
package=$2
log=${3:-android/app/build/outputs/launch-check/android-launch-logcat.txt}
mkdir -p "$(dirname "${log}")"

# The listing is read whole first: grep -q stopping early would end unzip
# with SIGPIPE, which pipefail reports as a missing entry.
entries=$(unzip -Z1 "${apk}")
if ! grep -qxF assets/pam/manifest.sha256 <<<"${entries}"; then
    echo "${apk} embeds no PAM bundle (no assets/pam/manifest.sha256): stage one with scripts/ci-stage-android-bundle.php before building it" >&2
    exit 1
fi

adb uninstall "${package}" >/dev/null 2>&1 || true
adb logcat -c
adb install "${apk}" >/dev/null
adb shell monkey -p "${package}" -c android.intent.category.LAUNCHER 1 >/dev/null
sleep 15
pid=$(adb shell pidof "${package}" | tr -d '\r' || true)
adb logcat -d -v threadtime >"${log}"

# The app's processes: the one alive now and every one the activity manager
# started for it (a process that crashed and was restarted has another pid).
started=$(grep -oE "Start proc [0-9]+:${package}/" "${log}" | grep -oE '[0-9]+' | tr '\n' ' ' || true)
pids=" ${pid} ${started} "
# threadtime lines: date, time, pid, tid, level, tag: message.
own_lines=$(awk -v pids="${pids}" 'index(pids, " " $3 " ") > 0' "${log}")
failures=$(printf '%s\n' "${own_lines}" | grep -E 'dlopen failed|UnsatisfiedLinkError|Fatal signal| E PamNativeErrors' || true)
first_frame=$(printf '%s\n' "${own_lines}" | grep -m1 -E ' PamNativePerf: firstFrameMs=' || true)

status=0
if [[ -z ${pid} ]]; then
    echo "${package} is not running 15 s after it was opened" >&2
    # An emulator out of memory ends even the foreground app: say so, since
    # that is the runner's capacity, not a library that failed to load.
    killed=$(grep -F "lowmemorykiller: Kill '${package}'" "${log}" || true)
    if [[ -n ${killed} ]]; then
        echo "the low memory killer ended it (the emulator ran out of memory):" >&2
        printf '%s\n' "${killed}" >&2
    fi
    anr=$(grep -E "ANR in ${package}( |$)" -A 3 "${log}" || true)
    if [[ -n ${anr} ]]; then
        echo "the system reported it not responding:" >&2
        printf '%s\n' "${anr}" >&2
    fi
    status=1
fi
if [[ -n ${failures} ]]; then
    echo "${package} reported failures:" >&2
    printf '%s\n' "${failures}" >&2
    status=1
fi
if [[ -z ${first_frame} ]]; then
    echo "${package} drew no PAM frame in 15 s (no 'PamNativePerf: firstFrameMs=' line from its processes)" >&2
    status=1
fi
if [[ ${status} -eq 0 ]]; then
    echo "${package} is running (pid ${pid}) and drew its first frame (${first_frame##*PamNativePerf: }); no native load failure or runtime error in the $(printf '%s\n' "${own_lines}" | grep -c . || true) log lines of its processes"
fi
exit "${status}"
