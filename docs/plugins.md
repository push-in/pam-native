# Pam Native Plugin SDK

Pam Native plugins are ordinary Composer packages. One package can publish:

- PHP service providers, tags, components, themes, and class tokens;
- Android native modules callable from persistent PHP;
- Android native view factories rendered inside the Pam tree;
- Android resources, assets, manifests, JNI libraries, Maven libraries, and
  local AARs;
- iOS native modules/views, Swift Package products, system frameworks,
  resources, usage descriptions, entitlements, and signed extension plans.

Discovery and autolinking happen at build time. Production apps do not scan
classpaths, load DEX files, or parse plugin JSON during a frame.

## Core and plugins

The core keeps only the base every app needs: runtime and protocol,
renderer and layout, primitives, navigation, state and reactivity, basic
HTTP, gestures, keyboard, accessibility and storage, plus the generic hooks
plugins build on. A feature that not every app uses ships as a
`pam-native-*` plugin.

Generic hooks for plugin modules (Android `:plugin-api`, iOS `PamNative`):

- `WatchChannel`: bounded single-reader channel for `watch`/`next`/`stop`
  observations (location fixes, sensor readings, recorder levels).
- Android `ActivityResultHost`: the PAM activity implements it; a module
  created with that activity as its context starts a system screen
  (`launchForResult`, `launchIntentSenderForResult`) and receives the result.
- Android `dev.pam.nativeapp.text.PamTextProcessors`: one processor rewrites
  the spans of every `Text` before it is measured and drawn (the same
  `CharSequence` for both). A plugin installs it, e.g. EmojiCompat spans so
  emoji newer than the system font render on Android 7–12 instead of tofu,
  and calls `PamTextProcessors.changed()` when its results change (the emoji
  font finished loading): the host measures every text again and rebuilds the
  views once, like a font-scale change. The processor runs on the layout
  thread and must keep the characters (spans only); a failure or a changed
  length falls back to the plain text. The core ships no emoji font.
- Picture-in-Picture: `"android": { "pictureInPicture": true }` in the app's
  `pam-native.json` declares `android:supportsPictureInPicture` on the PAM
  activity. While the activity is in PiP, the host does not report it
  inactive: video keeps playing, PHP stays `Active` and the window resize
  reaches PHP as a `dimensions` change (lay out a PiP-sized screen there);
  closing the PiP window stops the activity as usual. Entering PiP is the
  feature's job (the calls plugin for a video call): the activity is an
  androidx `ComponentActivity`, so a module created with it calls
  `setPictureInPictureParams()` (`setAutoEnterEnabled(true)` on Android 12+)
  or `enterPictureInPictureMode()`, and listens with
  `addOnUserLeaveHintListener` (Android 8–11 manual entry) and
  `addOnPictureInPictureModeChangedListener` (to tell PHP to hide controls);
  it removes its listeners when the module closes. iOS PiP for calls is the
  calls plugin's (`AVPictureInPictureController`).

Moved out of the core in 1.46. The deprecated aliases under the old class
names are removed: import the plugin classes (the new names below). Only the
Drawer (`Navigation\Drawer*`, `UI\DrawerLayoutAndroid`,
`Routing\DrawerRegistrar`), Toast (`System\Toast*`) and `UI\WebView` aliases
remain, because `Route::drawer()` and the `<WebView>` template tag go through
them and throw `PluginException` naming the package when it is not installed.
The same applies to the notifications, media, auth and share-extension
classes listed in the 1.46.0 CHANGELOG.

| Old core class | Plugin | New class |
| --- | --- | --- |
| `System\Location`, `LocationError`, `LocationPosition`, `LocationServicesResult` | `pushinbr/pam-native-location` | `Pam\Native\Location\*` |
| `System\Contacts`, `Contact`, `System\Sms` | `pushinbr/pam-native-contacts` | `Pam\Native\Contacts\*` |
| `System\Sensors`, `SensorReading`, `SensorType` | `pushinbr/pam-native-sensors` | `Pam\Native\Sensors\*` |
| `System\AudioRecorder`, `AudioRecording`, `AudioRecordingProgress` | `pushinbr/pam-native-audio` | `Pam\Native\Audio\*` |
| `System\ImageEditor`, `ImageCropRatio`, `ImageFilterType`, `ImageTextLayerStyle` | media editor plugin | `Pam\Native\MediaEditor\*` |

The native module names (`location`, `contacts`, `sms`, `sensors`,
`audio-recorder`, `image-editor`) and their wire payloads did not change.

## Install and inspect

```bash
pam composer require vendor/maps-plugin
pam mobile plugin:doctor
pam mobile plugin:list
pam mobile codegen
pam mobile ios:prepare
```

`prepare`, `build`, `run`, and `dev` also run codegen automatically. The
resolved graph is written to `.pam-native/plugins.lock.json`, including package
versions and descriptor SHA-256 hashes. Commit the Composer lockfile; the PAM
lock is generated build evidence.

To try a package that is not published yet, add it from the app through a
Composer path repository that **copies** it and gives it a **fixed version**:

```bash
pam composer config repositories.maps '{"type":"path","url":"../maps-plugin","options":{"symlink":false,"versions":{"vendor/maps-plugin":"1.0.0"}}}'
pam composer require 'vendor/maps-plugin:^1.0'
```

A default path repository fails in three ways, in this order: Composer
reports no stable version (a path package is `dev-main`), the symlink it
creates points outside `vendor/` (refused by the build), and with a `@dev`
version the plugin lock refuses a version that is not an immutable release.
After changing the package, `pam composer reinstall vendor/maps-plugin` copies
it again (`update` keeps the old copy).

The complete working package is in
[`examples/community-plugin`](../examples/community-plugin).

## Composer contract

The package advertises one descriptor:

