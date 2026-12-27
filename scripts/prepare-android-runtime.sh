#!/usr/bin/env bash

set -euo pipefail

repository_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
runtime_tag=${PAM_RUNTIME_RELEASE_TAG:-v2.2.30}
runtime_repository=${PAM_RUNTIME_REPOSITORY:-push-in/pam}

if [[ ! ${runtime_tag} =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "PAM_RUNTIME_RELEASE_TAG must be a stable vMAJOR.MINOR.PATCH tag." >&2
    exit 1
fi

for command in curl python3 sha256sum tar; do
    if ! command -v "${command}" >/dev/null 2>&1; then
        echo "Missing required command: ${command}" >&2
        exit 1
    fi
done

android_sdk_root=${ANDROID_HOME:-${ANDROID_SDK_ROOT:-}}
if [[ -z ${android_sdk_root} ]]; then
    echo "ANDROID_HOME or ANDROID_SDK_ROOT must point to the Android SDK." >&2
    exit 1
fi

ndk_root=${ANDROID_NDK_HOME:-"${android_sdk_root}/ndk/27.1.12297006"}
if [[ ! -d ${ndk_root} ]]; then
    echo "Android NDK 27.1.12297006 was not found at ${ndk_root}." >&2
    exit 1
fi

case "$(uname -s)-$(uname -m)" in
    Linux-x86_64) ndk_host=linux-x86_64 ;;
    Darwin-x86_64) ndk_host=darwin-x86_64 ;;
    Darwin-arm64) ndk_host=darwin-x86_64 ;;
    *)
        echo "Unsupported Android build host: $(uname -s)-$(uname -m)" >&2
        exit 1
        ;;
esac

temporary_directory=$(mktemp -d)
trap 'rm -rf -- "${temporary_directory}"' EXIT

asset="pam-android-runtime.tar.gz"
release_url="https://github.com/${runtime_repository}/releases/download/${runtime_tag}"

curl --proto '=https' --tlsv1.2 --fail --silent --show-error --location \
    --output "${temporary_directory}/${asset}" \
    "${release_url}/${asset}"
curl --proto '=https' --tlsv1.2 --fail --silent --show-error --location \
    --output "${temporary_directory}/${asset}.sha256" \
    "${release_url}/${asset}.sha256"

(
    cd "${temporary_directory}"
    sha256sum --check "${asset}.sha256"
)

while IFS= read -r archive_path; do
    if [[ ${archive_path} = /* || ${archive_path} == ".." || ${archive_path} == ../* || ${archive_path} == */../* ]]; then
        echo "Unsafe path in runtime archive: ${archive_path}" >&2
        exit 1
    fi
done < <(tar -tzf "${temporary_directory}/${asset}")

# The archive carries the release's runtime/catalog.json and replaces the
# repository's, which the iOS jobs read instead (ios:prepare downloads the
# runtime-ios-<id> the catalog names). Both platforms test the same PHP only
# while the two match, so a new runtime tag needs the repository's copy too.
if ! tar -xzOf "${temporary_directory}/${asset}" runtime/catalog.json \
    | cmp -s - "${repository_root}/runtime/catalog.json"; then
    echo "runtime/catalog.json differs from the catalog of the PAM ${runtime_tag} runtime." >&2
    echo "Copy it from that release: git -C <pam checkout> show ${runtime_tag}:runtime/catalog.json > runtime/catalog.json" >&2
    exit 1
fi

tar -xzf "${temporary_directory}/${asset}" -C "${repository_root}"

catalog="${repository_root}/runtime/catalog.json"
runtime_id=$(python3 - "${catalog}" <<'PY'
import json
import pathlib
import sys

catalog = json.loads(pathlib.Path(sys.argv[1]).read_text(encoding="utf-8"))
if catalog.get("schemaVersion") != 1:
    raise SystemExit("Unsupported PAM runtime catalog schema")
series = catalog.get("default")
runtime_id = catalog.get("channels", {}).get(series)
release = catalog.get("releases", {}).get(runtime_id, {})
if series != "8.5" or not str(release.get("phpVersion", "")).startswith("8.5."):
    raise SystemExit("The PAM Android runtime default must be PHP 8.5")
print(runtime_id)
PY
)
runtime_root="${repository_root}/runtime/android/${runtime_id}"
# 64-bit runtimes are required. The 32-bit ones (armeabi-v7a, x86) are copied
# when the pinned PAM release has them (releases after v2.2.20).
for abi in arm64-v8a armeabi-v7a x86 x86_64; do
    if [[ ! -f ${runtime_root}/${abi}/lib/libphp.a ]]; then
        if [[ ${abi} == arm64-v8a || ${abi} == x86_64 ]]; then
            echo "The PAM ${runtime_tag} Android runtime has no ${abi} build." >&2
            exit 1
        fi
        echo "The PAM ${runtime_tag} Android runtime has no ${abi} build; skipping it."
        continue
    fi
    rm -rf -- "${repository_root}/runtime/android/${abi}"
    cp -a "${runtime_root}/${abi}" "${repository_root}/runtime/android/${abi}"
done

# The engine is C (engine/src) and CMake compiles it with the app for every
# ABI: nothing to prebuild here.
test -d "${repository_root}/engine/src"

test -f "${repository_root}/runtime/android/arm64-v8a/lib/libphp.a"
test -f "${repository_root}/runtime/android/x86_64/lib/libphp.a"

echo "Android runtime ${runtime_tag}/${runtime_id} is ready."
