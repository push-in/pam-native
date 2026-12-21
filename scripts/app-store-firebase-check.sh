#!/usr/bin/env bash
# Firebase Messaging comes only from a plugin that asks for it (board #739,
# ADR 0034): prove it on iOS with real builds of certification/app-store/firebase.
#
#   scripts/app-store-firebase-check.sh <out-dir>
#
# macOS with Xcode and one booted iOS Simulator. Two cases:
#   firebase                pushinbr/pam-native-firebase and GoogleService-Info.plist,
#                           no push plugin: the IPA links no Firebase Messaging, and
#                           messagingToken() fails with the plugin's fixed message.
#   firebase-notifications  the same app plus pushinbr/pam-native-notifications: the
#                           IPA links Firebase Messaging, and messagingToken() reaches
#                           it through the Objective-C runtime (the IMP calls of
#                           FirebaseModule.swift) and returns a token or Firebase's
#                           error (a simulator has no APNs token) without crashing.
#
# Each case runs the App Store audit on its IPA (scripts/app-store-audit.sh),
# checks the app executable for FIRMessaging, then builds the app for the
# simulator, launches it and reads the outcome the app writes
# (src/MessagingCheck.php). Artifacts and logs land in <out-dir>/<case>.
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
php=${PAM_NATIVE_PHP:-php}
fixture="${root}/certification/app-store/firebase"
missing='Firebase Messaging is not in this app: install pushinbr/pam-native-notifications for push tokens'
result_file=firebase-messaging-check.txt

die() { echo "app-store-firebase-check: $*" >&2; exit 1; }
[ "$#" -eq 1 ] || die "usage: $0 <out-dir>"
[ "$(uname -s)" = Darwin ] || die "needs macOS with Xcode"
mkdir -p "$1"
out=$(cd "$1" && pwd)
udid=$(xcrun simctl list devices booted | grep -Eo '[0-9A-F]{8}(-[0-9A-F]{4}){3}-[0-9A-F]{12}' | head -1)
[ -n "${udid}" ] || die "boot one simulator first (xcrun simctl boot <device>)"
plist() { /usr/libexec/PlistBuddy -c "Print :$2" "$1"; }
# The engine is built once, by the first audit, for both cases.
export PAM_NATIVE_ENGINE_CACHE=${PAM_NATIVE_ENGINE_CACHE:-${out}/engines}

# A placeholder Firebase configuration: no such Firebase project exists. The
# values only have the formats FirebaseCore and FirebaseInstallations check
# (an API key of 39 characters starting with "A", a 1:<sender>:ios:<hex> app
# id), so the app configures Firebase and its requests fail. Written here, not
# committed, so no file in the repository looks like a Google API key.
google_service_info() {
    local key
    key="A$(printf '0%.0s' $(seq 38))"
    cat <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
	<key>API_KEY</key>
	<string>${key}</string>
	<key>GCM_SENDER_ID</key>
	<string>000000000000</string>
	<key>PLIST_VERSION</key>
	<string>1</string>
	<key>BUNDLE_ID</key>
	<string>dev.pam.appstore.firebase</string>
	<key>PROJECT_ID</key>
	<string>pam-app-store-audit</string>
	<key>IS_ADS_ENABLED</key>
	<false/>
	<key>IS_ANALYTICS_ENABLED</key>
	<false/>
	<key>IS_APPINVITE_ENABLED</key>
	<false/>
	<key>IS_GCM_ENABLED</key>
	<true/>
	<key>IS_SIGNIN_ENABLED</key>
	<false/>
	<key>GOOGLE_APP_ID</key>
	<string>1:000000000000:ios:0000000000000000000000</string>
</dict>
</plist>
PLIST
}

# The app executable inside an IPA, unpacked to $2.
ipa_executable() {
    local ipa=$1 dir=$2 app
    rm -rf "${dir}"
    mkdir -p "${dir}"
    unzip -q "${ipa}" -d "${dir}"
    app=$(find "${dir}/Payload" -maxdepth 1 -name '*.app' | head -1)
    [ -n "${app}" ] || die "no .app in ${ipa}"
    echo "${app}/$(plist "${app}/Info.plist" CFBundleExecutable)"
}