```json
{
    "name": "vendor/maps-plugin",
    "type": "pam-native-plugin",
    "require": {
        "php": "^8.5",
        "pushinbr/pam-native": "^1.54"
    },
    "autoload": {
        "psr-4": {
            "Vendor\\Maps\\": "src/"
        }
    },
    "extra": {
        "pam-native": {
            "plugin": "pam-native.plugin.json"
        }
    }
}
```

`pam-native.plugin.json` is strict and versioned:

```json
{
    "$schema": "vendor/pushinbr/pam-native/resources/pam-native.plugin.schema.json",
    "version": 1,
    "protocol": 1,
    "pamNative": {
        "minimum": "1.54.0",
        "maximumExclusive": "2.0.0"
    },
    "php": {
        "provider": "Vendor\\Maps\\MapsPluginProvider"
    },
    "android": {
        "namespace": "com.vendor.pam.maps",
        "minSdk": 26,
        "permissions": [
            "android.permission.ACCESS_FINE_LOCATION"
        ],
        "repositories": [
            "https://maven.vendor.example/releases"
        ],
        "dependencies": [
            "com.vendor:maps-android:4.2.0"
        ],
        "localAars": [
            "android/libs/closed-source-renderer.aar"
        ],
        "sourceDirs": [
            "android/src/main/kotlin"
        ],
        "resourceDirs": [
            "android/src/main/res"
        ],
        "assetDirs": [
            "android/src/main/assets"
        ],
        "jniLibDirs": [
            "android/src/main/jniLibs"
        ],
        "manifest": "android/src/main/AndroidManifest.xml",
        "consumerRules": "android/consumer-rules.pro"
    },
    "ios": {
        "minimumVersion": "15.0",
        "sourceDirs": ["ios/Sources"],
        "resourceDirs": ["ios/Resources"],
        "swiftPackages": [
            {
                "url": "https://github.com/vendor/mobile-sdk.git",
                "requirement": {"kind": 2, "value": "4.2.0"},
                "products": ["VendorMobile"]
            }
        ],
        "frameworks": ["AuthenticationServices"],
        "usageDescriptions": {
            "NSFaceIDUsageDescription": "Authenticate your account."
        },
        "entitlements": "ios/App.entitlements",
        "extensions": [
            {
                "kind": 1,
                "name": "MapsShareExtension",
                "bundleSuffix": "maps-share",
                "sourceDirs": ["ios/ShareExtension"],
                "infoPlist": "ios/ShareExtension/Info.plist"
            }
        ]
    },
    "idl": "pam-native.idl.json",
    "modules": [
        {
            "name": "maps.geocoder",
            "class": "com.vendor.pam.maps.GeocoderModule",
            "iosClass": "GeocoderModule"
        },
        {
            "name": "maps.position",
            "class": "com.vendor.pam.maps.PositionModule",
            "iosClass": "PositionModule"
        }
    ],
    "views": [
        {
            "name": "maps.route",
            "class": "com.vendor.pam.maps.RouteMapFactory",
            "iosClass": "RouteMapFactory"
        }
    ]
}
```

The descriptor above shows every key at once; drop the ones your plugin does
not need. `com.vendor:maps-android`, `maven.vendor.example`, the
`vendor/mobile-sdk` Swift package and the `VendorLocationSource` and
`VendorMapView` classes below stand for the SDK your plugin wraps. Each path
the descriptor names must exist in the package; `consumer-rules.pro` holds the
R8 keep rules your classes need and may be empty.

`pamNative` is the range of PAM Native releases the plugin supports. The build
refuses a plugin whose range does not cover the installed SDK, with
`plugin vendor/maps-plugin supports Pam Native 2.0.0 through 3.0.0, exclusive;
installed SDK is v1.55.1`: keep `minimum` at the oldest release you test and
`maximumExclusive` at the next major, and the `pushinbr/pam-native` constraint
in `composer.json` in step with `minimum`, so Composer never installs a core
the build refuses.

All paths are package-relative. PAM canonicalizes them and rejects traversal,
symlink escapes, oversized descriptors, duplicate binding names, incompatible
SDK/protocol ranges, non-HTTPS repositories, invalid Maven coordinates, and a
plugin `minSdk` above the app `minSdk`. A plugin `minSdk` may be 24 to 36 and
defaults to 24; an app that targets Android 7.x (`android.minSdk` 24) can only
use plugins that declare 24 or omit it, see [Android 7.x](android-min-sdk.md).

`ios.minimumVersion` is the oldest iOS the plugin's Swift code supports
(default 15.0). A plugin that needs a newer iOS than the app's
`ios.minimumVersion` only blocks iOS work (`ios:prepare`, iOS builds and
releases), with `plugin vendor/maps-plugin requires iOS 18.0, but the app
minimum is 15.0`; Android builds go on. `pam mobile doctor` and
`pam mobile ios:doctor` report it next to their other checks, and
`pam mobile doctor --fix` raises the app's `ios.minimumVersion` to the highest
minimum of the installed plugins (it never lowers it), for example
`ios.minimumVersion 15.0 → 18.0 (vendor/maps-plugin)`. Raising it drops the
iPhones on older iOS releases from the app, so say in your README which iOS
your plugin needs.

Maven View libraries and precompiled Compose/View AARs work through
`dependencies` or `localAars`. The plugin module participates in normal Android
manifest merging, resource processing, R8 consumer rules, and JNI packaging.
Plugin Kotlin sources and their dependencies compile with Kotlin 2.4 (the SDK
declares the Kotlin Gradle plugin 2.4.21 over the 2.2.10 that the Android
Gradle Plugin 9 bundles), so libraries built with Kotlin up to 2.4 work, and
the application packages the matching `kotlin-stdlib`.

