#!/usr/bin/env bash
# Build a PAM Native app the way a store receives it and audit what it ships
# (scripts/app-store-audit.py; board #734, App Store guideline 2.5.19).
#
#   scripts/app-store-audit.sh android <project> <out-dir> [audit options]
#       Linux or macOS, Android SDK: `pam-native prepare`, then Gradle merges
#       the release manifest (app, core and every plugin AAR) without
#       compiling, and the audit reads the merged manifest.
#   scripts/app-store-audit.sh ios <project> <out-dir> [audit options]
#       macOS with Xcode: builds the iOS engine of this checkout,
#       `ios:prepare`, a Release archive of the app as `pam-native package ios`
#       makes it (no signing), packs it as <out-dir>/<name>.ipa and audits
#       the IPA plus the generated Xcode project (Info.plist and entitlements
#       as Xcode signs them).
#
# Audit options (--allow, --allow-permission, --allow-background-mode) go to
# app-store-audit.py; the
# JSON reports land in <out-dir>. The project needs `composer install` first.
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
php=${PAM_NATIVE_PHP:-php}
cli=("${php}" "${root}/packages/native/bin/pam-native")

die() { echo "app-store-audit: $*" >&2; exit 2; }
[ "$#" -ge 3 ] || die "usage: $0 <android|ios> <project> <out-dir> [audit options]"
platform=$1
project=$(cd "$2" && pwd)
mkdir -p "$3"
out=$(cd "$3" && pwd)
shift 3
[ -f "${project}/vendor/autoload.php" ] || die "run composer install in ${project} first"
name=$(basename "${project}")

case "${platform}" in
android)
    "${cli[@]}" prepare "${project}"
    host="${project}/.pam-native/android"
    "${host}/gradlew" -p "${host}" --quiet :app:processReleaseMainManifest :app:pamThirdPartyNoticesRelease
    manifest=$(find "${host}/app/build/intermediates/merged_manifest/release" -name AndroidManifest.xml | head -1)
    [ -n "${manifest}" ] || die "Gradle wrote no merged release manifest"
    cp "${manifest}" "${out}/${name}-AndroidManifest.xml"
    # Third-party notices (ADR 0043): the pam/NOTICES asset names PHP, the
    # app's Composer packages and the Android libraries, each with a license.
    notices="${host}/app/build/generated/assets/pamThirdPartyNoticesRelease/pam/NOTICES"
    [ -s "${notices}" ] || die "Gradle wrote no pam/NOTICES asset"
    cp "${notices}" "${out}/${name}-NOTICES"
    rule='=============================================================================='
    for section in '^PHP 8\.[0-9]' '^pushinbr/pam-native ' '^Android libraries under Apache-2\.0$'; do
        grep -A1 -B1 -E "${section}" "${notices}" | grep -q -- "${rule}" \
            || die "pam/NOTICES has no section matching ${section}"
    done
    grep -qxE 'androidx\.core:core [0-9.]+( .*)?' "${notices}" || die "pam/NOTICES does not list androidx.core:core"
    # A runtime from a PAM release that ships its notices names the PCRE2 it links.
    if ! grep -q 'does not include its license texts' "${notices}"; then
        grep -q '^PCRE2 ' "${notices}" || die "pam/NOTICES has the runtime's notices but no PCRE2 section"
    fi
    python3 "${root}/scripts/app-store-audit.py" android "${out}/${name}-AndroidManifest.xml" \
        --report "${out}/${name}-android.app-store-audit.json" "$@"
    ;;
ios)
    [ "$(uname -s)" = Darwin ] || die "the iOS audit needs macOS with Xcode"
    # The engine of this checkout, where ios:prepare looks it up, so a pull
    # request that changes engine/ is audited with its own engine.
    export PAM_NATIVE_ENGINE_CACHE=${PAM_NATIVE_ENGINE_CACHE:-${out}/engines}
    # shellcheck disable=SC2016 # PHP code, not shell
    version=$("${php}" -r 'require $argv[1]; echo Pam\Native\Protocol::SDK_VERSION;' "${root}/packages/native/src/Protocol.php")
    zip=$("${root}/scripts/build-ios-engine.sh" "${version}" "${out}/engine" | tail -1)
    key=$(basename "${zip}" .zip)
    key=${key#pam-native-ios-engine-}
    rm -rf "${PAM_NATIVE_ENGINE_CACHE}/ios/${key}"
    mkdir -p "${PAM_NATIVE_ENGINE_CACHE}/ios/${key}"
    unzip -q "${zip}" -d "${PAM_NATIVE_ENGINE_CACHE}/ios/${key}"
    "${cli[@]}" ios:prepare "${project}"
    workspace="${project}/.pam-native/ios/App"
    derived="${out}/DerivedData"
    archive="${out}/${name}.xcarchive"
    # What the store receives: the archive command of Apple::packageArguments,
    # without the signing. A plain `build` also takes the code coverage of the
    # scheme Xcode creates (board #1418), so it is not what users ship.
    rm -rf "${archive}"
    (cd "${workspace}" && xcodebuild -project PamNativeApp.xcodeproj -scheme PamNativeApp \
        -configuration Release -destination 'generic/platform=iOS' -archivePath "${archive}" \
        -derivedDataPath "${derived}" CODE_SIGNING_ALLOWED=NO archive) >"${out}/xcodebuild.log" 2>&1 \
        || { tail -60 "${out}/xcodebuild.log"; die "xcodebuild failed (${out}/xcodebuild.log)"; }
    app=$(find "${archive}/Products/Applications" -maxdepth 1 -name '*.app' | head -1)
    [ -n "${app}" ] || die "Xcode produced no .app"
    staging="${out}/ipa"
    rm -rf "${staging}" "${out}/${name}.ipa"
    mkdir -p "${staging}/Payload"
    cp -R "${app}" "${staging}/Payload/"
    (cd "${staging}" && zip -qry "${out}/${name}.ipa" Payload)
    rm -rf "${staging}" "${derived}" "${archive}"
    status=0
    python3 "${root}/scripts/app-store-audit.py" ios "${out}/${name}.ipa" \
        --report "${out}/${name}-ios.app-store-audit.json" "$@" || status=$?
    project_status=0
    # Only what Xcode signs (Info.plist, entitlements): the project's plugin
    # sources may hold code that #if leaves out of the binary.
    python3 "${root}/scripts/app-store-audit.py" ios "${workspace}/App" --declarations-only \
        --report "${out}/${name}-ios-project.app-store-audit.json" "$@" || project_status=$?
    [ "${project_status}" -le "${status}" ] || status=${project_status}
    exit "${status}"
    ;;
*)
    die "unknown platform ${platform} (android or ios)"
    ;;
esac
