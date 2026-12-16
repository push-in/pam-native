#!/usr/bin/env bash
# usage: scripts/ci-android-services-ready.sh [timeout seconds, default 120]
# On the running emulator: waits until the package manager answers, the
# activity manager knows the current user and shared storage is mounted.
# The API 37.0 image reports boot_completed before these are up: `adb
# install` then failed with "Can't find service: package", and an app that
# touched /sdcard saw "Transport endpoint is not connected" (board #737). On
# timeout it prints the crash and system logs and fails.
set -euo pipefail

timeout=${1:-120}
deadline=$((SECONDS + timeout))
until adb shell cmd package list packages android >/dev/null 2>&1 \
    && adb shell am get-current-user >/dev/null 2>&1 \
    && adb shell ls /sdcard/Android >/dev/null 2>&1; do
  if ((SECONDS >= deadline)); then
    echo "Android services were not ready after ${timeout} s" >&2
    adb logcat -d -b crash,system | tail -n 200 >&2 || true
    exit 1
  fi
  sleep 2
done
echo "Android services ready after $((SECONDS)) s"
