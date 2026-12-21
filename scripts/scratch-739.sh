#!/usr/bin/env bash
# Scratch only (board #739), not for merge: run app-store-firebase-check.sh on
# a macOS runner through the composer install of the ecosystem certification,
# then stop the job.
set -uo pipefail
cd "${GITHUB_WORKSPACE}"
export PAM_HOME="${GITHUB_WORKSPACE}" PAM_NATIVE_HOME="${GITHUB_WORKSPACE}"
udid=$(xcrun simctl list devices available | awk -F '[()]' '/iPhone/ { print $2; exit }')
echo "simulator ${udid}"
xcrun simctl boot "${udid}"
xcrun simctl bootstatus "${udid}" -b >/dev/null
out="${RUNNER_TEMP}/app-store-firebase"
started=${SECONDS}
scripts/app-store-firebase-check.sh "${out}"
status=$?
echo "check exit ${status} after $((SECONDS - started)) s"
for f in "${out}"/*/composer.log "${out}"/*/*.app-store-audit.json; do
    [ -f "${f}" ] && { echo "::group::${f}"; cat "${f}"; echo "::endgroup::"; }
done
for f in "${out}"/*/simulator.log "${out}"/*/xcodebuild*.log; do
    [ -f "${f}" ] && { echo "::group::${f} (tail)"; tail -80 "${f}"; echo "::endgroup::"; }
done
echo "SCRATCH-739 RESULT ${status}"
exit 1
