# App Store hidden-features audit

Apple rejects an app under guideline 2.5.19 ("the app contains hidden
features") when its binary or Info.plist carries messaging or calling
capability the app does not offer. In December 2026 a payments app built on
PAM Native was rejected that way: the core's `ios-host/App/Info.plist`
declared `NSUserActivityTypes = [INSendMessageIntent]` in every app, and
`pam-native-notifications` linked the conversation notification code into
apps that only show plain notifications (board push-in/pam-team#734).

`pam mobile audit` checks what an app *declares*. This audit checks what the
build *contains*, so capability that leaks from the host template, a plugin
or a vendor SDK fails CI before it reaches a review.

## What fails

| Capability | iOS (IPA and generated Xcode project) | Android (merged release manifest) |
|---|---|---|
| Messaging | `INSendMessageIntent` and the other message intents in `NSUserActivityTypes`, `INIntentsSupported` or an Intents extension; `UNTextInputNotificationAction`; the communication notifications entitlement; linking `MessageUI` or `Messages` | SMS/MMS permissions, `SMS_DELIVER`, `WAP_PUSH_DELIVER`, `RESPOND_VIA_MESSAGE`, `sms:`/`smsto:`/`mms:` intent filters, and the same schemes in `<queries>` (an SMS composer the app opens) |
| Calling | `INStartCallIntent` and the other call intents, `voip` background mode, `CXProvider`/`CXCallController`/`CXCallObserver`, `PKPushRegistry`, the VoIP push entitlement, linking `CallKit` or `PushKit`, a Call Directory extension | phone and call-log permissions, telecom services (`ConnectionService`, `InCallService`, call screening and redirection), `phoneCall` foreground services, `tel:` intent filters |
| Device APIs | `CBCentralManager`/`CBPeripheralManager` (bluetooth), `CLLocationManager` (location), `CNContactStore` (contacts), `PHPhotoLibrary` (photos), `AVCaptureDevice` (camera), and linking `CoreBluetooth`, `CoreLocation`, `Contacts` or `Photos`; the pickers that need no permission (`CNContactPickerViewController`, `PHPickerViewController`) are fine | — |
| Background | any `UIBackgroundModes` entry | — |
| Advertising ID | — | `com.google.android.gms.permission.AD_ID` and `ACCESS_ADSERVICES_*` (often from an AAR) |
| Privacy manifest | a `.app` or `.appex` whose executable calls a required-reason API (file timestamps, boot time, disk space, active keyboards, `UserDefaults`) without its own `PrivacyInfo.xcprivacy` | — |
| Permissions | any `NS…UsageDescription` key | any runtime permission (camera, microphone, location, contacts, notifications…) |

Every file of the bundle is searched for the symbols, so the Objective-C class
references Swift code leaves in a binary are found even when nothing is
declared. A `tel:` link (the phone number detector of `Text`) and background
modes other than `voip` are reported as notes, not failures. In an APK, an
intent filter scheme given as a resource reference is a note too (the audit
does not read `resources.arsc`), and an AAB is not read: audit its merged
manifest or a universal APK.

An app that offers a capability on purpose passes `--allow <messaging |
calling | bluetooth | location | contacts | photos | camera |
advertising-id>`, `--allow-permission <NSCameraUsageDescription |
android.permission.CAMERA>` or `--allow-background-mode remote-notification`.
What any of the three options lets through stays in the report as `allowed …`
lines and in `allowedFindings`, so the evidence is not lost. `--declarations-only` reads only the Info.plist and
entitlements files of a directory: `app-store-audit.sh` uses it on the
generated Xcode project, whose plugin sources may hold code that `#if` leaves
out of the binary.

## Running it

```bash
# The script alone, on any .app, .ipa, directory, APK or manifest:
python3 scripts/app-store-audit.py ios App.ipa
python3 scripts/app-store-audit.py android app-release.apk --allow-permission android.permission.POST_NOTIFICATIONS

# Build and audit an app the way the store receives it:
composer install --working-dir=certification/app-store/empty
scripts/app-store-audit.sh android certification/app-store/empty dist/app-store   # Linux or macOS
scripts/app-store-audit.sh ios certification/app-store/empty dist/app-store       # macOS with Xcode
```

The iOS run builds the engine of the checkout, runs `ios:prepare`, builds the
app for devices without signing, packs `dist/app-store/empty.ipa` and audits
the IPA plus the generated Xcode project (`App/Info.plist` and
`App/PamNativeApp.entitlements`). The Android run merges the release manifest
of the app, the core and every plugin AAR without compiling. Exit status: 0
clean, 1 findings, 2 unreadable input. The JSON reports land next to the
artifacts.

`empty/` is the screen `pam init --template native` writes, with only
`pushinbr/pam-native`: what every app ships before it adds a plugin.

## Firebase Messaging only with a push plugin

`firebase/` is an app with `pushinbr/pam-native-firebase`; the check script
gives its copies a placeholder `GoogleService-Info.plist` (no such Firebase
project exists; the values only have the formats Firebase checks). Since PAM Native 1.59.2, Firebase Cloud
Messaging comes only from a plugin that asks for it (board
push-in/pam-team#739), so this app must link no Firebase Messaging, and the
firebase plugin, which reaches `FIRMessaging` through the Objective-C runtime,
must fail `messagingToken()` with its fixed message instead of crashing.

```bash
xcrun simctl boot "iPhone 17"   # any iPhone simulator
scripts/app-store-firebase-check.sh dist/app-store-firebase   # macOS with Xcode
```

The script runs two cases on copies of the fixture: `firebase` as it is, and
`firebase-notifications` with `pushinbr/pam-native-notifications` added. For
each it runs the App Store audit on the IPA, checks the app executable for
`FIRMessaging` (absent without notifications, present with it), then builds the
app for the simulator, launches it and reads the outcome `src/MessagingCheck.php`
writes: the fixed "Firebase Messaging is not in this app" error without
notifications, and a token or Firebase's own error (a simulator has no APNs
token) with notifications, with the app still running in both cases.

`pushinbr/pam-native-firebase` is required as `dev-main as 0.3.1` until 0.3.1,
the first release that leaves Messaging to the host on iOS, is tagged; that
release waits for this check.
