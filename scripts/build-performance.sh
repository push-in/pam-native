#!/usr/bin/env bash
# Builds the C engine benchmark (benchmarks/engine/benchmark.c) with the flags
# the Android and Apple hosts ship (-std=c11 -O3 -ffp-contract=off
# -fno-fast-math), optionally profile-guided, and runs it with any extra
# arguments:
#
#   scripts/build-performance.sh [release|pgo] [--check|--frames]
#
# The binary is ${PAM_PERF_BUILD_DIR:-benchmarks/engine/build}/engine-benchmark.
# CC selects the compiler (cc by default; gcc and clang are supported for pgo).
set -euo pipefail

mode=${1:-release}
[[ $# -eq 0 ]] || shift
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
build_dir=${PAM_PERF_BUILD_DIR:-"${root}/benchmarks/engine/build"}
benchmark="${build_dir}/engine-benchmark"
compiler=${CC:-cc}
cflags=(-std=c11 -O3 -ffp-contract=off -fno-fast-math -Wall -Wextra
  -I"${root}/engine/include" -I"${root}/native")

build_engine() {
  mkdir -p "${build_dir}"
  local sources=("${root}"/engine/src/*.c)
  [[ -f ${sources[0]} ]] || {
    echo "build-performance: no engine sources under ${root}/engine/src" >&2
    exit 1
  }
  "${compiler}" "${cflags[@]}" "$@" "${sources[@]}" "${root}/benchmarks/engine/benchmark.c" \
    -o "${benchmark}" -lm -lpthread
}

is_clang() {
  "${compiler}" --version 2>/dev/null | head -n 1 | grep -qi clang
}

find_llvm_profdata() {
  local candidate
  for candidate in llvm-profdata "$(dirname "$(command -v "${compiler}")")/llvm-profdata"; do
    if command -v "${candidate}" >/dev/null 2>&1; then
      command -v "${candidate}"
      return
    fi
  done
}

case "${mode}" in
  release)
    build_engine
    ;;
  pgo)
    profile_root=$(mktemp -d "${TMPDIR:-/tmp}/pam-native-pgo.XXXXXX")
    trap 'rm -rf -- "${profile_root}"' EXIT
    if is_clang; then
      profdata=$(find_llvm_profdata)
      if test -z "${profdata}"; then
        echo 'llvm-profdata is required to merge clang profiles.' >&2
        exit 69
      fi
      build_engine -fprofile-instr-generate
      LLVM_PROFILE_FILE="${profile_root}/native-%p.profraw" "${benchmark}" --check
      "${profdata}" merge -o "${profile_root}/native.profdata" "${profile_root}"/*.profraw
      build_engine -fprofile-instr-use="${profile_root}/native.profdata"
    else
      build_engine -fprofile-generate -fprofile-update=single -fprofile-dir="${profile_root}"
      "${benchmark}" --check
      build_engine -fprofile-use -fprofile-dir="${profile_root}" -Wno-missing-profile
    fi
    ;;
  *)
    echo 'usage: scripts/build-performance.sh [release|pgo] [benchmark arguments...]' >&2
    exit 64
    ;;
esac

if [[ $# -gt 0 ]]; then
  "${benchmark}" "$@"
fi