`pam mobile ios:prepare` creates `.pam-native/ios/plugins.json` plus the local
`.pam-native/ios/PamNativePlugins` Swift Package. Requirement kinds are exact
`1`, from/up-to-next-major `2`, branch `3`, revision `4`, and
up-to-next-minor `5`. Extension kinds are share `1`, widget `2`, notification
service `3`, App Intents `4`, and Live Activity `5`. Values are append-only.

The generated package exposes one registry for runtime injection:

```swift
import PamNative
import PamNativePlugins

let runtime = PamRuntime(
    hostView: hostView,
    nativeModules: PamNativePluginRegistry.modules(),
    nativeViews: PamNativePluginRegistry.views(),
    reportError: reportError
)
```

Swift Package Manager compiles modules, views and resources. App extensions
still require signed Xcode application targets; their canonical source paths,
plist, entitlements, kind and bundle suffix are emitted in `plugins.json` for
the host target generator.

### Share sheets and per-application configuration

A plugin that receives content from other applications' share sheets declares
`share` instead of hardcoding intent filters or an activation rule. Set
`pamNative.minimum` (and the Composer requirement) to 1.16.0 or later; no
capability needs to be declared. Each
application then chooses the accepted types under `plugins.<configKey>` in its
`pam-native.json`:

```json
{
    "share": {
        "configKey": "shareExtension",
        "accept": ["*/*"],
        "multiple": true
    }
}
```

```json
{
    "plugins": {
        "shareExtension": {
            "accept": ["text/plain", "image/*", "video/*"],
            "multiple": ["image/*", "video/*"]
        }
    }
}
```

`accept` lists 1 to 16 lowercase MIME types and defaults to the plugin's
value. `multiple` is `true` (every accepted type may arrive several at once),
`false`, or the accepted types that may. During prepare Pam Native:

- adds one Android `SEND` intent filter per type to the launcher activity,
  with `SEND_MULTIPLE` only for the types in `multiple`, merged with
  `android.shareTargets`;
- replaces the `NSExtensionActivationRule` of the plugin's Share Extensions
  (kind `1`). `*/*` enables text, web URLs, files, images and movies;
  `text/plain` enables text and web URLs (Android delivers links as
  `text/plain`); `image/*` and `video/*` enable images and movies. Specific
  types such as `application/pdf` produce a `SUBQUERY` predicate over their
  type identifiers. Counts are 1 for single items and 8 (text, URLs, movies)
  or 32 (files, images) otherwise.

A `plugins` key that no installed plugin declares, two plugins sharing a
`configKey`, an invalid MIME type or a `multiple` type missing from `accept`
fails prepare. Keep validating received content in PHP: share sheets are an
untrusted input.

### Options an application turns on

Some capabilities cost every application that installs the plugin: a
foreground service and its permission (which the Play Console asks to
justify), a background mode that App Review checks, a sensitive permission.
When only some applications need one, declare it as an option instead of
putting it in the plugin's `android.manifest` or `ios.infoPlist`. Set
`pamNative.minimum` (and the Composer requirement) to 1.57.0 or later.

```json
{
    "options": {
        "configKey": "audio",
        "flags": {
            "backgroundPlayback": {
                "description": "Keep playing with the screen off, with lock-screen controls.",
                "android": { "manifest": "android/src/background/AndroidManifest.xml" },
                "ios": { "infoPlist": "ios/background/Info.plist" }
            }
        }
    }
}
```

Each flag has an Android manifest fragment, an Info.plist fragment, an
entitlements fragment (`ios.entitlements`, 1.60.0 or later), iOS app
extensions (`ios.extensions`, 1.61.0 or later), or any of them together
(package-relative paths), and an optional one-line `description`. A flag that
is useless without a [value](#values-an-application-sets) lists it in
`requires` (`"requires": ["receiptUrl"]`, 1.61.0 or later): prepare fails when
the application turns the flag on and leaves that field out, while
applications without the flag do not need it.
An application turns flags on in its `pam-native.json`:

```json
{
    "plugins": {
        "audio": { "backgroundPlayback": true }
    }
}
```

During prepare Pam Native:

- generates one more Gradle library per enabled flag with an Android
  fragment, made of that manifest alone, so the app's manifest merger adds
  its permissions, services and receivers;
- merges the Info.plist fragment of each enabled flag into `App/Info.plist`
  like the plugin's own `ios.infoPlist` (arrays such as `UIBackgroundModes`
  are unioned);
- merges the entitlements fragment of each enabled flag into the app's
  entitlements like the plugin's own `ios.entitlements`. Use it for a
  capability that needs the provisioning profile to allow it, such as Sign in
  with Apple (`com.apple.developer.applesignin`): a profile without the
  capability refuses an app that carries the entitlement, so a plugin-wide
  `ios.entitlements` would stop every other app from signing;
- adds the app extensions of each enabled flag, declared like the plugin's own
  `ios.extensions`. Every extension is one more bundle identifier the app has
  to register and sign, so a feature only some applications want (a
  Notification Service Extension, a widget) belongs in a flag;
- compiles the plugin's Swift target with the condition `PAM_OPTION_<FLAG>`
  for each enabled flag (`backgroundPlayback` becomes
  `PAM_OPTION_BACKGROUND_PLAYBACK`; 1.58.0 or later);
- records the enabled flags in `.pam-native/plugins.lock.json`;
- `pam-native plugin:doctor` shows each flag and whether it is on.

Wrap the Swift code that only an enabled flag needs, including its
`import`, in `#if PAM_OPTION_<FLAG>`. Applications that leave the flag off
then ship none of its symbols, strings or frameworks. This matters for App
Review: code for messaging, calling or other features an app does not offer
counts as hidden features (guideline 2.5.19), even when nothing calls it.
`pam-native plugin:harness` turns every flag on, so it compiles the guarded
code too. Kotlin has no conditional compilation: guard the Android behaviour
at runtime instead (see below).

