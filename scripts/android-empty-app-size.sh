#!/usr/bin/env bash
# Size gate for the empty application (board #702): builds the APK of
# certification/app-store/empty the way `pam mobile build --benchmark
# --abi arm64-v8a` does (installable, minified, one ABI) with this
# checkout's renderer, engine and runtime/android, then checks it against
# benchmarks/package/app-size.json (benchmarks/package/app_size.py).
#
#   scripts/android-empty-app-size.sh <out-dir> [app_size.py options]
#
# Needs the Android SDK and NDK, scripts/prepare-android-runtime.sh and
# `composer install` in certification/app-store/empty. The APK and the JSON
# result land in <out-dir>.
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
php=${PAM_NATIVE_PHP:-php}
project="${root}/certification/app-store/empty"

die() { echo "android-empty-app-size: $*" >&2; exit 2; }
[ "$#" -ge 1 ] || die "usage: $0 <out-dir> [app_size.py options]"
mkdir -p "$1"
out=$(cd "$1" && pwd)
shift
[ -f "${project}/vendor/autoload.php" ] || die "run composer install in ${project} first"

rm -rf "${project}/dist"
PAM_HOME=${PAM_HOME:-${root}} PAM_NATIVE_HOME=${root} \
    "${php}" "${root}/packages/native/bin/pam-native" build "${project}" --benchmark --abi arm64-v8a
apks=("${project}"/dist/*-android-benchmark.apk)
[ "${#apks[@]}" -eq 1 ] && [ -f "${apks[0]}" ] || die "the build left no single benchmark APK in ${project}/dist"
cp "${apks[0]}" "${out}/"
python3 -I "${root}/benchmarks/package/app_size.py" android "${out}/$(basename "${apks[0]}")" \
    --json "${out}/empty-android.app-size.json" "$@"
