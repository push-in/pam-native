#!/usr/bin/env bash
# usage: scripts/ci-android-quarantine.sh <runs> <instrumentation runner arguments...>
# The quarantine job of ci.yml (ADR 0042): runs the quarantined tests (the
# class filter from scripts/ci-quarantine.py outputs) <runs> times on the
# running emulator, keeps each run's JUnit XML under
# android/app/build/outputs/quarantine/run-<n> and writes how many runs each
# test passed to the job summary. Exits 1 when a test failed in any run.
set -uo pipefail
runs=$1
shift
results=android/app/build/outputs/androidTest-results/connected
kept=android/app/build/outputs/quarantine
rm -rf "$kept"
mkdir -p "$kept"
for run in $(seq 1 "$runs"); do
  rm -rf "$results"
  scripts/ci-gradle-retry.sh ./android/gradlew -p android -PpamNativeRoot="$GITHUB_WORKSPACE" :app:connectedDebugAndroidTest "$@"
  echo "quarantine run $run of $runs: exit $?"
  if [ -d "$results" ]; then cp -R "$results" "$kept/run-$run"; else mkdir -p "$kept/run-$run"; fi
done
python3 scripts/ci-quarantine.py summary --runs "$kept" --expected-runs "$runs"
