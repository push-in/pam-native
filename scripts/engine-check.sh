#!/usr/bin/env bash
# The C engine contract CI runs, for both profiles of engine/ (the Pam Native
# profile and the PAM Desktop profile, -DPAM_ENGINE_DESKTOP=1): the engine's
# unit and protocol tests (`make -C engine test`) and the golden parity corpus
# (engine/tests/golden and engine/tests/golden/desktop: captured scripts plus
# the seeded random scripts, checked against the SHA-256 outputs recorded
# from the reference engines), and the same corpus against a full-layout
# build of the engine (tests/golden/incremental.py). No Rust is needed.
#
#   scripts/engine-check.sh            build, unit tests, goldens
#   scripts/engine-check.sh --asan     the same under AddressSanitizer + UBSan
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
engine=${root}/engine
jobs=${PAM_ENGINE_JOBS:-4}
suffix=
make_flags=()
if [[ ${1:-} == --asan ]]; then
  suffix=-asan
  make_flags=(OPT="-O1 -g" SANITIZE="-fsanitize=address,undefined -fno-omit-frame-pointer -fno-sanitize-recover=undefined")
elif [[ $# -gt 0 ]]; then
  echo 'usage: scripts/engine-check.sh [--asan]' >&2
  exit 64
fi

cd "${engine}"
for profile in native desktop; do
  build=build${suffix}
  [[ ${profile} == native ]] || build=${build}-desktop
  echo "== engine profile ${profile} (${build})"
  # ${a[@]+"${a[@]}"}: macOS bash 3.2 treats an empty array as unset under set -u.
  make -j"${jobs}" PROFILE="${profile}" BUILD="${build}" ${make_flags[@]+"${make_flags[@]}"} test driver
  python3 tests/golden/golden.py verify "${build}/golden-driver" --profile "${profile}" --jobs "${jobs}"
  # Every incremental layout against a full one (tests/golden/incremental.py).
  oracle=build-oracle
  [[ ${profile} == native ]] || oracle=${oracle}-desktop
  make -j"${jobs}" PROFILE="${profile}" BUILD="${oracle}" CFLAGS=-DPAM_LAYOUT_FULL_ORACLE=1 driver
  python3 tests/golden/incremental.py "${oracle}/golden-driver" "${build}/golden-driver" --profile "${profile}" \
    --jobs "${jobs}"
done