A flag that is off, or an application that sets nothing, gets exactly the
build it had before. A flag the plugin does not declare, a value that is not
`true` or `false`, or a `configKey` another plugin (or the same plugin's
`share`) already uses fails prepare.

Classes the fragment names (a service, a receiver) live in the plugin's own
sources. At runtime, check that the capability is there instead of trusting
a flag of your own: on Android ask the `PackageManager` for the declared
component (or read a `<meta-data>` entry the fragment adds to
`<application>`), on iOS read `UIBackgroundModes` from the main bundle or rely
on the `#if PAM_OPTION_<FLAG>` condition.

### Firebase Cloud Messaging

The host app adds Firebase Cloud Messaging only when an installed plugin asks
for it (1.60.0 or later):

```json
{
    "android": { "firebaseMessaging": true },
    "ios": { "firebaseMessaging": true }
}
```

With the app's Firebase client file (`google-services.json`,
`GoogleService-Info.plist`) and a plugin that sets the field, prepare adds
`firebase-messaging` and the FCM service on Android, and on iOS links
`FirebaseMessaging`, bridges the FCM token and adds `aps-environment`. An
application can still turn it off on iOS with `"ios": { "firebaseMessaging":
false }`. Without a plugin that asks, the client file only configures
Firebase for the SDKs other plugins link (Analytics, Remote Config,
Crashlytics): the app gets no `POST_NOTIFICATIONS`, no C2DM receiver and no
push entitlement. `pushinbr/pam-native-notifications` asks for it; a plugin
that only reads the FCM token of an app that has push reaches
`FirebaseMessaging` at runtime and does not ask.

### Values an application sets

Some plugins need a value only the application knows: the privacy policy URL
Health Connect shows, a maps API key, a scope list. Declare it as a field of
`options`, and the application sets it next to the flags. Prepare checks it
before the build starts, instead of the plugin failing on the first call at
runtime. Set `pamNative.minimum` (and the Composer requirement) to 1.60.0 or
later.

```json
{
    "options": {
        "configKey": "health",
        "fields": {
            "privacyPolicyUrl": {
                "type": "url",
                "required": true,
                "description": "Privacy policy that Health Connect links to.",
                "android": { "resource": "pam_health_privacy_policy_url" },
                "ios": { "plistKey": "PamHealthPrivacyPolicyURL" }
            },
            "pageSize": {
                "type": "int",
                "default": 100,
                "android": { "manifestPlaceholder": "pamHealthPageSize" }
            }
        }
    }
}
```

`options` may declare `flags`, `fields` or both (up to 32 of each); a field
cannot have the name of a flag. Each field has:

- `type`: `string` (1 to 4096 bytes, no control characters), `url` (an
  `https://` URL without user info), `bool` or `int` (32-bit);
- `required` (default `false`) or a `default` of that type, not both;
- an optional one-line `description`, repeated in the error for a missing
  required field;
- at least one target: `android.resource`, `android.manifestPlaceholder`,
  `ios.plistKey`.

The application sets the values in its `pam-native.json`:

```json
{
    "plugins": {
        "health": { "privacyPolicyUrl": "https://example.com/privacy" }
    }
}
```

During prepare Pam Native:

- fails when a required field is missing, naming it
  (`pam-native.json plugins.health.privacyPolicyUrl is required by plugin
  vendor/health (…)`), when a value has the wrong type, or when its target
  would not keep the text as is: `${` anywhere or `@`/`?` at the start
  (spaces before them included) of a `string` or `url` with
  `android.manifestPlaceholder` (the manifest merger expands placeholders
  again, and Android reads `@`/`?` as a resource reference), and `$(` or `${` in one with `ios.plistKey` (Xcode expands
  build settings in `Info.plist`). The same checks apply to a `default`;
- writes `android.resource` into a generated resource directory of the
  plugin's Android library: a `<string>` for `string` and `url`, a `<bool>`
  or an `<integer>`. Read it with `R.string.<name>` (or `R.bool`,
  `R.integer`) in the plugin's Kotlin, and do not declare the same name in
  the plugin's own resources;
- sets `android.manifestPlaceholder` in the `manifestPlaceholders` of the
  plugin's library, so `${name}` in the plugin's `AndroidManifest.xml` gets
  the value. aapt2 types a manifest value by its text: in a `<meta-data
  android:value>`, `0123` and `0x10` become integers, `1.5` a float,
  `#ff0000` a color and `true` a boolean, so `getString()` returns `null` for
  them. Put free text (names, labels, keys that may look like numbers or
  colors) in `android.resource`, which keeps any text,
  and use a placeholder for values the manifest itself needs;
- sets `ios.plistKey` in `App/Info.plist`, as a string, a boolean or an
  integer. Read it with `Bundle.main.object(forInfoDictionaryKey:)`. A key
  that the host template or a plugin `Info.plist` already sets to another
  value fails prepare. The plugin's own iOS app extensions get the same keys
  in their `Info.plist` (1.61.0 or later): an extension runs in its own
  process, where `Bundle.main` is the extension;
- records in `.pam-native/plugins.lock.json` which fields have a value
  (`optionFields`), never the values; `pam-native plugin:doctor` shows each
  field as set, default or not set, also without the value.

A field that writes an Android resource or placeholder must be `required` or
have a `default`: the plugin's code and manifest refer to it in every build.
An optional field with only `ios.plistKey` and no value adds no key, so check
for `nil`. Two plugins cannot write the same resource, placeholder or
Info.plist key, and `CFBundle*` keys stay with the host.
`pam-native plugin:harness` builds the plugin with each field's default, or
with a sample of its type (`https://example.invalid/`, `harness`, `0`,
`false`).

