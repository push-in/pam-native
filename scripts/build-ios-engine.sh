#!/usr/bin/env bash
# usage: scripts/build-ios-engine.sh <version> <output-dir>
#
# Builds PamNativeEngine.xcframework (iOS arm64 device, arm64 + x86_64
# simulator) from this checkout and packs it as the release asset
#   pam-native-ios-engine-<version>-<protocol>-<engine>.zip (+ .sha256)
# The protocol and engine fingerprints are the ones `pam mobile` checks, so a
# project downloads exactly the engine its pam-native sources describe.
set -euo pipefail

version=$1
output=$(mkdir -p "$2" && cd "$2" && pwd)
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
cd "${root}"

sha() { shasum -a 256 "$@"; }
# The same fingerprints `pam mobile` computes (PROTOCOL_SOURCE and
# ENGINE_SOURCES in the CLI).
protocol=$(sha engine/include/pam_native_keys.h | cut -c1-16)
engine=$(find engine/include engine/src native/pam_native_engine.h -type f \
    | LC_ALL=C sort | xargs shasum -a 256 | shasum -a 256 | cut -c1-16)

work=$(mktemp -d)
trap 'rm -rf "${work}"' EXIT

# The engine is portable C11 (engine/src): one static archive per slice, with
# the flags the Android build uses (no FMA contraction, no fast math).
build_slice() {
    local sdk=$1 target=$2 out=$3
    mkdir -p "${work}/${out}/obj"
    for source in engine/src/*.c; do
        xcrun --sdk "${sdk}" clang -target "${target}" -std=c11 -O3 \
            -ffp-contract=off -fno-fast-math \
            -Iengine/include -Inative -c "${source}" \
            -o "${work}/${out}/obj/$(basename "${source}" .c).o"
    done
    xcrun libtool -static -o "${work}/${out}/libpam_native_engine.a" "${work}/${out}"/obj/*.o
}
build_slice iphoneos arm64-apple-ios15.0 device
build_slice iphonesimulator arm64-apple-ios15.0-simulator simulator-arm64
build_slice iphonesimulator x86_64-apple-ios15.0-simulator simulator-x86_64

mkdir -p "${work}/simulator"
lipo -create \
    "${work}/simulator-arm64/libpam_native_engine.a" \
    "${work}/simulator-x86_64/libpam_native_engine.a" \
    -output "${work}/simulator/libpam_native_engine.a"
mkdir -p "${work}/headers"
cp native/pam_native_engine.h "${work}/headers/"
xcodebuild -create-xcframework \
    -library "${work}/device/libpam_native_engine.a" -headers "${work}/headers" \
    -library "${work}/simulator/libpam_native_engine.a" -headers "${work}/headers" \
    -output "${work}/PamNativeEngine.xcframework"
printf '%s\nprotocol=%s\nengine=%s\n' "${version}" "${protocol}" "${engine}" \
    > "${work}/PamNativeEngine.xcframework/pam-native-engine-version"

asset="pam-native-ios-engine-${version}-${protocol}-${engine}.zip"
(cd "${work}" && ditto -c -k --keepParent --norsrc PamNativeEngine.xcframework "${output}/${asset}")
(cd "${output}" && sha "${asset}" > "${asset}.sha256")
echo "${output}/${asset}"
