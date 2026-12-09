#!/usr/bin/env bash
# usage: scripts/ci-android-launch-check.sh <apk> <application id> [log file]
# On the running emulator: installs the APK, opens its launcher activity and
# fails unless the app's process is still alive 15 s later and no log line of
# its processes reports a native library that did not load (dlopen failed,
# UnsatisfiedLinkError) or a fatal signal. Lines of other processes do not
# count: a system process of the image may crash without the app being at
# fault. The emulator's whole log is kept in the log file (default
# android/app/build/outputs/launch-check/android-launch-logcat.txt) for the
# job's artifact. It stays below android/: the release's publish job merges
# every pam-native-* artifact into dist/ and attaches its top-level files.
set -euo pipefail

apk=$1
package=$2
log=${3:-android/app/build/outputs/launch-check/android-launch-logcat.txt}
mkdir -p "$(dirname "${log}")"

adb logcat -c
adb install -r "${apk}" >/dev/null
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
failures=$(printf '%s\n' "${own_lines}" | grep -E 'dlopen failed|UnsatisfiedLinkError|Fatal signal' || true)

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
    status=1
fi
if [[ -n ${failures} ]]; then
    echo "${package} reported native failures:" >&2
    printf '%s\n' "${failures}" >&2
    status=1
fi
if [[ ${status} -eq 0 ]]; then
    echo "${package} is running (pid ${pid}); no native load failure in the $(printf '%s\n' "${own_lines}" | grep -c . || true) log lines of its processes"
fi
exit "${status}"