The values end up in the APK and the IPA. Anyone with the app can read them,
so a field is no place for a secret: a maps API key is fine when the provider
restricts it to the app's package and signature.

## Component libraries

A package can ship single-file `.pam` components. Declare their directory
(package-relative) in the descriptor:

```json
{
    "php": {
        "provider": "Vendor\\Ui\\UiPluginProvider",
        "components": "components"
    }
}
```

Every component in it is registered at boot under its `#[Tag('…')]`, before
the providers run, and the build's component prebuild packs them with the
application's own, so a release build compiles none on the device. The
package's `src/app.css` is prepended to each of its components, the same way
an application's `src/app.css` is. `pushinbr/pam-native-ui` is built this way.

## PHP provider

Providers are registered in package-name order before the first render.
`register()` defines components; `boot()` starts work that depends on every
plugin being registered.

```php
<?php

declare(strict_types=1);

namespace Vendor\Maps;

use Pam\Native\Plugin\PluginProvider;
use Pam\Native\TemplateRegistry;
use Pam\Native\UI\CustomView;
use Pam\Native\UI\ViewEvent;

final class MapsPluginProvider implements PluginProvider
{
    public function register(): void
    {
        TemplateRegistry::component(
            'RouteMap',
            static fn (array $props, array $_children, ?object $_scope): CustomView => CustomView::make(
                'maps.route',
                [
                    'routeId' => (string) ($props['routeId'] ?? ''),
                    'interactive' => (bool) ($props['interactive'] ?? true),
                ],
            ),
        );
        // The template's handler gets the tapped route id, not the raw payload.
        TemplateRegistry::eventAdapter(
            'RouteMap',
            static fn (
                \Pam\Native\EventKind $_kind,
                \Closure $handler,
                array $_props,
            ): \Closure => static fn (string $payload): mixed => $handler(
                ViewEvent::fromPayload($payload)->string('routeId'),
            ),
        );
    }

    public function boot(): void
    {
    }
}
```

The application can then use a package as a tag library:

```xml
<Screen>
    <RouteMap
        routeId="$routeId"
        interactive="true"
        class="flex-1 rounded-xl"
    />
</Screen>
```

Providers are optional. A package can be PHP-only, Android-only, or combine
both sides. Event adapters run only for their registered tag and can translate
one bounded native payload into the package's documented PHP callback value.
Ancestor handlers are also carried as declarative composition context, which
lets compound component libraries bind item/trigger behavior before rendering.

## Native module

Android module constructors receive the Android `Context`. Implementations
compile against the stable `:plugin-api` library:

```kotlin title="android/src/main/kotlin/com/vendor/pam/maps/GeocoderModule.kt"
package com.vendor.pam.maps

import android.content.Context
import dev.pam.nativeapp.modules.ModuleCompletion
import dev.pam.nativeapp.modules.ModuleResultStatus
import dev.pam.nativeapp.modules.NativeModule
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue
import java.util.concurrent.Executors

class GeocoderModule(
    private val context: Context,
) : NativeModule {
    private val executor = Executors.newSingleThreadExecutor()

    override fun invoke(method: String, payload: ByteArray, completion: ModuleCompletion) {
        when (method) {
            "lookup" -> executor.execute {
                val query = (WireMap.decode(payload)["query"] as? WireValue.Text)?.value.orEmpty()
                if (query.isEmpty()) {
                    completion.complete(ModuleResultStatus.FAILURE, "lookup needs a query".toByteArray())
                    return@execute
                }
                // ... resolve the query ...
                completion.complete(
                    ModuleResultStatus.SUCCESS,
                    WireMap.encode(mapOf("label" to WireValue.Text(query))),
                )
            }
            else -> completion.complete(
                ModuleResultStatus.FAILURE,
                "Unknown method $method".toByteArray(),
            )
        }
    }
}
```

On iOS, a module listed with `iosClass` is a `public` class with a `public`
`init()` without arguments: the generated `PamNativePluginRegistry` creates
it as `GeocoderModule()`. `completion` may be called from any queue, once:

```swift title="ios/Sources/GeocoderModule.swift"
import Foundation
import PamNative

public final class GeocoderModule: NativeModule {
    private let queue = DispatchQueue(label: "com.vendor.pam.maps.geocoder")

    public init() {}

    public func invoke(method: String, payload: Data, completion: @escaping ModuleCompletion) {
        switch method {
        case "lookup":
            queue.async {
                guard case let .text(query)? = try? WireMap.decode(payload)["query"], !query.isEmpty else {
                    completion(.failure, Data("lookup needs a query".utf8))
                    return
                }
                // ... resolve the query ...
                let result = (try? WireMap.encode(["label": .text(query)])) ?? Data()
                completion(.success, result)
            }
        default:
            completion(.failure, Data("Unknown method \(method)".utf8))
        }
    }
}
```

PHP calls it without JSON:

```php
use Pam\Native\Modules\NativeModuleResult;
use Pam\Native\Modules\NativeModules;

NativeModules::call(
    'maps.geocoder',
    'lookup',
    ['query' => 'Av. Paulista'],
    function (NativeModuleResult $result): void {
        if ($result->succeeded()) {
            $coordinates = $result->values();
        }
    },
);
```

`call()` carries scalar maps through the bounded binary wire format.
`callRaw()` is available for a package-owned binary protocol.

A module that keeps runtime state (sockets, calls, event waiters, in-flight
work) implements `SurfaceRetirableModule`: when Android recreates
`PamActivity`, the old registry calls `retireSurface()` instead of `close()`.
See [android-activity-lifecycle.md](android-activity-lifecycle.md) for the
configuration changes that no longer recreate the Activity and those that
still do.

### Hot reload and pending prompts

