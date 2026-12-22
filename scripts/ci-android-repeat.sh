#!/usr/bin/env bash
# usage: scripts/ci-android-repeat.sh <runs> <Class#method>[,<Class#method>...]
# On the booted emulator, after the instrumented contracts: runs the given
# tests of the core app <runs> times in a row and stops at the first failure.
# Tests that used to fail on the emulator's timing (board #355) show this way
# that they no longer depend on it.
#
# connectedDebugAndroidTest uninstalls the app and its tests, so they are
# installed once here and `am instrument` runs them directly (one Gradle
# connected run per iteration would cost about a minute each). Every run's
# output is kept in connected_android_test_additional_output/repeat/, which
# the CI uploads with the test results.
set -euo pipefail
runs=$1
tests=$2
root=$(cd "$(dirname "$0")/.." && pwd)
out="${root}/android/app/build/outputs/connected_android_test_additional_output/repeat"
mkdir -p "${out}"
"${root}/scripts/ci-gradle-retry.sh" "${root}/android/gradlew" -p "${root}/android" \
  -PpamNativeRoot="${root}" :app:installDebug :app:installDebugAndroidTest
runner=$(adb shell pm list instrumentation | tr -d '\r' |
  sed -n 's#^instrumentation:\([^ ]*/androidx\.test\.runner\.AndroidJUnitRunner\) (target=dev\.pam\.nativeapp[^)]*)$#\1#p')
if [[ $(printf '%s\n' "${runner}" | grep -c .) != 1 ]]; then
  echo "Expected one AndroidJUnitRunner instrumentation for dev.pam.nativeapp, found: ${runner:-none}" >&2
  exit 1
fi
expected=$(($(tr -cd ',' <<<"${tests}" | wc -c) + 1))
summary="OK (${expected} tests)"
[[ ${expected} == 1 ]] && summary="OK (1 test)"
for run in $(seq 1 "${runs}"); do
  log="${out}/run-${run}.txt"
  adb shell "am instrument -w -e class '${tests}' ${runner}" >"${log}" 2>&1 || true
  if tr -d '\r' <"${log}" | grep -qxF "${summary}"; then
    echo "run ${run}/${runs}: ${summary}"
  else
    echo "run ${run}/${runs} failed:" >&2
    cat "${log}" >&2
    exit 1
  fi
done