check() {
    local variant=$1 project="${out}/$1/app" work="${out}/$1" exe derived app id container outcome progress deadline alive
    local audit=()
    # Push needs its background mode (data-only pushes).
    [ "${variant}" = firebase-notifications ] && audit=(--allow-background-mode remote-notification)
    echo "== ${variant}"
    rm -rf "${work}"
    mkdir -p "${work}"
    # A copy, so the fixture in the checkout stays clean and the second case
    # can add the notifications plugin; the core path repository is the
    # checkout's packages/native.
    rsync -a --exclude vendor --exclude .pam-native --exclude composer.lock "${fixture}/" "${project}/"
    google_service_info >"${project}/GoogleService-Info.plist"
    (
        cd "${project}"
        # shellcheck disable=SC2016 # PHP code, not shell
        "${php}" -r '$f = "composer.json"; $c = json_decode(file_get_contents($f), true, flags: JSON_THROW_ON_ERROR);
            $c["repositories"][0]["url"] = $argv[1];
            file_put_contents($f, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");' \
            "${root}/packages/native"
        if [ "${variant}" = firebase-notifications ]; then
            composer require --no-update 'pushinbr/pam-native-notifications:dev-pam-team/739-ask-for-firebase-messaging-v2 as 0.4.0'
        fi
        composer update --no-interaction --no-progress --prefer-dist
        if [ "${variant}" = firebase-notifications ]; then
            # Scratch only: this branch's core still says SDK 1.59.1, and the
            # notifications branch asks for 1.59.2 (the release it ships in).
            # Objects, not arrays: an empty {} must stay a map for the CLI.
            # shellcheck disable=SC2016 # PHP code, not shell
            "${php}" -r 'require "vendor/autoload.php";
                $f = "vendor/pushinbr/pam-native-notifications/pam-native.plugin.json";
                $c = json_decode(file_get_contents($f), false, flags: JSON_THROW_ON_ERROR);
                $c->pamNative->minimum = \Pam\Native\Protocol::SDK_VERSION;
                file_put_contents($f, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
                echo "scratch: notifications minimum -> ", $c->pamNative->minimum, "\n";'
        fi
        composer show 'pushinbr/pam-native*'
    ) >"${work}/composer.log" 2>&1 || { cat "${work}/composer.log"; die "${variant}: composer failed"; }
    grep '^pushinbr/pam-native' "${work}/composer.log" || true

    # The store build. Firebase ships no capability the audit fails on; a
    # finding here is a finding of this check too.
    "${root}/scripts/app-store-audit.sh" ios "${project}" "${work}" ${audit[@]+"${audit[@]}"} \
        || die "${variant}: the App Store audit failed (${work}/*app-store-audit.json)"
    exe=$(ipa_executable "${work}/app.ipa" "${work}/ipa")
    if [ "${variant}" = firebase ]; then
        if grep -q FIRMessaging "${exe}"; then
            die "${variant}: the IPA links Firebase Messaging (FIRMessaging in $(basename "${exe}")) without a plugin that asks for it"
        fi
        echo "${variant}: IPA without Firebase Messaging"
    else
        grep -q FIRMessaging "${exe}" \
            || die "${variant}: the IPA does not link Firebase Messaging, which pushinbr/pam-native-notifications asks for"
        echo "${variant}: IPA links Firebase Messaging"
    fi
    rm -rf "${work}/ipa"

    # The same project, built for the simulator: app-store-audit.sh already
    # ran ios:prepare.
    derived="${work}/DerivedData"
    (cd "${project}/.pam-native/ios/App" && xcodebuild -project PamNativeApp.xcodeproj -scheme PamNativeApp \
        -configuration Release -destination "platform=iOS Simulator,id=${udid}" \
        -derivedDataPath "${derived}" ONLY_ACTIVE_ARCH=YES CODE_SIGNING_ALLOWED=NO build) \
        >"${work}/xcodebuild-simulator.log" 2>&1 \
        || { tail -60 "${work}/xcodebuild-simulator.log"; die "${variant}: simulator build failed"; }
    app=$(find "${derived}/Build/Products/Release-iphonesimulator" -maxdepth 1 -name '*.app' | head -1)
    [ -n "${app}" ] || die "${variant}: Xcode produced no simulator .app"
    id=$(plist "${app}/Info.plist" CFBundleIdentifier)
    xcrun simctl terminate "${udid}" "${id}" >/dev/null 2>&1 || true
    xcrun simctl uninstall "${udid}" "${id}" >/dev/null 2>&1 || true
    xcrun simctl install "${udid}" "${app}"
    container=$(xcrun simctl get_app_container "${udid}" "${id}" data)
    xcrun simctl launch "${udid}" "${id}" >/dev/null
    outcome=
    progress=
    deadline=$((SECONDS + 120))
    while [ "${SECONDS}" -lt "${deadline}" ]; do
        # The app appends "mounted" and "called <id>" before the outcome line.
        progress=$(find "${container}" -name "${result_file}" -exec cat {} \; 2>/dev/null || true)
        outcome=$(printf '%s\n' "${progress}" | grep -E '^(ok|error) ' | head -1 || true)
        [ -n "${outcome}" ] && break
        sleep 2
    done
    # A crash in the IMP call kills the app before it writes anything; one
    # after the callback shows up here.
    sleep 3
    # launchctl lists the app with its pid while it runs ("-" once it died).
    alive=no
    xcrun simctl spawn "${udid}" launchctl list \
        | awk -v label="UIKitApplication:${id}[" '$1 ~ /^[0-9]+$/ && index($3, label) == 1 {found = 1} END {exit !found}' \
        && alive=yes
    xcrun simctl spawn "${udid}" log show --last 3m --style compact \
        --predicate "process == \"$(plist "${app}/Info.plist" CFBundleExecutable)\"" >"${work}/simulator.log" 2>&1 || true
    xcrun simctl terminate "${udid}" "${id}" >/dev/null 2>&1 || true
    xcrun simctl uninstall "${udid}" "${id}" >/dev/null 2>&1 || true
    rm -rf "${derived}"
    echo "${variant}: messagingToken() -> ${outcome:-nothing}; app running afterwards: ${alive}"
    [ -n "${outcome}" ] || die "${variant}: the app wrote no outcome in 120 s (progress: $(printf '%s' "${progress:-none}" | tr '\n' ' '); ${work}/simulator.log)"
    [ "${alive}" = yes ] || die "${variant}: the app is gone after messagingToken() (${work}/simulator.log)"
    if [ "${variant}" = firebase ]; then
        [ "${outcome}" = "error ${missing}" ] || die "${variant}: expected \"error ${missing}\""
    else
        case "${outcome}" in
            "error ${missing}") die "${variant}: Firebase Messaging is linked but the plugin did not find it" ;;
            "ok "?* | "error "?*) ;;
            *) die "${variant}: unexpected outcome" ;;
        esac
    fi
}

check firebase
check firebase-notifications
echo "app-store-firebase-check: OK"