`pam dev` restarts the PHP request when files change; a callback waiting for
a native prompt (a dialog, a biometric sheet, a picker) goes with it, and
completions for the old request are dropped. A module holding such a prompt
implements `dev.pam.nativeapp.modules.ReloadAwareModule` (PAM Native 1.53.7+)
and closes it in `prepareReload()`. Plugins that support older SDKs can
register a `dev.pam.nativeapp.HostEventListener` with
`HostEvents.register(...)` and do the same in its `prepareReload()`.

## Native view

Android view factory constructors also receive `Context`:

```kotlin title="android/src/main/kotlin/com/vendor/pam/maps/RouteMapFactory.kt"
package com.vendor.pam.maps

import android.content.Context
import android.view.View
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue
import dev.pam.nativeapp.views.NativeViewFactory

class RouteMapFactory(
    @Suppress("UNUSED_PARAMETER") context: Context,
) : NativeViewFactory {
    override fun create(context: Context, emit: (ByteArray) -> Unit): View =
        VendorMapView(context).apply {
            onRouteTap { routeId ->
                emit(WireMap.encode(mapOf("routeId" to WireValue.Text(routeId))))
            }
        }

    override fun update(view: View, properties: Map<String, WireValue>) {
        (view as VendorMapView).routeId =
            (properties["routeId"] as? WireValue.Text)?.value.orEmpty()
    }

    override fun release(view: View) {
        (view as VendorMapView).close()
    }
}
```

On iOS, the factory listed with `iosClass` follows the same rules as a module:

```swift title="ios/Sources/RouteMapFactory.swift"
import Foundation
import PamNative
import UIKit

public final class RouteMapFactory: NativeViewFactory {
    public init() {}

    public func create(context: AnyObject?, emit: @escaping (Data) -> Void) -> UIView {
        let view = VendorMapView(frame: .zero)
        view.onRouteTap = { routeId in
            if let payload = try? WireMap.encode(["routeId": .text(routeId)]) {
                emit(payload)
            }
        }
        return view
    }

    public func update(view: UIView, properties: [String: WireValue]) {
        guard let map = view as? VendorMapView else { return }
        if case let .text(routeId)? = properties["routeId"] {
            map.routeId = routeId
        } else {
            map.routeId = ""
        }
    }

    public func release(view: UIView) {
        (view as? VendorMapView)?.close()
    }
}
```

`emit` sends a payload to the handler the PHP side registered on the
`CustomView`. `onViewEvent()` hands that handler the decoded `ViewEvent`:

```php
use Pam\Native\UI\CustomView;
use Pam\Native\UI\ViewEvent;

CustomView::make('maps.route', ['routeId' => $routeId])
    ->onViewEvent(static function (ViewEvent $event) use ($onRouteTap): void {
        $onRouteTap($event->string('routeId'));
    });
```

`ViewEvent` reads the map the native side encoded:

- `values()` returns every value;
- `has()` tells you if a key is present;
- `string()`, `int()`, `float()` and `bool()` return the value, or the
  default you pass when the key is missing or holds another type. `float()`
  also accepts an integer.

A payload that is not a wire map throws `InvalidArgumentException` before
your handler runs. `onNativeEvent()` still passes the raw string, and
`ViewEvent::fromPayload()` decodes it. A module's answer is decoded by
`NativeModuleResult::values()`, which returns an empty array when the module
answered without values. Plugins should not use the `Pam\Native\Internal\Wire`
class: it is internal to the core, and plugins can rely on it only until
the next minor release.

PAM guarantees `create`, `update`, and `release` run on Android's UI thread
and on the iOS main thread.
Network, disk, large decoding, and other blocking work must leave that thread.
Native gesture recognition, focus, scrolling, pressed state, and view-local
animations should remain on it.

## Events

A module answers each call once. To stream values (location fixes, sensor
readings, download progress), PAM Native modules use a **watch / next / stop**
protocol over three methods, and the plugin API ships the channel the core
modules use, `WatchChannel`:

- `watch` starts the source and answers once it runs;
- `next` answers with the next value, now if one is queued, or as soon as the
  source offers one. There is one reader: a second `next` while one is pending
  fails;
- `stop` (or any later `watch`) closes the channel: a pending `next` fails with
  `Observation stopped`, which tells the PHP loop to end.

The channel keeps at most **4** values that nobody has read yet. When a fifth
arrives, the oldest is dropped: a slow PHP reader sees recent values, never an
unbounded backlog. Send snapshots (the current position, the bytes received so
far) rather than deltas, so a dropped value loses nothing.

Android:

```kotlin title="android/src/main/kotlin/com/vendor/pam/maps/PositionModule.kt"
package com.vendor.pam.maps

import android.content.Context
import dev.pam.nativeapp.modules.ModuleCompletion
import dev.pam.nativeapp.modules.ModuleResultStatus
import dev.pam.nativeapp.modules.NativeModule
import dev.pam.nativeapp.modules.WatchChannel
import dev.pam.nativeapp.protocol.WireMap
import dev.pam.nativeapp.protocol.WireValue

class PositionModule(
    private val context: Context,
) : NativeModule {
    private val lock = Any()
    private var channel: WatchChannel? = null
    private var source: VendorLocationSource? = null

    override fun invoke(method: String, payload: ByteArray, completion: ModuleCompletion) {
        when (method) {
            "watch" -> {
                val next = WatchChannel()
                val started = VendorLocationSource(context) { latitude, longitude ->
                    next.offer(WireMap.encode(mapOf(
                        "lat" to WireValue.Decimal(latitude),
                        "lng" to WireValue.Decimal(longitude),
                    )))
                }
                replace(next, started)
                completion.complete(ModuleResultStatus.SUCCESS, ByteArray(0))
            }
            "next" -> {
                val current = synchronized(lock) { channel }
                if (current == null) {
                    completion.complete(ModuleResultStatus.FAILURE, "Not watching".toByteArray())
                } else {
                    current.next(completion)
                }
            }
            "stop" -> {
                replace(null, null)
                completion.complete(ModuleResultStatus.SUCCESS, ByteArray(0))
            }
            else -> completion.complete(ModuleResultStatus.FAILURE, "Unknown method $method".toByteArray())
        }
    }

    private fun replace(nextChannel: WatchChannel?, nextSource: VendorLocationSource?) {
        val (oldChannel, oldSource) = synchronized(lock) {
            val old = channel to source
            channel = nextChannel
            source = nextSource
            old
        }
        oldSource?.close()
        oldChannel?.close()
    }
}
```

