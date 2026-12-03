#!/usr/bin/env bash
# The C engine contract CI runs: the engine's unit and protocol tests
# (`make -C engine test`) and the golden parity corpus (engine/tests/golden:
# captured scripts plus the seeded random scripts, checked against the
# SHA-256 outputs recorded from the reference engine). No Rust is needed.
#
#   scripts/engine-check.sh            build, unit tests, goldens
#   scripts/engine-check.sh --asan     the same under AddressSanitizer + UBSan
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
engine=${root}/engine
jobs=${PAM_ENGINE_JOBS:-4}
build=build
make_flags=()
driver_flags=(-O2)
if [[ ${1:-} == --asan ]]; then
  build=build-asan
  sanitize=(-fsanitize=address,undefined -fno-omit-frame-pointer -fno-sanitize-recover=undefined)
  make_flags=(BUILD="${build}" OPT="-O1 -g" SANITIZE="${sanitize[*]}")
  driver_flags=(-O1 -g "${sanitize[@]}")
elif [[ $# -gt 0 ]]; then
  echo 'usage: scripts/engine-check.sh [--asan]' >&2
  exit 64
fi

# ${a[@]+"${a[@]}"}: macOS bash 3.2 treats an empty array as unset under set -u.
make -C "${engine}" -j"${jobs}" ${make_flags[@]+"${make_flags[@]}"} test

driver=${engine}/${build}/golden-driver
"${CC:-cc}" -std=c11 -Wall -Wextra -ffp-contract=off -fno-fast-math "${driver_flags[@]}" \
  -I"${engine}/include" -I"${root}/native" \
  "${engine}/tests/golden/driver.c" "${engine}/${build}/libpam_native_engine.a" \
  -o "${driver}" -lm -lpthread

cd "${engine}"
python3 tests/golden/golden.py verify "${driver}"