iOS:

```swift title="ios/Sources/PositionModule.swift"
import Foundation
import PamNative

public final class PositionModule: NativeModule {
    private let lock = NSLock()
    private var channel: WatchChannel?
    private var source: VendorLocationSource?

    public init() {}

    public func invoke(method: String, payload: Data, completion: @escaping ModuleCompletion) {
        switch method {
        case "watch":
            let next = WatchChannel()
            let started = VendorLocationSource { latitude, longitude in
                if let value = try? WireMap.encode(["lat": .decimal(latitude), "lng": .decimal(longitude)]) {
                    next.offer(value)
                }
            }
            replace(channel: next, source: started)
            completion(.success, Data())
        case "next":
            lock.lock()
            let current = channel
            lock.unlock()
            if let current {
                current.next(completion)
            } else {
                completion(.failure, Data("Not watching".utf8))
            }
        case "stop":
            replace(channel: nil, source: nil)
            completion(.success, Data())
        default:
            completion(.failure, Data("Unknown method \(method)".utf8))
        }
    }

    private func replace(channel nextChannel: WatchChannel?, source nextSource: VendorLocationSource?) {
        lock.lock()
        let oldChannel = channel
        let oldSource = source
        channel = nextChannel
        source = nextSource
        lock.unlock()
        oldSource?.close()
        oldChannel?.close()
    }
}
```

On the PHP side, the facade calls `next` again after each value, until it
fails:

```php title="src/Position.php"
<?php

declare(strict_types=1);

namespace Vendor\Maps;

use Closure;
use Pam\Native\Modules\NativeModuleResult;
use Pam\Native\Modules\NativeModules;

final class Position
{
    /** @param Closure(float, float): void $onFix latitude, longitude */
    public static function watch(Closure $onFix): void
    {
        NativeModules::call('maps.position', 'watch', [], static function (NativeModuleResult $result) use ($onFix): void {
            if ($result->succeeded()) {
                self::next($onFix);
            }
        });
    }

    public static function stop(): void
    {
        NativeModules::call('maps.position', 'stop', [], static function (NativeModuleResult $result): void {
        });
    }

    /** @param Closure(float, float): void $onFix */
    private static function next(Closure $onFix): void
    {
        NativeModules::call('maps.position', 'next', [], static function (NativeModuleResult $result) use ($onFix): void {
            if (!$result->succeeded()) {
                return; // stopped
            }
            $fix = $result->values();
            $onFix((float) ($fix['lat'] ?? 0.0), (float) ($fix['lng'] ?? 0.0));
            self::next($onFix);
        });
    }
}
```

For an event that belongs to one view (a tap on the map, a gesture), use the
view's `emit` instead: it reaches that view's `onNativeEvent()` handler without
a module call.

## Background data-only push

Android plugins can react to FCM data-only delivery while PHP is suspended.
Declare a package-private receiver in the plugin manifest:

```xml
<receiver
    android:name=".CallPushReceiver"
    android:enabled="true"
    android:exported="false">
    <intent-filter>
        <action android:name="dev.pam.nativeapp.action.PUSH_RECEIVED" />
    </intent-filter>
</receiver>
```

Read its bounded extras through the stable `BackgroundPush` constants from the
plugin API:

```kotlin
class CallPushReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != BackgroundPush.ACTION_RECEIVED) return
        val data = JSONObject(
            intent.getStringExtra(BackgroundPush.EXTRA_DATA_JSON) ?: "{}",
        )
        // Schedule the call notification or other bounded native work.
    }
}
```

The broadcast is explicitly restricted to the current application package.
Receivers must remain `exported="false"` and should finish synchronously or
delegate longer work to WorkManager. PAM persists the same event for normal
PHP `PushNotifications` delivery, so the native hook complements rather than
replaces application routing.

### FCM registration token refresh

The optional Firebase service also forwards `onNewToken` through
`BackgroundPush.ACTION_TOKEN_REFRESHED`
(`dev.pam.nativeapp.action.PUSH_TOKEN_REFRESHED`). Add that action to a plugin's
manifest receiver with `android:exported="false"`, and read the opaque token from
`BackgroundPush.EXTRA_TOKEN` (`dev.pam.nativeapp.push.TOKEN`). The receiver does
not depend on PHP or dynamic plugin registration, so it can accept a refresh
before the plugin has been loaded by the runtime.

`BackgroundPush.tokenRefreshedIntent(context, token)` returns a package-restricted
intent, or `null` for a blank token or one longer than 8,192 characters. Accepted
tokens are preserved exactly, never truncated. The SDK does not log the token,
store account credentials, contact application endpoints or poll for changes.
The receiving plugin owns durable storage, authenticated registration and any
bounded retry work; it must not log token contents or perform network requests
inside `onReceive`. This event does not imply that a user is signed in. Declare
the manifest receiver rather than relying only on a receiver registered after
the UI starts.

## Start with the plugin kit

[`pushinbr/pam-native-plugin-kit`](https://github.com/push-in/pam-native-plugin-kit)
scaffolds a package with Android, iOS, PHP, tests and CI, instead of writing
the files above by hand:

```bash
pam composer require --dev pushinbr/pam-native-plugin-kit
pam exec vendor/bin/pam-native-plugin new acme/pam-native-maps ./pam-native-maps
pam exec vendor/bin/pam-native-plugin validate ./pam-native-maps/pam-native.plugin.json
pam exec vendor/bin/pam-native-plugin conformance ./pam-native-maps
```

`validate` checks the descriptor and that its paths exist. `conformance`
audits the package (descriptor, typed IDL and its PHP, Kotlin and Swift
bindings, native sources, test entry point) and prints one line per check,
or a JSON report with `--json`. It compiles and runs nothing: native builds
belong to the plugin's CI, as below.

## Build and test a plugin on its own

PHP code that calls native modules is tested without a device:
[`pushinbr/pam-native-testing`](https://github.com/push-in/pam-native-testing)
replaces the native bridge in PHPUnit.

```php title="tests/PositionTest.php"
<?php

declare(strict_types=1);

use Vendor\Maps\Position;
use Pam\Native\Testing\NativeTestHarness;
use PHPUnit\Framework\TestCase;

final class PositionTest extends TestCase
{
    protected function tearDown(): void
    {
        NativeTestHarness::uninstall();
    }

    public function testFixesArriveUntilTheWatchStops(): void
    {
        $native = NativeTestHarness::install()
            ->succeed('maps.position', 'watch')
            ->succeed('maps.position', 'next', ['lat' => -23.55, 'lng' => -46.63])
            ->fail('maps.position', 'next', 'Observation stopped');

        $fixes = [];
        Position::watch(static function (float $lat, float $lng) use (&$fixes): void {
            $fixes[] = [$lat, $lng];
        });

        self::assertSame([[-23.55, -46.63]], $fixes);
        $native->assertCalled('maps.position', 'next', 2);
        $native->assertSatisfied();
    }
}
```

Calls nobody stubbed fail at once, and `assertSatisfied()` catches unused
answers. `DispatchMode::Deferred` with `flushOne()` holds answers back to test
ordering and cancellation.

A plugin repository compiles its native code without an application:

```bash
composer install
vendor/bin/pam-native plugin:harness
vendor/pushinbr/pam-native/android/gradlew -p .pam-native/harness/android \
    harnessAssemble harnessTest harnessLint

# macOS
cd .pam-native/harness/PamNativeHarness && xcodebuild -scheme PamNativeHarness \
    -destination 'generic/platform=iOS Simulator' CODE_SIGNING_ALLOWED=NO build
```

`plugin:harness` reads the package's `composer.json` and
`pam-native.plugin.json`, validates the descriptor as `prepare` validates
installed plugins, and writes `.pam-native/harness/`:

- `android/`: a Gradle build with the SDK's `plugin-api` and the module that
  the CLI generates for applications (`:pam-plugin-0`): same namespace,
  `minSdk`, sources, resources, Maven dependencies and lint options
  (`abortOnError`, `warningsAsErrors`). A debug manifest declares the
  plugin's `android.permissions`, which applications get in their manifest,
  so lint checks calls against them. `harnessAssemble`, `harnessTest` and
  `harnessLint` run `assembleDebug`, `testDebugUnitTest` and `lintDebug` on
  the plugin module.
- `PamNativeHarness/`: the `PamNativePlugins` Swift package that
  `ios:prepare` generates, on the SDK's `PamNative` package, and the
  `PamNativeHarness` package, which also compiles the sources of each app
  extension.

Through `vendor/bin/pam-native`, the harness builds against the
`pushinbr/pam-native` release that Composer installed in the package. Set
`PAM_NATIVE_HOME` to build against another SDK directory.

JVM unit tests live in `android/src/test/kotlin` (or `java`, with
`resources`) and run with JUnit 4. Test-only dependencies and options go in
`android/harness.gradle.kts`, which the harness appends to the module script:

```kotlin
android {
    testOptions.unitTests.isReturnDefaultValues = true
}

dependencies {
    testImplementation("org.json:json:20250517")
}
```

Add `.pam-native/` to the package's `.gitignore`. `plugin:harness
path/to/app` builds the plugins an application installed in the same way,
without their tests and harness scripts.

## Compatibility policy

- Descriptor version, wire protocol, statuses, and operation kinds are
  sequential integers beginning at `1`.
- A package declares a closed SDK interval with `minimum` and
  `maximumExclusive`.
- Binding names are globally unique across the app and installed packages.
- Plugin API changes require a protocol or compatibility-range change.
- Packages should test against the lowest and newest SDK versions they claim.

PAM deliberately does not execute arbitrary package-provided Gradle scripts.
The declared integration surface covers source, View/Compose AARs, Maven
dependencies, resources, assets, manifests, JNI, and R8 while keeping builds
auditable. `android/harness.gradle.kts` is no exception: only `plugin:harness`
reads it, and only on the package's own checkout.


### Core extraction, wave two (1.46)

| Capability | Package | Canonical PHP namespace |
| --- | --- | --- |
| Notifications | pushinbr/pam-native-notifications | Pam\Native\Notifications (domain builders under Contracts) |
| Media library/capture/view capture | pushinbr/pam-native-media | Pam\Native\Media |
| Incoming shares | pushinbr/pam-native-share-extension | Pam\Native\ShareExtension |
| Biometrics compatibility | pushinbr/pam-native-auth | Pam\Native\Auth\LegacyBiometrics |
| WebView | pushinbr/pam-native-webview | Pam\Native\WebView |

The core ships aliases for one minor version. Removing a plugin makes its old
PHP facade fail with the exact Composer package to install. Existing numeric
protocol keys and native module names remain reserved. WebView's reserved node
uses the registered `webview` factory and the generic `NativePropertyView`
bridge; core layout still handles its ordinary Element properties.
