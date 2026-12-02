use std::collections::{BTreeMap, BTreeSet, HashMap, HashSet};
use std::ffi::{OsStr, OsString};
use std::fs;
use std::io::{Read, Write};
use std::net::TcpListener;
use std::path::{Component, Path, PathBuf};
use std::process::{Command, ExitStatus, Stdio};
use std::sync::atomic::{AtomicBool, Ordering};
use std::time::{Duration, Instant, SystemTime};

use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};

#[path = "plugin_share.rs"]
mod plugin_share;

#[path = "android_dev_port.rs"]
mod android_dev_port;

#[path = "android_dev_adb.rs"]
mod android_dev_adb;

#[path = "dev_sync.rs"]
mod dev_sync;

const MANIFEST_NAME: &str = "pam-native.json";
const DEFAULT_PORT: u16 = 39_100;
const MAX_PROJECT_FILES: usize = 10_000;
const MAX_FILE_BYTES: u64 = 8 * 1024 * 1024;
const MAX_PROJECT_BYTES: u64 = 128 * 1024 * 1024;
const MAX_UPDATE_BUNDLE_BYTES: usize = 256 * 1024 * 1024;
const PLUGIN_PROTOCOL_VERSION: u32 = 1;
const PLUGIN_CAPABILITIES: [&str; 5] = [
    "compiler.freeze.v1",
    "plugins.composer.v1",
    "renderer.incremental.v1",
    "runtime.modules.v1",
    "wire.binary.v1",
];
const PLUGIN_LOCK_VERSION: u32 = 1;
const PLUGIN_MANIFEST_MAX_BYTES: u64 = 1024 * 1024;
const RUNTIME_LOCK_VERSION: u32 = 1;
const MAX_ANDROID_RUNTIME_ARCHIVE_BYTES: u64 = 1024 * 1024 * 1024;
const MAX_CHECKSUM_BYTES: u64 = 4 * 1024;
const ADB_INSTALL_ATTEMPTS: usize = 12;
const ADB_INSTALL_SERVICE_POLLS: usize = 60;
const ADB_INSTALL_SERVICE_POLL_INTERVAL: Duration = Duration::from_secs(2);
const ADB_INSTALL_RECOVERY_INTERVAL: Duration = Duration::from_secs(5);
const ADB_LAUNCH_ATTEMPTS: usize = 120;
const ADB_LAUNCH_RETRY_INTERVAL: Duration = Duration::from_secs(2);

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
enum BuildMode {
    Debug = 1,
    Release = 2,
}

impl BuildMode {
    fn gradle_task(self, installable: bool) -> &'static str {
        match (self, installable) {
            (Self::Debug, _) => "assembleDebug",
            (Self::Release, true) => "assembleBenchmark",
            (Self::Release, false) => "assembleRelease",
        }
    }

    fn directory(self, installable: bool) -> &'static str {
        match (self, installable) {
            (Self::Debug, _) => "debug",
            (Self::Release, true) => "benchmark",
            (Self::Release, false) => "release",
        }
    }

    fn artifact_label(self, installable: bool) -> &'static str {
        self.directory(installable)
    }
}

#[derive(Clone, Copy, Debug, Eq, Hash, PartialEq)]
enum AndroidAbi {
    Arm64 = 1,
    X86_64 = 2,
    /// 32-bit ARM phones and TVs. PAM's 32-bit PHP runtimes keep 64-bit
    /// integers, so the PHP SDK runs unchanged.
    ArmV7 = 3,
    /// 32-bit x86 (old emulators and Chromebooks).
    X86 = 4,
}

impl AndroidAbi {
    fn parse(value: &str) -> Result<Self, String> {
        match value {
            "arm64-v8a" | "arm64" | "aarch64" => Ok(Self::Arm64),
            "x86_64" | "x64" => Ok(Self::X86_64),
            "armeabi-v7a" | "armv7" | "arm" => Ok(Self::ArmV7),
            "x86" | "i686" => Ok(Self::X86),
            _ => Err(format!(
                "unsupported Android ABI {value:?}; expected arm64-v8a, armeabi-v7a, x86 or x86_64"
            )),
        }
    }

    fn android(self) -> &'static str {
        match self {
            Self::Arm64 => "arm64-v8a",
            Self::X86_64 => "x86_64",
            Self::ArmV7 => "armeabi-v7a",
            Self::X86 => "x86",
        }
    }

    fn rust_target(self) -> &'static str {
        match self {
            Self::Arm64 => "aarch64-linux-android",
            Self::X86_64 => "x86_64-linux-android",
            Self::ArmV7 => "armv7-linux-androideabi",
            Self::X86 => "i686-linux-android",
        }
    }

    fn clang(self) -> &'static str {
        match self {
            Self::Arm64 => "aarch64-linux-android24-clang",
            Self::X86_64 => "x86_64-linux-android24-clang",
            Self::ArmV7 => "armv7a-linux-androideabi24-clang",
            Self::X86 => "i686-linux-android24-clang",
        }
    }

    fn is_32_bit(self) -> bool {
        matches!(self, Self::ArmV7 | Self::X86)
    }
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct NativeManifest {
    #[serde(rename = "$schema", default)]
    _schema: Option<String>,
    version: u32,
    application_id: String,
    name: String,
    entry: PathBuf,
    #[serde(default)]
    runtime: RuntimeRequest,
    #[serde(default = "default_version_code")]
    version_code: u32,
    #[serde(default = "default_version_name")]
    version_name: String,
    /// Where the app ships: `android`, `ios`, `android-tv` (Android TV,
    /// Google TV, Fire TV), `tizen` (Samsung) and `webos` (LG). The default is the two phone platforms.
    #[serde(default = "default_targets")]
    targets: Vec<AppTarget>,
    #[serde(default)]
    android: AndroidOptions,
    #[serde(default)]
    ios: IosOptions,
    #[serde(default)]
    #[allow(dead_code)]
    web: crate::web_tv::WebOptions,
    #[serde(default)]
    appearance: crate::appearance::AppearanceOptions,
    /// Compile-time theme: `tokens` names a project `.css` file of
    /// `:root { --token: value; }` declarations that component libraries
    /// (PAM Native UI) and the app's own components resolve their tokens from.
    #[serde(default)]
    theme: ThemeOptions,
    /// LogBox-style runtime error overlay: `true` (debug builds only, the
    /// default), `false` (never; debug builds use the release fallback) or
    /// `"always"` (also in release builds, for internal QA builds).
    #[serde(default)]
    dev_error_overlay: DevErrorOverlay,
    #[serde(default)]
    modules: Vec<NativeModule>,
    #[serde(default)]
    views: Vec<NativeView>,
    /// Per-application plugin configuration, keyed by the `configKey` a
    /// plugin declares (for example `plugins.shareExtension`).
    #[serde(default)]
    plugins: BTreeMap<String, serde_json::Value>,
    /// Where route paths are reachable from (custom schemes, https hosts);
    /// Android/iOS deep links are derived from `routes.php` paths.
    #[serde(default)]
    links: Option<crate::routes::LinkOptions>,
    /// Route compiler options (routes file, generated namespace/output).
    #[serde(default)]
    routes: Option<crate::routes::RoutesOptions>,
    /// Outgoing links (`Linking::open()`/`canOpen()`).
    #[serde(default)]
    linking: LinkingOptions,
}

/// `linking` in pam-native.json: what `Linking::open()` may hand to other apps.
#[derive(Clone, Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct LinkingOptions {
    /// URI schemes opened besides https, http, mailto, tel and geo (for
    /// example `otpauth` for authenticator apps). Android gets a matching
    /// `<queries>` entry and iOS `LSApplicationQueriesSchemes`, so
    /// `Linking::canOpen()` sees the apps that handle them.
    #[serde(default)]
    open_schemes: Vec<String>,
}

/// Schemes `Linking::open()` always accepts.
const DEFAULT_OPEN_SCHEMES: &[&str] = &["https", "http", "mailto", "tel", "geo"];

/// Schemes that reach local files, other apps' private components or script
/// and never become openable through `linking.openSchemes`.
const BLOCKED_OPEN_SCHEMES: &[&str] = &[
    "file",
    "content",
    "intent",
    "android-app",
    "javascript",
    "vbscript",
    "data",
    "blob",
    "about",
    "jar",
];

impl LinkingOptions {
    fn validate(&self) -> Result<(), String> {
        let mut seen = BTreeSet::new();
        for scheme in &self.open_schemes {
            if !valid_uri_scheme(scheme) || scheme.to_ascii_lowercase() != *scheme {
                return Err(format!(
                    "invalid linking.openSchemes entry {scheme:?}; expected a lower-case URI scheme such as otpauth"
                ));
            }
            if BLOCKED_OPEN_SCHEMES.contains(&scheme.as_str()) {
                return Err(format!(
                    "linking.openSchemes cannot include {scheme:?}: it reaches local files, app components or script"
                ));
            }
            if DEFAULT_OPEN_SCHEMES.contains(&scheme.as_str()) || !seen.insert(scheme.as_str()) {
                return Err(format!(
                    "linking.openSchemes entry {scheme:?} is a default or repeated scheme"
                ));
            }
        }
        Ok(())
    }
}

#[derive(Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct ThemeOptions {
    #[serde(default)]
    tokens: Option<String>,
}

#[derive(Clone, Copy, Debug, Deserialize, Eq, PartialEq)]
#[serde(rename_all = "kebab-case")]
enum AppTarget {
    Android,
    Ios,
    AndroidTv,
    /// Samsung TVs (Tizen), built by `pam-native tizen:build`.
    Tizen,
    /// LG TVs (webOS), built by `pam-native webos:build`.
    Webos,
}

fn default_targets() -> Vec<AppTarget> {
    vec![AppTarget::Android, AppTarget::Ios]
}

impl NativeManifest {
    fn targets_android_tv(&self) -> bool {
        self.targets.contains(&AppTarget::AndroidTv)
    }
}

/// `android.tv`: how the APK presents itself on Android TV.
#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct AndroidTvOptions {
    /// 320x180 PNG shown in the TV launcher (16:9, the app name in it);
    /// without one the launcher icon is drawn on the app background.
    #[serde(default)]
    banner: Option<PathBuf>,
    /// Keep content inside 5% margins where TVs may crop the picture.
    #[serde(default = "default_true")]
    overscan: bool,
}

impl Default for AndroidTvOptions {
    fn default() -> Self {
        Self {
            banner: None,
            overscan: true,
        }
    }
}

fn default_true() -> bool {
    true
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct RuntimeRequest {
    #[serde(default = "default_php_series")]
    php: String,
    #[serde(default = "default_runtime_channel")]
    channel: String,
}

impl Default for RuntimeRequest {
    fn default() -> Self {
        Self {
            php: default_php_series(),
            channel: default_runtime_channel(),
        }
    }
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct RuntimeCatalog {
    schema_version: u32,
    default: String,
    channels: std::collections::BTreeMap<String, String>,
    releases: std::collections::BTreeMap<String, RuntimeRelease>,
}

#[derive(Clone, Debug, Deserialize, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct RuntimeRelease {
    php_version: String,
    runtime_revision: u32,
    source_url: String,
    source_sha256: String,
    android_api: u32,
    ndk_version: String,
    #[serde(default = "default_ios_minimum_version")]
    ios_minimum_version: String,
    extensions: Vec<String>,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
struct RuntimeLock<'a> {
    schema_version: u32,
    runtime_id: &'a str,
    php_version: &'a str,
    runtime_revision: u32,
    channel: &'a str,
    source_sha256: &'a str,
    android_api: u32,
    ndk_version: &'a str,
    extensions: &'a [String],
}

struct ResolvedRuntime {
    id: String,
    release: RuntimeRelease,
    root: PathBuf,
    ios_root: PathBuf,
    tvos_root: PathBuf,
}

/// The Apple platform a host app is prepared for: tvOS reuses the iOS host
/// with tvOS build settings and the runtime built by `build.sh tvos`.
#[derive(Clone, Copy, PartialEq, Eq, Debug)]
enum AppleOs {
    Ios,
    Tvos,
}

impl AppleOs {
    fn name(self) -> &'static str {
        match self {
            AppleOs::Ios => "iOS",
            AppleOs::Tvos => "tvOS",
        }
    }

    fn directory(self) -> &'static str {
        match self {
            AppleOs::Ios => "ios",
            AppleOs::Tvos => "tvos",
        }
    }

    fn runtime_root(self, runtime: &ResolvedRuntime) -> &Path {
        match self {
            AppleOs::Ios => &runtime.ios_root,
            AppleOs::Tvos => &runtime.tvos_root,
        }
    }

    fn simulator_sdk(self) -> &'static str {
        match self {
            AppleOs::Ios => "iphonesimulator",
            AppleOs::Tvos => "appletvsimulator",
        }
    }

    fn simulator_destination(self) -> &'static str {
        match self {
            AppleOs::Ios => "generic/platform=iOS Simulator",
            AppleOs::Tvos => "generic/platform=tvOS Simulator",
        }
    }
}

/// The tvOS deployment target of the host app (the renderer's minimum).
const TVOS_MINIMUM: &str = "15.0";

fn default_php_series() -> String {
    "8.5".to_owned()
}

fn default_runtime_channel() -> String {
    "stable".to_owned()
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct AndroidOptions {
    #[serde(default = "default_min_sdk")]
    min_sdk: u32,
    #[serde(default = "default_target_sdk")]
    target_sdk: u32,
    #[serde(default)]
    debug_application_id_suffix: Option<String>,
    #[serde(default = "default_debug_firebase")]
    debug_firebase: bool,
    /// Suffix for the installable release-optimized (`benchmark`) variant, so
    /// profiling builds install beside production. Such builds omit Firebase.
    #[serde(default)]
    benchmark_application_id_suffix: Option<String>,
    #[serde(default)]
    permissions: Vec<String>,
    #[serde(default)]
    deep_links: Vec<AndroidDeepLink>,
    #[serde(default)]
    share_targets: Vec<String>,
    /// Orientations the main activity may take on phones. Empty keeps the
    /// platform default (follow the sensor and the user's rotation lock).
    /// Android 16+ ignores the lock on large screens (sw >= 600dp).
    #[serde(default)]
    orientations: Vec<IosOrientation>,
    /// Package visibility (`<queries>`, Android 11+) the application needs,
    /// e.g. to ask whether a share target app is installed.
    #[serde(default)]
    queries: AndroidQueries,
    /// `android:supportsPictureInPicture` on the main activity. The core keeps
    /// rendering and playing while in PiP; entering it (and the PiP params)
    /// belongs to the feature that wants it (e.g. the calls plugin).
    #[serde(default)]
    picture_in_picture: bool,
    /// Bottom safe-area inset (dp) used when Android reports none, like React
    /// Native apps' `getBottomSafeInset()` fallback. 0 disables it.
    #[serde(default)]
    safe_area_bottom_fallback: u32,
    /// Adaptive launcher icon; the system splash screen (Android 12+) draws
    /// it too unless `appearance.splash` sets its own icon.
    #[serde(default)]
    icon: Option<crate::app_icon::AndroidIcon>,
    #[serde(default)]
    tv: AndroidTvOptions,
}

#[derive(Debug, Clone, Copy, Default, PartialEq, Eq)]
enum DevErrorOverlay {
    Off,
    #[default]
    Debug,
    Always,
}

impl DevErrorOverlay {
    /// Value of `R.integer.pam_dev_error_overlay` read by the Android host.
    fn resource_value(self) -> u8 {
        match self {
            Self::Off => 0,
            Self::Debug => 1,
            Self::Always => 2,
        }
    }
}

impl<'de> Deserialize<'de> for DevErrorOverlay {
    fn deserialize<D: serde::Deserializer<'de>>(deserializer: D) -> Result<Self, D::Error> {
        #[derive(Deserialize)]
        #[serde(untagged)]
        enum Raw {
            Flag(bool),
            Text(String),
        }
        match Raw::deserialize(deserializer)? {
            Raw::Flag(true) => Ok(Self::Debug),
            Raw::Flag(false) => Ok(Self::Off),
            Raw::Text(text) if text == "always" => Ok(Self::Always),
            Raw::Text(text) if text == "debug" => Ok(Self::Debug),
            Raw::Text(text) if text == "off" => Ok(Self::Off),
            Raw::Text(text) => Err(serde::de::Error::custom(format!(
                "devErrorOverlay must be true, false, \"debug\", \"off\" or \"always\", got \"{text}\""
            ))),
        }
    }
}

/// `res/values/pam_error_overlay.xml` (bundled default: debug builds only).
fn error_overlay_resources(mode: DevErrorOverlay) -> String {
    format!(
        "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- Generated from pam-native.json \"devErrorOverlay\" by the PAM Native CLI. -->\n<resources>\n    <integer name=\"pam_dev_error_overlay\">{}</integer>\n</resources>\n",
        mode.resource_value()
    )
}

/// `res/values/pam_safe_area.xml` (bundled default: fallback 0).
fn safe_area_resources(bottom_fallback: u32) -> String {
    format!(
        "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- Generated from pam-native.json \"android.safeAreaBottomFallback\" by the PAM Native CLI. -->\n<resources>\n    <integer name=\"pam_safe_area_bottom_fallback_dp\">{}</integer>\n</resources>\n",
        bottom_fallback.min(96)
    )
}

/// Copies `appearance.splash` logos into the host resources (`-nodpi`, so
/// the PNG is scaled once to the configured dp box) and removes stale ones.
fn sync_splash_logos(project: &Project, res: &Path) -> Result<(), String> {
    let splash = &project.manifest.appearance.splash;
    for (directory, source) in [
        ("drawable-nodpi", splash.logo.as_deref()),
        ("drawable-night-nodpi", splash.dark_logo.as_deref()),
    ] {
        let target_directory = res.join(directory);
        for extension in ["png", "webp"] {
            let stale = target_directory.join(format!("pam_splash_logo.{extension}"));
            if stale.is_file()
                && source.and_then(crate::appearance::splash_extension) != Some(extension)
            {
                fs::remove_file(&stale)
                    .map_err(|error| format!("Cannot remove {}: {error}", stale.display()))?;
            }
        }
        let Some(source) = source else { continue };
        let extension = crate::appearance::splash_extension(source)
            .ok_or_else(|| format!("Invalid splash logo path {source}"))?;
        let bytes = fs::read(project.root.join(source))
            .map_err(|error| format!("Cannot read appearance.splash logo {source}: {error}"))?;
        fs::create_dir_all(&target_directory)
            .map_err(|error| format!("Cannot create {}: {error}", target_directory.display()))?;
        write_atomic(
            &target_directory.join(format!("pam_splash_logo.{extension}")),
            &bytes,
        )?;
    }
    Ok(())
}

fn default_debug_firebase() -> bool {
    true
}

impl Default for AndroidOptions {
    fn default() -> Self {
        Self {
            min_sdk: default_min_sdk(),
            target_sdk: default_target_sdk(),
            debug_application_id_suffix: None,
            debug_firebase: true,
            benchmark_application_id_suffix: None,
            permissions: Vec::new(),
            deep_links: Vec::new(),
            share_targets: Vec::new(),
            orientations: Vec::new(),
            queries: AndroidQueries::default(),
            picture_in_picture: false,
            safe_area_bottom_fallback: 0,
            icon: None,
            tv: AndroidTvOptions::default(),
        }
    }
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct IosOptions {
    #[serde(default = "default_ios_minimum_version")]
    minimum_version: String,
    /// Project-relative 1024x1024 PNG for the home-screen/App Store icon.
    #[serde(default)]
    icon: Option<String>,
    #[serde(default)]
    url_schemes: Vec<String>,
    #[serde(default)]
    associated_domains: Vec<String>,
    /// iOS bundle identifier when it differs from `applicationId` (e.g. an
    /// App Store app published before the Android package name was chosen).
    #[serde(default)]
    bundle_identifier: Option<String>,
    /// Privacy strings the app itself needs (NS*UsageDescription). They win
    /// over plugin defaults so the app owns the wording shown to the user.
    #[serde(default)]
    usage_descriptions: BTreeMap<String, String>,
    /// Supported interface orientations; empty keeps the host template.
    #[serde(default)]
    orientations: Vec<IosOrientation>,
    /// Language of the app's own texts (BCP 47, e.g. `pt-BR`). It becomes the
    /// Xcode project's development region and `CFBundleDevelopmentRegion`, so
    /// system UI (pickers, share sheet, alerts' default buttons) falls back to
    /// it instead of English. `None` keeps the host template (`en`).
    #[serde(default)]
    development_region: Option<String>,
    /// Languages the app is localized in (`CFBundleLocalizations` and the
    /// project's known regions). The development region is always included.
    #[serde(default)]
    localizations: Vec<String>,
}

impl Default for IosOptions {
    fn default() -> Self {
        Self {
            minimum_version: default_ios_minimum_version(),
            icon: None,
            url_schemes: Vec::new(),
            associated_domains: Vec::new(),
            bundle_identifier: None,
            usage_descriptions: BTreeMap::new(),
            orientations: Vec::new(),
            development_region: None,
            localizations: Vec::new(),
        }
    }
}

impl IosOptions {
    /// Every localization the app declares, development region first, without
    /// duplicates. Empty when the app declares neither.
    fn effective_localizations(&self) -> Vec<String> {
        let mut values: Vec<String> = Vec::new();
        for value in self
            .development_region
            .iter()
            .chain(self.localizations.iter())
        {
            if !values
                .iter()
                .any(|existing| existing.eq_ignore_ascii_case(value))
            {
                values.push(value.clone());
            }
        }
        values
    }
}

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Hash)]
#[serde(rename_all = "camelCase")]
enum IosOrientation {
    Portrait,
    PortraitUpsideDown,
    LandscapeLeft,
    LandscapeRight,
}

impl IosOrientation {
    fn plist_value(self) -> &'static str {
        match self {
            Self::Portrait => "UIInterfaceOrientationPortrait",
            Self::PortraitUpsideDown => "UIInterfaceOrientationPortraitUpsideDown",
            Self::LandscapeLeft => "UIInterfaceOrientationLandscapeLeft",
            Self::LandscapeRight => "UIInterfaceOrientationLandscapeRight",
        }
    }
}

impl NativeManifest {
    /// The identifier every iOS artifact is signed and grouped with.
    fn ios_application_id(&self) -> &str {
        self.ios
            .bundle_identifier
            .as_deref()
            .unwrap_or(&self.application_id)
    }

    /// Xcode `PRODUCT_NAME` of the iOS/tvOS app: the `.app` folder and the
    /// executable inside it. See [`ios_product_name`].
    fn ios_product_name(&self) -> String {
        ios_product_name(&self.name, self.ios_application_id())
    }
}

/// ASCII-safe Xcode product name for an application name. The executable
/// and `.app` folder are named after it; APFS stores a non-ASCII file name
/// decomposed (NFD) while `CFBundleExecutable` stays composed (NFC), so
/// codesign seals the main binary as a missing resource and App Store
/// Connect rejects the upload (ITMS-90034). ASCII names are returned
/// unchanged; otherwise accents are transliterated (é -> e, ç -> c, ß -> ss)
/// and only ASCII letters, digits, spaces, `-` and `_` are kept. Falls back
/// to the last segment of the bundle identifier, then `PamNativeApp`.
fn ios_product_name(name: &str, application_id: &str) -> String {
    if name.is_ascii() {
        return name.to_owned();
    }
    let mut product = String::with_capacity(name.len());
    for character in name.chars() {
        if character.is_ascii_alphanumeric() || matches!(character, '-' | '_') {
            product.push(character);
        } else if character.is_whitespace() {
            product.push(' ');
        } else {
            push_ascii_spelling(character, &mut product);
        }
    }
    let product = product.split_whitespace().collect::<Vec<_>>().join(" ");
    if !product.is_empty() {
        return product;
    }
    let segment = application_id
        .rsplit('.')
        .next()
        .unwrap_or_default()
        .chars()
        .filter(|character| character.is_ascii_alphanumeric() || *character == '-')
        .collect::<String>();
    if segment.is_empty() {
        "PamNativeApp".to_owned()
    } else {
        segment
    }
}

/// Appends the ASCII spelling of a Latin-1 Supplement or Latin Extended-A
/// letter; combining marks (a decomposed accent) and anything else add
/// nothing.
fn push_ascii_spelling(character: char, output: &mut String) {
    // One letter per code point from U+00C0 and U+0100; `*` is spelled
    // below with two letters, `?` (×, ÷) has no spelling.
    const LATIN1: &[u8; 64] = b"AAAAAA*CEEEEIIIIDNOOOOO?OUUUUY**aaaaaa*ceeeeiiiidnooooo?ouuuuy*y";
    const EXTENDED_A: &[u8; 128] = b"\
        AaAaAaCcCcCcCcDd\
        DdEeEeEeEeEeGgGg\
        GgGgHhHhIiIiIiIi\
        Ii**JjKkkLlLlLlL\
        lLlNnNnNnnNnOoOo\
        Oo**RrRrRrSsSsSs\
        SsTtTtTtUuUuUuUu\
        UuUuWwYyYZzZzZzs";
    let pair = match character {
        'Æ' => "AE",
        'æ' => "ae",
        'Þ' => "Th",
        'þ' => "th",
        'ß' => "ss",
        'Ĳ' => "IJ",
        'ĳ' => "ij",
        'Œ' => "OE",
        'œ' => "oe",
        _ => "",
    };
    if !pair.is_empty() {
        output.push_str(pair);
        return;
    }
    let code = u32::from(character);
    let letter = match code {
        0xC0..=0xFF => LATIN1[(code - 0xC0) as usize],
        0x100..=0x17F => EXTENDED_A[(code - 0x100) as usize],
        _ => return,
    };
    if letter.is_ascii_alphabetic() {
        output.push(char::from(letter));
    }
}

#[derive(Clone, Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct AndroidQueries {
    /// Application ids queried by name (`<package>`).
    #[serde(default)]
    packages: Vec<String>,
    /// Intents whose handlers the application resolves (`<intent>`).
    #[serde(default)]
    intents: Vec<AndroidQueryIntent>,
}

#[derive(Clone, Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct AndroidQueryIntent {
    action: String,
    #[serde(default)]
    scheme: Option<String>,
    #[serde(default)]
    mime_type: Option<String>,
}

/// `android:screenOrientation` for the main activity, or `None` when the
/// declared set mixes portrait and landscape (no lock).
fn android_screen_orientation(orientations: &[IosOrientation]) -> Option<&'static str> {
    use IosOrientation::*;
    let has = |value| orientations.contains(&value);
    let portrait = (has(Portrait), has(PortraitUpsideDown));
    // iOS landscapeRight (home button on the right) is Android's natural
    // landscape (ROTATION_90); landscapeLeft is the reverse one.
    let landscape = (has(LandscapeRight), has(LandscapeLeft));
    match (portrait, landscape) {
        ((true, false), (false, false)) => Some("portrait"),
        ((false, true), (false, false)) => Some("reversePortrait"),
        ((true, true), (false, false)) => Some("sensorPortrait"),
        ((false, false), (true, false)) => Some("landscape"),
        ((false, false), (false, true)) => Some("reverseLandscape"),
        ((false, false), (true, true)) => Some("sensorLandscape"),
        _ => None,
    }
}

#[derive(Clone, Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct AndroidDeepLink {
    scheme: String,
    #[serde(default)]
    host: Option<String>,
    #[serde(default)]
    path_prefix: Option<String>,
    #[serde(default)]
    auto_verify: bool,
}

#[derive(Clone, Debug, Deserialize)]
#[serde(deny_unknown_fields)]
struct NativeModule {
    name: String,
    class: String,
    #[serde(rename = "iosClass", default)]
    ios_class: Option<String>,
}

#[derive(Clone, Debug, Deserialize)]
#[serde(deny_unknown_fields)]
struct NativeView {
    name: String,
    class: String,
    #[serde(rename = "iosClass", default)]
    ios_class: Option<String>,
}

#[derive(Debug, Deserialize)]
#[serde(untagged)]
enum ComposerInstalled {
    Object { packages: Vec<ComposerPackage> },
    List(Vec<ComposerPackage>),
}

impl ComposerInstalled {
    fn packages(self) -> Vec<ComposerPackage> {
        match self {
            Self::Object { packages } | Self::List(packages) => packages,
        }
    }
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "kebab-case")]
struct ComposerPackage {
    name: String,
    #[serde(default)]
    version: String,
    #[serde(default)]
    install_path: Option<PathBuf>,
    #[serde(default)]
    require: BTreeMap<String, String>,
    #[serde(default)]
    extra: ComposerExtra,
}

#[derive(Debug, Default, Deserialize)]
struct ComposerExtra {
    #[serde(rename = "pam-native")]
    pam_native: Option<ComposerPamNative>,
}

#[derive(Debug, Deserialize)]
struct ComposerPamNative {
    #[serde(default)]
    plugin: Option<PathBuf>,
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct PluginManifest {
    #[serde(rename = "$schema", default)]
    _schema: Option<String>,
    version: u32,
    protocol: u32,
    pam_native: PluginCompatibility,
    #[serde(default)]
    capabilities: PluginCapabilities,
    #[serde(default)]
    php: PluginPhp,
    #[serde(default)]
    android: PluginAndroid,
    #[serde(default)]
    ios: PluginIos,
    #[serde(default)]
    idl: Option<PathBuf>,
    #[serde(default)]
    modules: Vec<NativeModule>,
    #[serde(default)]
    views: Vec<NativeView>,
    /// Content received from other applications' share sheets, configured
    /// per application under `plugins.<configKey>`.
    #[serde(default)]
    share: Option<plugin_share::PluginShare>,
}

#[derive(Debug, Default, Deserialize)]
#[serde(deny_unknown_fields)]
struct PluginCapabilities {
    #[serde(default)]
    required: Vec<String>,
    #[serde(default)]
    optional: Vec<String>,
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct PluginCompatibility {
    minimum: String,
    maximum_exclusive: String,
}

#[derive(Debug, Default, Deserialize)]
#[serde(deny_unknown_fields)]
struct PluginPhp {
    #[serde(default)]
    provider: Option<String>,
    /// Package-relative directory of `.pam.php` components (read by the PHP
    /// runtime and the component prebuild; the CLI only accepts the key).
    #[serde(default)]
    #[allow(dead_code)]
    components: Option<String>,
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct PluginAndroid {
    #[serde(default)]
    namespace: Option<String>,
    #[serde(default = "default_plugin_min_sdk")]
    min_sdk: u32,
    #[serde(default)]
    permissions: Vec<String>,
    #[serde(default)]
    repositories: Vec<String>,
    #[serde(default)]
    dependencies: Vec<String>,
    #[serde(default)]
    local_aars: Vec<PathBuf>,
    #[serde(default)]
    source_dirs: Vec<PathBuf>,
    #[serde(default)]
    resource_dirs: Vec<PathBuf>,
    #[serde(default)]
    asset_dirs: Vec<PathBuf>,
    #[serde(default)]
    jni_lib_dirs: Vec<PathBuf>,
    #[serde(default)]
    manifest: Option<PathBuf>,
    #[serde(default)]
    consumer_rules: Option<PathBuf>,
}

#[derive(Debug, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct PluginIos {
    #[serde(default = "default_ios_minimum_version")]
    minimum_version: String,
    #[serde(default)]
    source_dirs: Vec<PathBuf>,
    #[serde(default)]
    resource_dirs: Vec<PathBuf>,
    #[serde(default)]
    swift_packages: Vec<PluginSwiftPackage>,
    #[serde(default)]
    frameworks: Vec<String>,
    #[serde(default)]
    usage_descriptions: BTreeMap<String, String>,
    #[serde(default)]
    entitlements: Option<PathBuf>,
    #[serde(default)]
    info_plist: Option<PathBuf>,
    #[serde(default)]
    extensions: Vec<PluginIosExtension>,
}

impl Default for PluginIos {
    fn default() -> Self {
        Self {
            minimum_version: default_ios_minimum_version(),
            source_dirs: Vec::new(),
            resource_dirs: Vec::new(),
            swift_packages: Vec::new(),
            frameworks: Vec::new(),
            usage_descriptions: BTreeMap::new(),
            entitlements: None,
            info_plist: None,
            extensions: Vec::new(),
        }
    }
}

#[derive(Debug, Deserialize, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct PluginSwiftPackage {
    url: String,
    requirement: PluginSwiftPackageRequirement,
    products: Vec<String>,
}

#[derive(Debug, Deserialize, Serialize)]
#[serde(deny_unknown_fields)]
struct PluginSwiftPackageRequirement {
    kind: SwiftPackageRequirementKind,
    value: String,
}

#[derive(Clone, Copy, Debug, Eq, PartialEq, Serialize, Deserialize)]
#[repr(u8)]
#[serde(try_from = "u8", into = "u8")]
enum SwiftPackageRequirementKind {
    Exact = 1,
    From = 2,
    Branch = 3,
    Revision = 4,
    UpToNextMinor = 5,
}

impl TryFrom<u8> for SwiftPackageRequirementKind {
    type Error = String;

    fn try_from(value: u8) -> Result<Self, Self::Error> {
        match value {
            1 => Ok(Self::Exact),
            2 => Ok(Self::From),
            3 => Ok(Self::Branch),
            4 => Ok(Self::Revision),
            5 => Ok(Self::UpToNextMinor),
            _ => {
                Err("Swift package requirement kind must be an integer from 1 through 5".to_owned())
            }
        }
    }
}

impl From<SwiftPackageRequirementKind> for u8 {
    fn from(value: SwiftPackageRequirementKind) -> Self {
        value as Self
    }
}

#[derive(Debug, Deserialize, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct PluginIosExtension {
    kind: IosExtensionKind,
    name: String,
    bundle_suffix: String,
    #[serde(default)]
    source_dirs: Vec<PathBuf>,
    #[serde(default)]
    resource_dirs: Vec<PathBuf>,
    #[serde(default)]
    entitlements: Option<PathBuf>,
    #[serde(default)]
    info_plist: Option<PathBuf>,
}

#[derive(Clone, Copy, Debug, Eq, PartialEq, Serialize, Deserialize)]
#[repr(u8)]
#[serde(try_from = "u8", into = "u8")]
enum IosExtensionKind {
    Share = 1,
    Widget = 2,
    NotificationService = 3,
    Intents = 4,
    LiveActivity = 5,
}

impl TryFrom<u8> for IosExtensionKind {
    type Error = String;

    fn try_from(value: u8) -> Result<Self, Self::Error> {
        match value {
            1 => Ok(Self::Share),
            2 => Ok(Self::Widget),
            3 => Ok(Self::NotificationService),
            4 => Ok(Self::Intents),
            5 => Ok(Self::LiveActivity),
            _ => Err("iOS extension kind must be an integer from 1 through 5".to_owned()),
        }
    }
}

impl From<IosExtensionKind> for u8 {
    fn from(value: IosExtensionKind) -> Self {
        value as Self
    }
}

#[derive(Debug)]
struct NativePlugin {
    package: String,
    package_version: String,
    root: PathBuf,
    descriptor: PathBuf,
    descriptor_digest: String,
    idl_digest: Option<String>,
    manifest: PluginManifest,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct PluginLock<'a> {
    version: u32,
    protocol: u32,
    pam_native: &'a str,
    plugins: Vec<PluginLockEntry<'a>>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct PluginLockEntry<'a> {
    package: &'a str,
    package_version: &'a str,
    descriptor_sha256: &'a str,
    idl_sha256: Option<&'a str>,
    php_provider: Option<&'a str>,
    modules: Vec<&'a str>,
    views: Vec<&'a str>,
    android_dependencies: Vec<&'a str>,
    ios_minimum_version: &'a str,
    ios_source_directories: Vec<&'a Path>,
    ios_resource_directories: Vec<&'a Path>,
    ios_swift_packages: Vec<&'a str>,
    ios_frameworks: Vec<&'a str>,
    ios_extensions: Vec<&'a str>,
}

/// Lowest Android API level an app or plugin may declare (Android 7.0).
/// Below 26 the host links `pam_bionic_compat.c` for the prebuilt PHP
/// runtime, and the launcher icon gets a pre-adaptive fallback.
const ANDROID_MIN_SDK_FLOOR: u32 = 24;

/// An app without `android.minSdk` keeps Android 8.0 (API 26); opting in to
/// Android 7.x is explicit because every plugin must support it too.
fn default_min_sdk() -> u32 {
    26
}

/// A plugin that does not declare `minSdk` runs on every supported release.
fn default_plugin_min_sdk() -> u32 {
    ANDROID_MIN_SDK_FLOOR
}

/// A PHP-only plugin has no `android` section: it must default to the
/// lowest supported minSdk, like an `android` section without `minSdk`,
/// instead of 0.
impl Default for PluginAndroid {
    fn default() -> Self {
        Self {
            namespace: None,
            min_sdk: default_plugin_min_sdk(),
            permissions: Vec::new(),
            repositories: Vec::new(),
            dependencies: Vec::new(),
            local_aars: Vec::new(),
            source_dirs: Vec::new(),
            resource_dirs: Vec::new(),
            asset_dirs: Vec::new(),
            jni_lib_dirs: Vec::new(),
            manifest: None,
            consumer_rules: None,
        }
    }
}

fn default_ios_minimum_version() -> String {
    "15.0".to_owned()
}

fn default_target_sdk() -> u32 {
    36
}

fn default_version_code() -> u32 {
    1
}

fn default_version_name() -> String {
    "0.1.0".to_owned()
}

struct Project {
    root: PathBuf,
    manifest: NativeManifest,
    plugins: Vec<NativePlugin>,
}

#[derive(Clone, Copy, Debug, Eq, Ord, PartialEq, PartialOrd)]
#[repr(u8)]
enum MobileAuditSeverity {
    Info = 1,
    Warning = 2,
    High = 3,
    Critical = 4,
}

impl MobileAuditSeverity {
    const fn label(self) -> &'static str {
        match self {
            Self::Info => "info",
            Self::Warning => "warning",
            Self::High => "high",
            Self::Critical => "critical",
        }
    }
}

#[derive(Clone, Debug, Eq, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
struct MobileAuditFinding {
    severity_code: u8,
    rule: &'static str,
    resource: String,
    message: &'static str,
    remediation: &'static str,
}

impl MobileAuditFinding {
    fn new(
        severity: MobileAuditSeverity,
        rule: &'static str,
        resource: impl Into<String>,
        message: &'static str,
        remediation: &'static str,
    ) -> Self {
        Self {
            severity_code: severity as u8,
            rule,
            resource: resource.into(),
            message,
            remediation,
        }
    }

    fn severity(&self) -> MobileAuditSeverity {
        match self.severity_code {
            1 => MobileAuditSeverity::Info,
            2 => MobileAuditSeverity::Warning,
            3 => MobileAuditSeverity::High,
            4 => MobileAuditSeverity::Critical,
            _ => unreachable!("audit findings use declared severity values"),
        }
    }
}

struct MobileAuditOptions {
    project: PathBuf,
    json: bool,
    deny: MobileAuditSeverity,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct MobileAuditCounts {
    info: usize,
    warning: usize,
    high: usize,
    critical: usize,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
struct MobileAuditReport<'a> {
    schema_version: u8,
    surface_code: u8,
    result_code: u8,
    deny_severity_code: u8,
    application_identifier: &'a str,
    counts: MobileAuditCounts,
    findings: &'a [MobileAuditFinding],
}

struct MobileOptions {
    project: PathBuf,
    mode: BuildMode,
    abis: Vec<AndroidAbi>,
}

struct NativeDiagnosticsOptions {
    project: PathBuf,
    device: Option<String>,
}

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
#[repr(u8)]
enum ReleasePlatform {
    Android = 1,
    Ios = 2,
    All = 3,
}

struct ReleaseOptions {
    project: PathBuf,
    platform: ReleasePlatform,
}

pub fn run(arguments: Vec<OsString>) -> Result<u8, String> {
    let mut arguments = arguments.into_iter().peekable();
    // `pam mobile <command>` and `pam-native mobile <command>` are documented
    // aliases of `pam-native <command>`.
    if arguments.peek().is_some_and(|first| first == "mobile") {
        arguments.next();
    }
    let Some(command) = arguments.next() else {
        print_usage();
        return Ok(0);
    };
    match command.to_string_lossy().as_ref() {
        "--help" | "-h" | "help" => {
            print_usage();
            Ok(0)
        }
        "doctor" => {
            let (project, fix) = parse_doctor_options(arguments)?;
            if fix {
                repair_android_environment(&project)?;
            }
            doctor(project)
        }
        "audit" => audit_mobile(parse_mobile_audit_options(arguments)?),
        "prepare" => {
            let options = parse_options(arguments, false)?;
            let project = load_project(&options.project)?;
            let native_home = native_home()?;
            prepare(&project, &native_home, &options.abis)?;
            println!(
                "Prepared {} for Android ({})",
                project.manifest.name,
                display_abis(&options.abis)
            );
            Ok(0)
        }
        "codegen" => {
            let project = load_project(&parse_project_only(arguments)?)?;
            generate_typed_contracts(&project)?;
            let native_home = native_home()?;
            let runtime = resolve_runtime(&project, &pam_home()?)?;
            let workspace = sync_android_host(&project, &native_home)?;
            configure_android(
                &project,
                &native_home,
                &runtime,
                &workspace,
                &default_abis(),
            )?;
            generate_modules(&project, &workspace)?;
            generate_views(&project, &workspace)?;
            println!("Generated Android bindings for {}", project.manifest.name);
            Ok(0)
        }
        "ios:prepare" => {
            let project = load_project(&parse_project_only(arguments)?)?;
            let workspace = prepare_ios(&project)?;
            println!(
                "Prepared {} for iOS at {}",
                project.manifest.name,
                workspace.display()
            );
            Ok(0)
        }
        "tvos:prepare" => {
            let project = load_project(&parse_project_only(arguments)?)?;
            let workspace = prepare_apple(&project, AppleOs::Tvos)?;
            println!(
                "Prepared {} for tvOS at {}",
                project.manifest.name,
                workspace.display()
            );
            Ok(0)
        }
        "tvos:build" => {
            build_apple(parse_project_only(arguments)?, false, AppleOs::Tvos).map(|_| 0)
        }
        "tvos:run" => run_tvos(parse_project_only(arguments)?),
        "ios:doctor" => doctor_ios(parse_project_only(arguments)?),
        "ios:build" => build_ios(parse_project_only(arguments)?, false).map(|_| 0),
        "ios:run" => run_ios(parse_project_only(arguments)?),
        "ios:dev" => dev_ios(parse_project_only(arguments)?),
        "dev:serve" => dev_serve(parse_project_only(arguments)?),
        "ios:sign" => signing_status_ios(parse_project_only(arguments)?),
        "ios:package" => package_ios(parse_project_only(arguments)?),
        "ios:logs" => logs_ios(parse_project_only(arguments)?),
        "ios:devices" => devices_ios(parse_project_only(arguments)?),
        "ios:screenshot" => screenshot_ios(parse_screenshot_options(arguments, "ios.png")?),
        "ios:devtools" => toggle_devtools_ios(parse_project_only(arguments)?),
        "tizen:build" | "webos:build" | "web:build" | "tizen:package" | "webos:package"
        | "tizen:run" | "webos:run" => crate::web_tv::run(&command.to_string_lossy(), arguments),
        "build" => {
            let mut forwarded = Vec::new();
            let mut benchmark = false;
            for argument in arguments {
                if argument == "--benchmark" {
                    benchmark = true;
                } else {
                    forwarded.push(argument);
                }
            }
            let mut options = parse_options(forwarded.into_iter(), true)?;
            if benchmark {
                // Release-optimized (R8, non-debuggable, baseline profile) and
                // debug-signed, installable without the release keystore.
                options.mode = BuildMode::Release;
            }
            build(options, benchmark).map(|_| 0)
        }
        "package" => {
            let mut options = parse_options(arguments, true)?;
            options.mode = BuildMode::Release;
            package_android(options)
        }
        "release" => release(parse_release_options(arguments)?),
        "production:certify" | "certify" => certify(parse_release_options(arguments)?),
        "sign" => signing_status(parse_project_only(arguments)?),
        "run" => {
            let mut options = parse_options(arguments, true)?;
            if options.abis == default_abis() {
                options.abis = vec![connected_abi()?];
            }
            let project_root = options.project.clone();
            with_android_build_cleanup(&project_root, || {
                let apk = build_intermediate(options, true)?;
                install_and_launch(&apk.project, &apk.path, apk.mode)?;
                Ok(0)
            })
        }
        "dev" => {
            let mut options = parse_options(arguments, false)?;
            options.mode = BuildMode::Debug;
            if options.abis == default_abis() {
                options.abis = vec![connected_abi()?];
            }
            clean_android_dev_artifacts(&options.project)?;
            dev(options)
        }
        "safe-area-lint" => crate::safe_area_lint::run(arguments),
        "benchmark" => benchmark(parse_project_only(arguments)?),
        "profile" => baseline_profile(parse_project_only(arguments)?),
        "devtools" => toggle_devtools(parse_project_only(arguments)?),
        "diagnostics" => capture_native_diagnostics(parse_native_diagnostics_options(arguments)?),
        "android:diagnostics" => {
            capture_android_diagnostics(parse_native_diagnostics_options(arguments)?)
        }
        "ios:diagnostics" => capture_ios_diagnostics(parse_project_only(arguments)?),
        "logs" => logs(parse_project_only(arguments)?),
        "devices" => devices(parse_project_only(arguments)?),
        "screenshot" => screenshot_android(parse_screenshot_options(arguments, "android.png")?),
        "plugin:list" => list_plugins(parse_project_only(arguments)?),
        "plugin:doctor" => doctor_plugins(parse_project_only(arguments)?),
        "update:bundle" => build_update_bundle(parse_update_bundle_options(arguments)?),
        "runtime:list" => list_runtimes(parse_project_only(arguments)?),
        "runtime:info" => runtime_info(parse_project_only(arguments)?),
        "runtime:use" => runtime_use(parse_runtime_use(arguments)?),
        "runtime:install" => install_android_runtime(parse_project_only(arguments)?),
        "runtime:update" => runtime_update(parse_project_only(arguments)?),
        "make:screen" => generate_screen(parse_generator(arguments)?),
        "make:component" => generate_component(parse_generator(arguments)?),
        "make:feature" => generate_feature(parse_generator(arguments)?),
        "make:native-view" => generate_native_view(parse_generator(arguments)?),
        unknown => Err(format!(
            "unknown mobile command {unknown:?}; run `pam mobile --help`"
        )),
    }
}

fn logs(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    let application_id = debug_application_id(&project);
    println!("Streaming Android logs for {application_id}. Press Ctrl+C to stop.");
    let status = Command::new("adb")
        .args([
            "logcat",
            &format!("--pid={}", android_pid(&application_id)?),
        ])
        .status()
        .map_err(|error| format!("cannot start adb logcat: {error}"))?;
    Ok(if status.success() { 0 } else { 1 })
}

fn screenshot_android(options: ScreenshotOptions) -> Result<u8, String> {
    let project = load_project(&options.project)?;
    let output = Command::new("adb")
        .args(["exec-out", "screencap", "-p"])
        .output()
        .map_err(|error| format!("cannot capture Android screenshot: {error}"))?;
    if !output.status.success() {
        return Err(format!(
            "Android screenshot failed: {}",
            String::from_utf8_lossy(&output.stderr).trim()
        ));
    }
    let path = write_screenshot(
        &project.root,
        &options.output,
        &output.stdout,
        options.force,
    )?;
    println!("Captured Android screenshot at {}", path.display());
    Ok(0)
}

fn android_pid(application_id: &str) -> Result<String, String> {
    let output = Command::new("adb")
        .args(["shell", "pidof", application_id])
        .output()
        .map_err(|error| format!("cannot query {application_id}: {error}"))?;
    let pid = String::from_utf8_lossy(&output.stdout).trim().to_owned();
    if output.status.success() && !pid.is_empty() {
        Ok(pid)
    } else {
        Err(format!(
            "{application_id} is not running on the connected Android device"
        ))
    }
}

fn devices(project_path: PathBuf) -> Result<u8, String> {
    load_project(&project_path)?;
    println!("Android devices");
    command_status("adb", &["devices", "-l"])?;
    if cfg!(target_os = "macos") {
        println!("\niOS simulators");
        command_status("xcrun", &["simctl", "list", "devices", "available"])?;
    }
    Ok(0)
}

struct RuntimeUseOptions {
    php: String,
    project: PathBuf,
}

fn parse_runtime_use(
    mut arguments: impl Iterator<Item = OsString>,
) -> Result<RuntimeUseOptions, String> {
    let php = arguments
        .next()
        .ok_or_else(|| "`pam mobile runtime:use` requires 8.4 or 8.5".to_owned())?
        .into_string()
        .map_err(|_| "PHP runtime version must be valid UTF-8".to_owned())?;
    let project = arguments.next().unwrap_or_else(|| OsString::from("."));
    if let Some(extra) = arguments.next() {
        return Err(format!(
            "unexpected runtime argument {}",
            extra.to_string_lossy()
        ));
    }
    Ok(RuntimeUseOptions {
        php,
        project: PathBuf::from(project),
    })
}

struct GeneratorOptions {
    name: String,
    project: PathBuf,
}

fn parse_generator(
    mut arguments: impl Iterator<Item = OsString>,
) -> Result<GeneratorOptions, String> {
    let name = arguments
        .next()
        .ok_or_else(|| "generator commands require a PascalCase name".to_owned())?
        .into_string()
        .map_err(|_| "generator names must be valid UTF-8".to_owned())?;
    if !valid_pascal_name(&name) {
        return Err(
            "generator names must start with an uppercase ASCII letter and contain only letters or digits"
                .to_owned(),
        );
    }
    let project = arguments.next().unwrap_or_else(|| OsString::from("."));
    if let Some(extra) = arguments.next() {
        return Err(format!(
            "unexpected generator argument {}",
            extra.to_string_lossy()
        ));
    }
    Ok(GeneratorOptions {
        name,
        project: PathBuf::from(project),
    })
}

fn valid_pascal_name(value: &str) -> bool {
    value.len() <= 80
        && value
            .chars()
            .next()
            .is_some_and(|character| character.is_ascii_uppercase())
        && value
            .chars()
            .all(|character| character.is_ascii_alphanumeric())
}

fn kebab_case(value: &str) -> String {
    let characters = value.chars().collect::<Vec<_>>();
    let mut output = String::with_capacity(value.len() + 8);
    for (index, character) in characters.iter().copied().enumerate() {
        if character.is_ascii_uppercase() {
            let previous = index.checked_sub(1).and_then(|value| characters.get(value));
            let next = characters.get(index + 1);
            if index > 0
                && (previous
                    .is_some_and(|value| value.is_ascii_lowercase() || value.is_ascii_digit())
                    || (previous.is_some_and(|value| value.is_ascii_uppercase())
                        && next.is_some_and(|value| value.is_ascii_lowercase())))
            {
                output.push('-');
            }
            output.push(character.to_ascii_lowercase());
        } else {
            output.push(character);
        }
    }
    output
}

fn parse_project_only(mut arguments: impl Iterator<Item = OsString>) -> Result<PathBuf, String> {
    let project = arguments.next().unwrap_or_else(|| OsString::from("."));
    if let Some(extra) = arguments.next() {
        return Err(format!(
            "unexpected mobile argument {}",
            extra.to_string_lossy()
        ));
    }
    Ok(PathBuf::from(project))
}

fn parse_update_bundle_options(
    mut arguments: impl Iterator<Item = OsString>,
) -> Result<(PathBuf, PathBuf), String> {
    let project = PathBuf::from(arguments.next().unwrap_or_else(|| OsString::from(".")));
    let output = PathBuf::from(
        arguments
            .next()
            .unwrap_or_else(|| OsString::from("artifacts/pam-update.pna")),
    );
    if let Some(extra) = arguments.next() {
        return Err(format!(
            "unexpected update bundle argument {}",
            extra.to_string_lossy()
        ));
    }
    Ok((project, output))
}

fn parse_native_diagnostics_options(
    mut arguments: impl Iterator<Item = OsString>,
) -> Result<NativeDiagnosticsOptions, String> {
    let mut project = PathBuf::from(".");
    let mut positional = false;
    let mut device = None;
    while let Some(argument) = arguments.next() {
        match argument.to_str() {
            Some("--device") if device.is_none() => {
                let serial = arguments
                    .next()
                    .ok_or_else(|| "--device requires an Android device serial".to_owned())?
                    .into_string()
                    .map_err(|_| "Android device serial must be valid UTF-8".to_owned())?;
                if !valid_android_device_serial(&serial) {
                    return Err(
                        "Android device serial must contain 1 to 128 ASCII letters, digits, dots, colons, underscores, or hyphens"
                            .to_owned(),
                    );
                }
                device = Some(serial);
            }
            Some(value) if !value.starts_with('-') && !positional => {
                project = PathBuf::from(value);
                positional = true;
            }
            _ => {
                return Err(
                    "usage: pam mobile diagnostics [project] [--device ANDROID_SERIAL]".to_owned(),
                );
            }
        }
    }
    Ok(NativeDiagnosticsOptions { project, device })
}

fn valid_android_device_serial(serial: &str) -> bool {
    !serial.is_empty()
        && serial.len() <= 128
        && serial
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'.' | b':' | b'_' | b'-'))
}

fn parse_mobile_audit_options(
    arguments: impl Iterator<Item = OsString>,
) -> Result<MobileAuditOptions, String> {
    let mut project = PathBuf::from(".");
    let mut positional = false;
    let mut json = false;
    let mut deny = MobileAuditSeverity::Critical;
    for argument in arguments {
        match argument.to_str() {
            Some("--json") => json = true,
            Some("--deny-high") => deny = MobileAuditSeverity::High,
            Some(value) if !value.starts_with('-') && !positional => {
                project = PathBuf::from(value);
                positional = true;
            }
            _ => {
                return Err("usage: pam mobile audit [project] [--json] [--deny-high]".to_owned());
            }
        }
    }
    Ok(MobileAuditOptions {
        project,
        json,
        deny,
    })
}

struct ScreenshotOptions {
    project: PathBuf,
    output: PathBuf,
    force: bool,
}

fn parse_screenshot_options(
    mut arguments: impl Iterator<Item = OsString>,
    default_name: &str,
) -> Result<ScreenshotOptions, String> {
    let mut project = PathBuf::from(".");
    let mut output = PathBuf::from("artifacts/screenshots").join(default_name);
    let mut positional = false;
    let mut force = false;
    while let Some(argument) = arguments.next() {
        match argument.to_string_lossy().as_ref() {
            "--output" => {
                output =
                    PathBuf::from(arguments.next().ok_or_else(|| {
                        "--output requires a project-relative PNG path".to_owned()
                    })?);
            }
            "--force" => force = true,
            option if option.starts_with('-') => {
                return Err(format!("unknown screenshot option {option}"));
            }
            _ if !positional => {
                project = PathBuf::from(argument);
                positional = true;
            }
            _ => return Err("screenshot accepts at most one project directory".to_owned()),
        }
    }
    if output.is_absolute()
        || output.extension() != Some(OsStr::new("png"))
        || output.components().any(|component| {
            matches!(
                component,
                Component::ParentDir | Component::RootDir | Component::Prefix(_)
            )
        })
    {
        return Err(
            "screenshot output must be a project-relative .png path without `..`".to_owned(),
        );
    }
    Ok(ScreenshotOptions {
        project,
        output,
        force,
    })
}

fn parse_options(
    mut arguments: impl Iterator<Item = OsString>,
    allow_release: bool,
) -> Result<MobileOptions, String> {
    let mut project = PathBuf::from(".");
    let mut positional = false;
    let mut mode = BuildMode::Debug;
    let mut abis = Vec::new();
    while let Some(argument) = arguments.next() {
        match argument.to_string_lossy().as_ref() {
            "--release" if allow_release => mode = BuildMode::Release,
            "--release" => return Err("`pam mobile dev` only supports debug builds".to_owned()),
            "--abi" => {
                let value = arguments.next().ok_or_else(|| {
                    "--abi requires arm64-v8a, armeabi-v7a, x86 or x86_64".to_owned()
                })?;
                let abi = AndroidAbi::parse(&value.to_string_lossy())?;
                if !abis.contains(&abi) {
                    abis.push(abi);
                }
            }
            option if option.starts_with('-') => {
                return Err(format!("unknown mobile option {option}"));
            }
            _ if !positional => {
                project = PathBuf::from(argument);
                positional = true;
            }
            _ => return Err("mobile commands accept at most one project directory".to_owned()),
        }
    }
    if abis.is_empty() {
        abis = default_abis();
    }
    Ok(MobileOptions {
        project,
        mode,
        abis,
    })
}

fn parse_release_options(
    mut arguments: impl Iterator<Item = OsString>,
) -> Result<ReleaseOptions, String> {
    let mut project = PathBuf::from(".");
    let mut positional = false;
    let mut platform = if cfg!(target_os = "macos") {
        ReleasePlatform::All
    } else {
        ReleasePlatform::Android
    };
    while let Some(argument) = arguments.next() {
        match argument.to_string_lossy().as_ref() {
            "--platform" => {
                platform = match arguments
                    .next()
                    .ok_or_else(|| "--platform requires android, ios, or all".to_owned())?
                    .to_string_lossy()
                    .as_ref()
                {
                    "android" => ReleasePlatform::Android,
                    "ios" => ReleasePlatform::Ios,
                    "all" => ReleasePlatform::All,
                    _ => return Err("--platform requires android, ios, or all".to_owned()),
                };
            }
            option if option.starts_with('-') => {
                return Err(format!("unknown release option {option}"));
            }
            _ if !positional => {
                project = PathBuf::from(argument);
                positional = true;
            }
            _ => return Err("release accepts at most one project directory".to_owned()),
        }
    }
    Ok(ReleaseOptions { project, platform })
}

/// Every ABI Google Play serves: an App Bundle without the 32-bit ones loses
/// every 32-bit-only phone and TV.
fn default_abis() -> Vec<AndroidAbi> {
    vec![
        AndroidAbi::Arm64,
        AndroidAbi::ArmV7,
        AndroidAbi::X86,
        AndroidAbi::X86_64,
    ]
}

/// The ABIs to build.
fn effective_abis(_project: &Project, requested: &[AndroidAbi]) -> Vec<AndroidAbi> {
    requested.to_vec()
}

fn load_project(path: &Path) -> Result<Project, String> {
    let (root, mut manifest) = load_project_manifest(path)?;
    apply_route_links(&root, &mut manifest)?;
    validate_manifest(&root, &manifest)?;
    let plugins = discover_plugins(&root, &manifest)?;
    Ok(Project {
        root,
        manifest,
        plugins,
    })
}

/// Compiles routes.php (typed navigation + literal checks) and merges the
/// deep links derived from its paths into the Android and iOS options.
fn apply_route_links(root: &Path, manifest: &mut NativeManifest) -> Result<(), String> {
    let options = manifest.routes.clone().unwrap_or_default();
    let Some(routes) = crate::routes::compile(root, &options)? else {
        return Ok(());
    };
    merge_route_links(manifest, &routes);
    Ok(())
}

fn merge_route_links(manifest: &mut NativeManifest, routes: &crate::routes::RouteManifest) {
    let Some(links) = manifest.links.clone() else {
        return;
    };
    for link in crate::routes::derive_links(&links, routes) {
        let exists = manifest.android.deep_links.iter().any(|current| {
            current.scheme.eq_ignore_ascii_case(&link.scheme)
                && current.host == link.host
                && current.path_prefix == link.path_prefix
        });
        if !exists {
            manifest.android.deep_links.push(AndroidDeepLink {
                scheme: link.scheme,
                host: link.host,
                path_prefix: link.path_prefix,
                auto_verify: link.auto_verify,
            });
        }
    }
    crate::routes::merge_unique(&mut manifest.ios.url_schemes, links.schemes.clone());
    crate::routes::merge_unique(
        &mut manifest.ios.associated_domains,
        crate::routes::associated_domains(&links),
    );
}

fn load_project_manifest(path: &Path) -> Result<(PathBuf, NativeManifest), String> {
    let root = fs::canonicalize(path)
        .map_err(|error| format!("cannot resolve mobile project {}: {error}", path.display()))?;
    if !root.is_dir() {
        return Err(format!(
            "mobile project {} is not a directory",
            root.display()
        ));
    }
    let manifest_path = root.join(MANIFEST_NAME);
    let contents = fs::read_to_string(&manifest_path)
        .map_err(|error| format!("cannot read {}: {error}", manifest_path.display()))?;
    let manifest: NativeManifest = serde_json::from_str(&contents)
        .map_err(|error| format!("invalid {}: {error}", manifest_path.display()))?;
    if manifest.version != 1 || !valid_application_id(&manifest.application_id) {
        return Err("invalid Pam Native project identity".to_owned());
    }
    Ok((root, manifest))
}

fn validate_manifest(root: &Path, manifest: &NativeManifest) -> Result<(), String> {
    if manifest.version != 1 {
        return Err(format!(
            "unsupported Pam Native manifest version {}; expected 1",
            manifest.version
        ));
    }
    validate_ios_app_options(&manifest.ios)?;
    manifest.linking.validate()?;
    if !matches!(manifest.runtime.php.as_str(), "8.4" | "8.5") {
        return Err("runtime.php must be 8.4 or 8.5".to_owned());
    }
    if manifest.runtime.channel != "stable" {
        return Err("runtime.channel currently supports only \"stable\"".to_owned());
    }
    if !valid_application_id(&manifest.application_id) {
        return Err("applicationId must be a dot-separated Java package name".to_owned());
    }
    manifest.appearance.validate()?;
    if let Some(tokens) = &manifest.theme.tokens {
        let relative = Path::new(tokens);
        let safe = !tokens.is_empty()
            && relative
                .extension()
                .and_then(|extension| extension.to_str())
                == Some("css")
            && relative
                .components()
                .all(|component| matches!(component, std::path::Component::Normal(_)));
        if !safe || !root.join(relative).is_file() {
            return Err(format!(
                "theme.tokens must name an existing project-relative .css file, got {tokens:?}"
            ));
        }
    }
    if let Some(icon) = &manifest.android.icon {
        icon.validate()?;
    }
    if let Some(icon) = &manifest.ios.icon
        && crate::appearance::splash_extension(icon) != Some("png")
    {
        return Err(format!(
            "ios.icon must be a project-relative .png path, got {icon:?}"
        ));
    }
    if manifest
        .android
        .debug_application_id_suffix
        .as_ref()
        .is_some_and(|suffix| {
            !suffix.starts_with('.')
                || !valid_application_id(&format!("{}{}", manifest.application_id, suffix))
        })
    {
        return Err("android.debugApplicationIdSuffix must start with a dot and contain valid Java package segments".to_owned());
    }
    if manifest
        .android
        .benchmark_application_id_suffix
        .as_ref()
        .is_some_and(|suffix| {
            !suffix.starts_with('.')
                || !valid_application_id(&format!("{}{}", manifest.application_id, suffix))
                || manifest.android.debug_application_id_suffix.as_deref() == Some(suffix.as_str())
        })
    {
        return Err("android.benchmarkApplicationIdSuffix must start with a dot, contain valid Java package segments and differ from android.debugApplicationIdSuffix".to_owned());
    }
    if manifest.name.trim().is_empty() || manifest.name.chars().count() > 80 {
        return Err("application name must contain between 1 and 80 characters".to_owned());
    }
    if manifest.version_code == 0 {
        return Err("versionCode must be a positive integer".to_owned());
    }
    if manifest.version_name.is_empty()
        || manifest.version_name.len() > 64
        || manifest.version_name.contains(['\n', '\r', '\0'])
    {
        return Err("versionName must be a safe string no longer than 64 bytes".to_owned());
    }
    if manifest.android.min_sdk < ANDROID_MIN_SDK_FLOOR
        || manifest.android.min_sdk > manifest.android.target_sdk
    {
        return Err(format!(
            "Android minSdk must be at least {ANDROID_MIN_SDK_FLOOR} and no greater than targetSdk"
        ));
    }
    if manifest.android.target_sdk > 36 {
        return Err("this Pam Native release supports targetSdk up to 36".to_owned());
    }
    let ios_version = parse_ios_version(&manifest.ios.minimum_version)
        .ok_or_else(|| "ios.minimumVersion must use major.minor format".to_owned())?;
    if ios_version < (15, 0) {
        return Err("PAM Native requires iOS 15.0 or newer".to_owned());
    }
    validate_ios_links(&manifest.ios)?;
    validate_relative_path(&manifest.entry)?;
    if !root.join(&manifest.entry).is_file() {
        return Err(format!(
            "mobile entry {} does not exist",
            root.join(&manifest.entry).display()
        ));
    }
    if !root.join("vendor/autoload.php").is_file() {
        return Err("vendor/autoload.php is missing; run `pam composer install` first".to_owned());
    }
    let mut module_names = HashSet::new();
    for module in &manifest.modules {
        if !valid_module_name(&module.name) {
            return Err(format!(
                "native module name {:?} must use lowercase letters, digits, dots, _ or -",
                module.name
            ));
        }
        if !valid_class_name(&module.class) {
            return Err(format!("invalid Kotlin class name {:?}", module.class));
        }
        if !module_names.insert(&module.name) {
            return Err(format!("duplicate native module name {:?}", module.name));
        }
    }
    let mut view_names = HashSet::new();
    for view in &manifest.views {
        if !valid_module_name(&view.name) {
            return Err(format!(
                "native view name {:?} must use lowercase letters, digits, dots, _ or -",
                view.name
            ));
        }
        if !valid_class_name(&view.class) {
            return Err(format!(
                "invalid native view factory class {:?}",
                view.class
            ));
        }
        if !view_names.insert(&view.name) {
            return Err(format!("duplicate native view name {:?}", view.name));
        }
    }
    for permission in &manifest.android.permissions {
        if !permission.starts_with("android.permission.")
            || !permission
                .chars()
                .all(|value| value.is_ascii_alphanumeric() || value == '_' || value == '.')
        {
            return Err(format!("invalid Android permission {permission:?}"));
        }
    }
    for link in &manifest.android.deep_links {
        if !valid_uri_scheme(&link.scheme) {
            return Err(format!(
                "invalid Android deep-link scheme {:?}",
                link.scheme
            ));
        }
        if let Some(host) = &link.host
            && !valid_deep_link_host(host)
        {
            return Err(format!("invalid Android deep-link host {host:?}"));
        }
        if let Some(path) = &link.path_prefix
            && (!path.starts_with('/')
                || path.len() > 512
                || path.contains(['\n', '\r', '\0', '"', '<', '>', '&']))
        {
            return Err(format!(
                "Android deep-link pathPrefix {path:?} must be an absolute safe path"
            ));
        }
        if link.auto_verify && (link.scheme != "https" || link.host.is_none()) {
            return Err(
                "Android autoVerify deep links require scheme \"https\" and a host".to_owned(),
            );
        }
    }
    for mime_type in &manifest.android.share_targets {
        if !valid_mime_type(mime_type) {
            return Err(format!(
                "invalid Android share-target MIME type {mime_type:?}"
            ));
        }
    }
    let mut seen = HashSet::new();
    if manifest
        .android
        .orientations
        .iter()
        .any(|orientation| !seen.insert(*orientation))
    {
        return Err("android.orientations must not repeat an orientation".to_owned());
    }
    validate_android_queries(&manifest.android.queries)
}

fn validate_android_queries(queries: &AndroidQueries) -> Result<(), String> {
    if queries.packages.len() > 64 || queries.intents.len() > 32 {
        return Err("android.queries is limited to 64 packages and 32 intents".to_owned());
    }
    for package in &queries.packages {
        if !valid_class_name(package) {
            return Err(format!("invalid android.queries package {package:?}"));
        }
    }
    for intent in &queries.intents {
        if !valid_class_name(&intent.action) {
            return Err(format!(
                "invalid android.queries intent action {:?}",
                intent.action
            ));
        }
        if let Some(scheme) = &intent.scheme
            && !valid_uri_scheme(scheme)
        {
            return Err(format!("invalid android.queries intent scheme {scheme:?}"));
        }
        if let Some(mime_type) = &intent.mime_type
            && !valid_mime_type(mime_type)
        {
            return Err(format!(
                "invalid android.queries intent MIME type {mime_type:?}"
            ));
        }
    }
    Ok(())
}

fn valid_mime_type(value: &str) -> bool {
    let Some((kind, subtype)) = value.split_once('/') else {
        return false;
    };
    let valid = |part: &str| {
        !part.is_empty()
            && part.chars().all(|character| {
                character.is_ascii_alphanumeric()
                    || matches!(
                        character,
                        '!' | '#' | '$' | '&' | '^' | '_' | '.' | '+' | '*' | '-'
                    )
            })
    };
    valid(kind) && (subtype == "*" || valid(subtype))
}

fn validate_ios_app_options(ios: &IosOptions) -> Result<(), String> {
    if let Some(bundle) = &ios.bundle_identifier
        && !valid_bundle_identifier(bundle)
    {
        return Err(format!(
            "ios.bundleIdentifier {bundle:?} must be a reverse-DNS identifier (letters, digits, '-' and '.')"
        ));
    }
    if ios.usage_descriptions.len() > 64 {
        return Err("ios.usageDescriptions is limited to 64 entries".to_owned());
    }
    for (key, value) in &ios.usage_descriptions {
        if !(key.starts_with("NS") || key == "NFCReaderUsageDescription")
            || !key.ends_with("UsageDescription")
            || !valid_apple_identifier(key)
            || value.trim().is_empty()
            || value.len() > 1000
            || value.contains('\0')
        {
            return Err(format!("invalid ios.usageDescriptions entry {key:?}"));
        }
    }
    let mut seen = HashSet::new();
    if ios
        .orientations
        .iter()
        .any(|orientation| !seen.insert(*orientation))
    {
        return Err("ios.orientations must not repeat an orientation".to_owned());
    }
    if let Some(region) = &ios.development_region
        && !valid_language_tag(region)
    {
        return Err(format!(
            "ios.developmentRegion {region:?} must be a language tag such as \"pt-BR\""
        ));
    }
    if ios.localizations.len() > 64 {
        return Err("ios.localizations is limited to 64 entries".to_owned());
    }
    let mut languages = HashSet::new();
    for language in &ios.localizations {
        if !valid_language_tag(language) || !languages.insert(language.to_ascii_lowercase()) {
            return Err(format!(
                "invalid or duplicate ios.localizations entry {language:?}"
            ));
        }
    }
    Ok(())
}

/// BCP 47 language tags as Xcode accepts them for regions: a 2-3 letter
/// language, then optional script/region/variant subtags (`pt-BR`,
/// `zh-Hans`, `es-419`).
fn valid_language_tag(value: &str) -> bool {
    let mut parts = value.split('-');
    let Some(language) = parts.next() else {
        return false;
    };
    value.len() <= 35
        && (2..=3).contains(&language.len())
        && language.bytes().all(|byte| byte.is_ascii_alphabetic())
        && parts.all(|part| {
            (1..=8).contains(&part.len()) && part.bytes().all(|byte| byte.is_ascii_alphanumeric())
        })
}

/// Sets the Xcode project's development region and known regions (the
/// template ships `en`). `DEVELOPMENT_LANGUAGE`, used by the app and extension
/// Info.plists, follows `developmentRegion`.
fn apply_ios_project_regions(pbx: &str, ios: &IosOptions) -> Result<String, String> {
    let Some(region) = &ios.development_region else {
        if ios.localizations.is_empty() {
            return Ok(pbx.to_owned());
        }
        let mut regions = vec!["en".to_owned()];
        regions.extend(ios.localizations.iter().cloned());
        return replace_ios_known_regions(pbx, &regions);
    };
    let development = "developmentRegion = en;";
    if !pbx.contains(development) {
        return Err("the iOS project template has no developmentRegion".to_owned());
    }
    let pbx = pbx.replacen(
        development,
        &format!("developmentRegion = \"{region}\";"),
        1,
    );
    replace_ios_known_regions(&pbx, &ios.effective_localizations())
}

fn replace_ios_known_regions(pbx: &str, regions: &[String]) -> Result<String, String> {
    let known = "knownRegions = (en, Base);";
    if !pbx.contains(known) {
        return Err("the iOS project template has no knownRegions".to_owned());
    }
    let mut values: Vec<String> = Vec::new();
    for region in regions.iter().map(String::as_str).chain(["Base"]) {
        if !values
            .iter()
            .any(|existing| existing.eq_ignore_ascii_case(region))
        {
            values.push(region.to_owned());
        }
    }
    let list = values
        .iter()
        .map(|region| format!("\"{region}\""))
        .collect::<Vec<_>>()
        .join(", ");
    Ok(pbx.replacen(known, &format!("knownRegions = ({list});"), 1))
}

/// Apple bundle identifiers: reverse-DNS, at least two components, only
/// letters, digits, hyphens and dots (no underscores, unlike Android).
fn valid_bundle_identifier(value: &str) -> bool {
    value.len() <= 155
        && value.split('.').count() >= 2
        && value.split('.').all(|part| {
            !part.is_empty()
                && part
                    .bytes()
                    .all(|byte| byte.is_ascii_alphanumeric() || byte == b'-')
        })
}

fn merge_ios_app_info(ios: &IosOptions, info: &mut serde_json::Value) -> Result<(), String> {
    let object = info
        .as_object_mut()
        .ok_or_else(|| "App/Info.plist must contain a top-level dictionary".to_owned())?;
    for (key, value) in &ios.usage_descriptions {
        object.insert(key.clone(), serde_json::Value::String(value.clone()));
    }
    if !ios.orientations.is_empty() {
        let values: Vec<serde_json::Value> = ios
            .orientations
            .iter()
            .map(|orientation| serde_json::Value::String(orientation.plist_value().to_owned()))
            .collect();
        object.insert(
            "UISupportedInterfaceOrientations".to_owned(),
            serde_json::Value::Array(values.clone()),
        );
        object.insert(
            "UISupportedInterfaceOrientations~ipad".to_owned(),
            serde_json::Value::Array(values),
        );
        // App Store validation rejects an iPad (TARGETED_DEVICE_FAMILY 1,2)
        // app that supports fewer than all four orientations unless it opts
        // out of multitasking; full screen keeps the lock on iPad.
        if ios.orientations.len() < 4 {
            object.insert(
                "UIRequiresFullScreen".to_owned(),
                serde_json::Value::Bool(true),
            );
        }
    }
    if let Some(region) = &ios.development_region {
        object.insert(
            "CFBundleDevelopmentRegion".to_owned(),
            serde_json::Value::String(region.clone()),
        );
    }
    let localizations = ios.effective_localizations();
    if !localizations.is_empty() {
        object.insert(
            "CFBundleLocalizations".to_owned(),
            serde_json::Value::Array(
                localizations
                    .into_iter()
                    .map(serde_json::Value::String)
                    .collect(),
            ),
        );
    }
    Ok(())
}

/// The names the user sees (home screen, Settings, App Store) keep the
/// manifest spelling, accents included; `PRODUCT_NAME` is only the
/// ASCII-safe executable and bundle folder name ([`ios_product_name`]).
fn merge_ios_app_names(name: &str, info: &mut serde_json::Value) -> Result<(), String> {
    let object = info
        .as_object_mut()
        .ok_or_else(|| "App/Info.plist must contain a top-level dictionary".to_owned())?;
    for key in ["CFBundleDisplayName", "CFBundleName"] {
        object.insert(key.to_owned(), serde_json::Value::String(name.to_owned()));
    }
    Ok(())
}

fn validate_ios_links(ios: &IosOptions) -> Result<(), String> {
    if ios.url_schemes.len() > 32 || ios.associated_domains.len() > 32 {
        return Err(
            "iOS URL schemes and associated domains are limited to 32 entries each".to_owned(),
        );
    }
    let mut schemes = HashSet::new();
    for scheme in &ios.url_schemes {
        let lower = scheme.to_ascii_lowercase();
        if !valid_uri_scheme(scheme)
            || matches!(lower.as_str(), "http" | "https" | "file")
            || lower.starts_with("pam-native-")
            || !schemes.insert(lower)
        {
            return Err(format!(
                "invalid or duplicate ios.urlSchemes entry {scheme:?}"
            ));
        }
    }
    let mut domains = HashSet::new();
    for domain in &ios.associated_domains {
        let host = domain.strip_prefix("applinks:").unwrap_or("");
        let host = host.strip_prefix("*.").unwrap_or(host);
        if !valid_deep_link_host(host)
            || !host.split('.').all(|part| {
                !part.is_empty()
                    && part.len() <= 63
                    && !part.starts_with('-')
                    && !part.ends_with('-')
            })
            || !domains.insert(domain.to_ascii_lowercase())
        {
            return Err(format!(
                "invalid or duplicate ios.associatedDomains entry {domain:?}; expected applinks:example.com"
            ));
        }
    }
    Ok(())
}

fn merge_ios_links(
    ios: &IosOptions,
    info: &mut serde_json::Value,
    entitlements: &mut serde_json::Value,
) -> Result<bool, String> {
    validate_ios_links(ios)?;
    if !ios.url_schemes.is_empty() {
        merge_plist_value(
            info,
            serde_json::json!({"CFBundleURLTypes":[{
                "CFBundleTypeRole":"Editor", "CFBundleURLName":"PAM application links", "CFBundleURLSchemes":ios.url_schemes
            }]}),
            "ios.urlSchemes",
        )?;
    }
    if !ios.associated_domains.is_empty() {
        merge_plist_value(
            entitlements,
            serde_json::json!({"com.apple.developer.associated-domains":ios.associated_domains}),
            "ios.associatedDomains",
        )?;
    }
    Ok(!ios.associated_domains.is_empty())
}

/// `linking.openSchemes` on iOS: `LSApplicationQueriesSchemes` for
/// `canOpenURL` and `PamOpenURLSchemes`, the list SystemModule accepts.
fn merge_ios_open_schemes(
    linking: &LinkingOptions,
    info: &mut serde_json::Value,
) -> Result<(), String> {
    linking.validate()?;
    let object = info
        .as_object_mut()
        .ok_or_else(|| "App/Info.plist must contain a top-level dictionary".to_owned())?;
    object.insert(
        "PamOpenURLSchemes".to_owned(),
        serde_json::json!(linking.open_schemes),
    );
    if !linking.open_schemes.is_empty() {
        merge_plist_value(
            info,
            serde_json::json!({"LSApplicationQueriesSchemes": linking.open_schemes}),
            "linking.openSchemes",
        )?;
    }
    Ok(())
}

fn valid_uri_scheme(value: &str) -> bool {
    let mut characters = value.chars();
    characters
        .next()
        .is_some_and(|value| value.is_ascii_alphabetic())
        && characters.all(|value| value.is_ascii_alphanumeric() || matches!(value, '+' | '-' | '.'))
        && value.len() <= 64
}

fn valid_deep_link_host(value: &str) -> bool {
    !value.is_empty()
        && value.len() <= 253
        && value
            .chars()
            .all(|character| character.is_ascii_alphanumeric() || matches!(character, '.' | '-'))
        && !value.starts_with('.')
        && !value.starts_with('-')
        && !value.ends_with('.')
        && !value.ends_with('-')
}

fn discover_plugins(root: &Path, app: &NativeManifest) -> Result<Vec<NativePlugin>, String> {
    let composer_directory = root.join("vendor/composer");
    let installed_path = composer_directory.join("installed.json");
    if !installed_path.is_file() {
        return Ok(Vec::new());
    }
    let metadata = installed_path
        .metadata()
        .map_err(|error| format!("cannot inspect {}: {error}", installed_path.display()))?;
    if metadata.len() > MAX_FILE_BYTES {
        return Err(format!(
            "Composer metadata {} exceeds the 8 MiB safety limit",
            installed_path.display()
        ));
    }
    let contents = fs::read_to_string(&installed_path)
        .map_err(|error| format!("cannot read {}: {error}", installed_path.display()))?;
    let installed: ComposerInstalled = serde_json::from_str(&contents)
        .map_err(|error| format!("invalid {}: {error}", installed_path.display()))?;
    let composer_directory = fs::canonicalize(&composer_directory).map_err(|error| {
        format!(
            "cannot resolve Composer directory {}: {error}",
            composer_directory.display()
        )
    })?;
    let vendor_directory = fs::canonicalize(root.join("vendor"))
        .map_err(|error| format!("cannot resolve Composer vendor directory: {error}"))?;
    let packages = installed.packages();
    let current_version_text = packages
        .iter()
        .find(|package| package.name == "pushinbr/pam-native")
        .map(|package| package.version.clone())
        .unwrap_or_else(|| env!("CARGO_PKG_VERSION").to_owned());
    let current_version = installed_release_version(&current_version_text)?;
    let mut plugins = Vec::new();

    for package in packages {
        let Some(extra) = package.extra.pam_native else {
            continue;
        };
        let Some(plugin_descriptor) = extra.plugin else {
            continue;
        };
        let install_path = package.install_path.ok_or_else(|| {
            format!(
                "Pam Native plugin package {} has no Composer install-path",
                package.name
            )
        })?;
        if !valid_composer_package(&package.name) {
            return Err(format!(
                "Pam Native plugin package name {:?} is invalid",
                package.name
            ));
        }
        validate_composer_install_path(&install_path)?;
        validate_relative_path(&plugin_descriptor)?;
        let package_root =
            fs::canonicalize(composer_directory.join(&install_path)).map_err(|error| {
                format!(
                    "cannot resolve Composer package {} at {}: {error}",
                    package.name,
                    composer_directory.join(&install_path).display()
                )
            })?;
        if !package_root.is_dir() {
            return Err(format!(
                "Composer package {} install path is not a directory",
                package.name
            ));
        }
        if !package_root.starts_with(&vendor_directory) {
            return Err(format!(
                "Composer package {} install path escapes the project vendor directory",
                package.name
            ));
        }
        let descriptor =
            fs::canonicalize(package_root.join(&plugin_descriptor)).map_err(|error| {
                format!(
                    "cannot resolve Pam Native plugin descriptor for {}: {error}",
                    package.name
                )
            })?;
        if !descriptor.starts_with(&package_root) {
            return Err(format!(
                "Pam Native plugin descriptor for {} escapes its Composer package",
                package.name
            ));
        }
        let descriptor_metadata = descriptor
            .metadata()
            .map_err(|error| format!("cannot inspect {}: {error}", descriptor.display()))?;
        if !descriptor_metadata.is_file() || descriptor_metadata.len() > PLUGIN_MANIFEST_MAX_BYTES {
            return Err(format!(
                "Pam Native plugin descriptor for {} must be a file no larger than 1 MiB",
                package.name
            ));
        }
        let descriptor_bytes = fs::read(&descriptor)
            .map_err(|error| format!("cannot read {}: {error}", descriptor.display()))?;
        let plugin_manifest: PluginManifest = serde_json::from_slice(&descriptor_bytes)
            .map_err(|error| format!("invalid {}: {error}", descriptor.display()))?;
        validate_plugin_manifest(
            &package.name,
            &package_root,
            &plugin_manifest,
            app,
            current_version,
            &current_version_text,
        )?;
        let coupled_plugins = package
            .require
            .keys()
            .filter(|dependency| {
                dependency.starts_with("pushinbr/pam-native-")
                    && dependency.as_str() != "pushinbr/pam-native"
            })
            .cloned()
            .collect::<Vec<_>>();
        if !coupled_plugins.is_empty() {
            return Err(format!(
                "plugin {} depends on sibling PAM Native plugins: {}; depend only on pushinbr/pam-native and negotiate public capabilities instead",
                package.name,
                coupled_plugins.join(", ")
            ));
        }
        let idl_digest = plugin_manifest
            .idl
            .as_ref()
            .map(|path| digest_plugin_idl(&package.name, &package_root, path))
            .transpose()?;
        plugins.push(NativePlugin {
            package: package.name,
            package_version: package.version,
            root: package_root,
            descriptor,
            descriptor_digest: format!("{:x}", Sha256::digest(&descriptor_bytes)),
            idl_digest,
            manifest: plugin_manifest,
        });
    }

    plugins.sort_by(|left, right| left.package.cmp(&right.package));
    validate_plugin_bindings(app, &plugins)?;
    validate_plugin_config(app, &plugins)?;
    Ok(plugins)
}

fn validate_plugin_config(app: &NativeManifest, plugins: &[NativePlugin]) -> Result<(), String> {
    let mut keys = BTreeMap::new();
    for plugin in plugins {
        let Some(share) = &plugin.manifest.share else {
            continue;
        };
        if !plugin_share::valid_config_key(&share.config_key) {
            return Err(format!(
                "plugin {} share configKey {:?} must be a lowerCamelCase identifier",
                plugin.package, share.config_key
            ));
        }
        if let Some(other) = keys.insert(share.config_key.as_str(), plugin.package.as_str()) {
            return Err(format!(
                "plugins {other} and {} both use the configuration key {:?}",
                plugin.package, share.config_key
            ));
        }
        plugin_share_types(app, plugin)?;
    }
    for key in app.plugins.keys() {
        if !keys.contains_key(key.as_str()) {
            return Err(format!(
                "{MANIFEST_NAME} plugins.{key} is not used by any installed plugin"
            ));
        }
    }
    Ok(())
}

/// The MIME types a plugin receives through share sheets, after applying the
/// application's `plugins.<configKey>` configuration.
fn plugin_share_types(
    app: &NativeManifest,
    plugin: &NativePlugin,
) -> Result<Option<Vec<plugin_share::ShareType>>, String> {
    plugin
        .manifest
        .share
        .as_ref()
        .map(|share| {
            plugin_share::resolve(&plugin.package, share, app.plugins.get(&share.config_key))
        })
        .transpose()
}

/// Every MIME type the Android launcher activity accepts from share sheets:
/// the application's `android.shareTargets` and each plugin's `share`.
fn android_share_types(project: &Project) -> Result<Vec<plugin_share::ShareType>, String> {
    let mut types = project
        .manifest
        .android
        .share_targets
        .iter()
        .map(|mime| plugin_share::ShareType {
            mime: mime.clone(),
            multiple: true,
        })
        .collect::<Vec<_>>();
    for plugin in &project.plugins {
        types.extend(plugin_share_types(&project.manifest, plugin)?.unwrap_or_default());
    }
    Ok(plugin_share::merge(types))
}

fn installed_pam_native_version(root: &Path) -> Result<String, String> {
    let installed_path = root.join("vendor/composer/installed.json");
    let contents = fs::read_to_string(&installed_path)
        .map_err(|error| format!("cannot read {}: {error}", installed_path.display()))?;
    let installed: ComposerInstalled = serde_json::from_str(&contents)
        .map_err(|error| format!("invalid {}: {error}", installed_path.display()))?;
    installed
        .packages()
        .iter()
        .find(|package| package.name == "pushinbr/pam-native")
        .map(|package| package.version.clone())
        .ok_or_else(|| "Composer package pushinbr/pam-native is not installed".to_owned())
}

fn validate_plugin_manifest(
    package: &str,
    root: &Path,
    manifest: &PluginManifest,
    app: &NativeManifest,
    current_version: (u32, u32, u32),
    current_version_text: &str,
) -> Result<(), String> {
    if manifest.version != 1 {
        return Err(format!(
            "plugin {package} uses unsupported manifest version {}; expected 1",
            manifest.version
        ));
    }
    if manifest.protocol != PLUGIN_PROTOCOL_VERSION {
        return Err(format!(
            "plugin {package} requires protocol {}, but this SDK implements {}",
            manifest.protocol, PLUGIN_PROTOCOL_VERSION
        ));
    }
    validate_plugin_capabilities(package, "required", &manifest.capabilities.required)?;
    validate_plugin_capabilities(package, "optional", &manifest.capabilities.optional)?;
    let missing = manifest
        .capabilities
        .required
        .iter()
        .filter(|capability| !PLUGIN_CAPABILITIES.contains(&capability.as_str()))
        .cloned()
        .collect::<Vec<_>>();
    if !missing.is_empty() {
        return Err(format!(
            "plugin {package} requires unavailable capabilities: {}",
            missing.join(", ")
        ));
    }
    let minimum = parse_release_version(&manifest.pam_native.minimum)
        .map_err(|error| format!("plugin {package} has invalid pamNative.minimum: {error}"))?;
    let maximum =
        parse_release_version(&manifest.pam_native.maximum_exclusive).map_err(|error| {
            format!("plugin {package} has invalid pamNative.maximumExclusive: {error}")
        })?;
    if minimum >= maximum {
        return Err(format!(
            "plugin {package} compatibility minimum must be lower than maximumExclusive"
        ));
    }
    if current_version < minimum || current_version >= maximum {
        return Err(format!(
            "plugin {package} supports Pam Native {} through {}, exclusive; installed SDK is {}",
            manifest.pam_native.minimum,
            manifest.pam_native.maximum_exclusive,
            current_version_text
        ));
    }
    if let Some(provider) = &manifest.php.provider
        && !valid_php_class_name(provider)
    {
        return Err(format!(
            "plugin {package} has invalid PHP provider {provider:?}"
        ));
    }
    if manifest.android.min_sdk < ANDROID_MIN_SDK_FLOOR
        || manifest.android.min_sdk > app.android.min_sdk
    {
        return Err(format!(
            "plugin {package} requires Android minSdk {}, but the app uses {}; plugin minSdk must be between {ANDROID_MIN_SDK_FLOOR} and the app minSdk",
            manifest.android.min_sdk, app.android.min_sdk
        ));
    }
    if let Some(namespace) = &manifest.android.namespace
        && !valid_application_id(namespace)
    {
        return Err(format!(
            "plugin {package} has invalid Android namespace {namespace:?}"
        ));
    }
    for permission in &manifest.android.permissions {
        if !valid_android_permission(permission) {
            return Err(format!(
                "plugin {package} has invalid Android permission {permission:?}"
            ));
        }
    }
    for repository in &manifest.android.repositories {
        if !repository.starts_with("https://")
            || repository.contains(['\n', '\r', '\0', '"'])
            || repository.len() > 2048
        {
            return Err(format!(
                "plugin {package} repository URLs must use HTTPS and contain no control characters"
            ));
        }
    }
    for dependency in &manifest.android.dependencies {
        if !valid_maven_coordinate(dependency) {
            return Err(format!(
                "plugin {package} has invalid Maven dependency {dependency:?}"
            ));
        }
    }
    for path in android_plugin_paths(&manifest.android) {
        validate_plugin_path(package, root, path)?;
    }
    if !valid_ios_version(&manifest.ios.minimum_version) {
        return Err(format!(
            "plugin {package} has invalid iOS minimumVersion {:?}; expected major.minor",
            manifest.ios.minimum_version
        ));
    }
    let plugin_ios =
        parse_ios_version(&manifest.ios.minimum_version).expect("validated plugin iOS version");
    let app_ios =
        parse_ios_version(&app.ios.minimum_version).expect("validated application iOS version");
    if plugin_ios > app_ios {
        return Err(format!(
            "plugin {package} requires iOS {}, but the app minimum is {}; raise ios.minimumVersion in {MANIFEST_NAME}",
            manifest.ios.minimum_version, app.ios.minimum_version
        ));
    }
    for path in ios_plugin_paths(&manifest.ios) {
        validate_plugin_path(package, root, path)?;
        let expects_directory = manifest.ios.source_dirs.contains(path)
            || manifest.ios.resource_dirs.contains(path)
            || manifest.ios.extensions.iter().any(|extension| {
                extension.source_dirs.contains(path) || extension.resource_dirs.contains(path)
            });
        if expects_directory && !root.join(path).is_dir() {
            return Err(format!(
                "plugin {package} iOS path {} must be a directory",
                path.display()
            ));
        }
    }
    validate_ios_integration(package, &manifest.ios)?;
    if let Some(idl) = &manifest.idl {
        validate_plugin_path(package, root, idl)?;
        if !root.join(idl).is_file() {
            return Err(format!(
                "plugin {package} IDL {} must be a file",
                idl.display()
            ));
        }
    }
    for binding in &manifest.modules {
        validate_binding(package, "module", &binding.name, &binding.class)?;
        validate_ios_binding(package, "module", binding.ios_class.as_deref())?;
    }
    for binding in &manifest.views {
        validate_binding(package, "view", &binding.name, &binding.class)?;
        validate_ios_binding(package, "view", binding.ios_class.as_deref())?;
    }
    Ok(())
}

fn validate_plugin_capabilities(
    package: &str,
    kind: &str,
    capabilities: &[String],
) -> Result<(), String> {
    if capabilities.len() > 64
        || capabilities.iter().collect::<BTreeSet<_>>().len() != capabilities.len()
    {
        return Err(format!(
            "plugin {package} has an invalid {kind} capability list"
        ));
    }
    if capabilities.iter().any(|capability| {
        capability.len() > 96
            || capability.split(['.', '_', '-']).count() < 2
            || capability.split(['.', '_', '-']).count() > 8
            || !capability.bytes().enumerate().all(|(index, byte)| {
                byte.is_ascii_lowercase()
                    || byte.is_ascii_digit()
                    || (index > 0 && matches!(byte, b'.' | b'_' | b'-'))
            })
    }) {
        return Err(format!("plugin {package} has an invalid {kind} capability"));
    }
    Ok(())
}

fn validate_plugin_bindings(app: &NativeManifest, plugins: &[NativePlugin]) -> Result<(), String> {
    let mut modules = app
        .modules
        .iter()
        .map(|module| module.name.clone())
        .collect::<HashSet<_>>();
    let mut views = app
        .views
        .iter()
        .map(|view| view.name.clone())
        .collect::<HashSet<_>>();
    for plugin in plugins {
        for module in &plugin.manifest.modules {
            if !modules.insert(module.name.clone()) {
                return Err(format!(
                    "duplicate native module name {:?} introduced by plugin {}",
                    module.name, plugin.package
                ));
            }
        }
        for view in &plugin.manifest.views {
            if !views.insert(view.name.clone()) {
                return Err(format!(
                    "duplicate native view name {:?} introduced by plugin {}",
                    view.name, plugin.package
                ));
            }
        }
    }
    Ok(())
}

fn android_plugin_paths(android: &PluginAndroid) -> Vec<&PathBuf> {
    let mut paths = Vec::new();
    paths.extend(&android.local_aars);
    paths.extend(&android.source_dirs);
    paths.extend(&android.resource_dirs);
    paths.extend(&android.asset_dirs);
    paths.extend(&android.jni_lib_dirs);
    paths.extend(android.manifest.iter());
    paths.extend(android.consumer_rules.iter());
    paths
}

fn ios_plugin_paths(ios: &PluginIos) -> Vec<&PathBuf> {
    let mut paths = ios
        .source_dirs
        .iter()
        .chain(ios.resource_dirs.iter())
        .collect::<Vec<_>>();
    paths.extend(ios.entitlements.iter());
    paths.extend(ios.info_plist.iter());
    for extension in &ios.extensions {
        paths.extend(extension.source_dirs.iter());
        paths.extend(extension.resource_dirs.iter());
        paths.extend(extension.entitlements.iter());
        paths.extend(extension.info_plist.iter());
    }
    paths
}

fn validate_ios_integration(package: &str, ios: &PluginIos) -> Result<(), String> {
    let mut package_urls = HashSet::new();
    for dependency in &ios.swift_packages {
        if !dependency.url.starts_with("https://")
            || !dependency.url.ends_with(".git")
            || dependency.url.len() > 2048
            || dependency.url.contains(['\n', '\r', '\0', '"'])
        {
            return Err(format!(
                "plugin {package} Swift package URL must be a safe HTTPS .git URL"
            ));
        }
        if !package_urls.insert(&dependency.url) {
            return Err(format!(
                "plugin {package} declares Swift package {} more than once",
                dependency.url
            ));
        }
        if dependency.requirement.value.is_empty()
            || dependency.requirement.value.len() > 160
            || dependency
                .requirement
                .value
                .contains(['\n', '\r', '\0', '"'])
        {
            return Err(format!(
                "plugin {package} Swift package requirement value is invalid"
            ));
        }
        if dependency.products.is_empty()
            || dependency
                .products
                .iter()
                .any(|product| !valid_apple_identifier(product))
        {
            return Err(format!(
                "plugin {package} Swift package products must be non-empty safe identifiers"
            ));
        }
    }
    if ios
        .frameworks
        .iter()
        .any(|framework| !valid_apple_identifier(framework))
    {
        return Err(format!(
            "plugin {package} contains an invalid Apple framework name"
        ));
    }
    for (key, value) in &ios.usage_descriptions {
        if !(key.starts_with("NS") || key == "NFCReaderUsageDescription")
            || !key.ends_with("UsageDescription")
            || !valid_apple_identifier(key)
            || value.trim().is_empty()
            || value.len() > 1000
            || value.contains('\0')
        {
            return Err(format!(
                "plugin {package} contains an invalid iOS usage description"
            ));
        }
    }
    let mut extension_names = HashSet::new();
    let mut bundle_suffixes = HashSet::new();
    for extension in &ios.extensions {
        if !valid_apple_identifier(&extension.name)
            || !valid_bundle_suffix(&extension.bundle_suffix)
            || !extension_names.insert(&extension.name)
            || !bundle_suffixes.insert(&extension.bundle_suffix)
            || extension.source_dirs.is_empty()
        {
            return Err(format!(
                "plugin {package} contains an invalid iOS extension declaration"
            ));
        }
    }
    Ok(())
}

fn valid_apple_identifier(value: &str) -> bool {
    !value.is_empty()
        && value.len() <= 128
        && value
            .bytes()
            .next()
            .is_some_and(|byte| byte.is_ascii_alphabetic() || byte == b'_')
        && value
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'_' | b'-' | b'.' | b'+'))
}

fn valid_bundle_suffix(value: &str) -> bool {
    !value.is_empty()
        && value.len() <= 120
        && value.split('.').all(|part| {
            !part.is_empty()
                && part
                    .bytes()
                    .all(|byte| byte.is_ascii_lowercase() || byte.is_ascii_digit() || byte == b'-')
        })
}

fn validate_plugin_path(package: &str, root: &Path, path: &Path) -> Result<(), String> {
    validate_relative_path(path)
        .map_err(|error| format!("plugin {package} path {}: {error}", path.display()))?;
    let resolved = fs::canonicalize(root.join(path)).map_err(|error| {
        format!(
            "plugin {package} path {} cannot be resolved: {error}",
            path.display()
        )
    })?;
    if !resolved.starts_with(root) {
        return Err(format!(
            "plugin {package} path {} escapes its Composer package",
            path.display()
        ));
    }
    Ok(())
}

fn digest_plugin_idl(package: &str, root: &Path, path: &Path) -> Result<String, String> {
    let resolved = fs::canonicalize(root.join(path)).map_err(|error| {
        format!(
            "plugin {package} IDL {} cannot be resolved: {error}",
            path.display()
        )
    })?;
    if !resolved.starts_with(root) || !resolved.is_file() {
        return Err(format!(
            "plugin {package} IDL {} must be a package file",
            path.display()
        ));
    }
    let metadata = fs::metadata(&resolved)
        .map_err(|error| format!("cannot inspect plugin {package} IDL: {error}"))?;
    if metadata.len() > PLUGIN_MANIFEST_MAX_BYTES {
        return Err(format!(
            "plugin {package} IDL exceeds the one MiB safety limit"
        ));
    }
    let bytes = fs::read(&resolved)
        .map_err(|error| format!("cannot read plugin {package} IDL: {error}"))?;
    Ok(format!("{:x}", Sha256::digest(bytes)))
}

fn validate_binding(package: &str, kind: &str, name: &str, class: &str) -> Result<(), String> {
    if !valid_module_name(name) {
        return Err(format!(
            "plugin {package} {kind} name {name:?} must use lowercase letters, digits, dots, _ or -"
        ));
    }
    if !valid_class_name(class) {
        return Err(format!(
            "plugin {package} has invalid Kotlin {kind} class {class:?}"
        ));
    }
    Ok(())
}

fn validate_ios_binding(package: &str, kind: &str, class: Option<&str>) -> Result<(), String> {
    if let Some(class) = class
        && !valid_swift_class_name(class)
    {
        return Err(format!(
            "plugin {package} has invalid Swift {kind} class {class:?}"
        ));
    }
    Ok(())
}

/// Version of the installed `pushinbr/pam-native` used to check plugin
/// compatibility. Branch installs (`dev-<branch>`, `<x>.x-dev`) carry no
/// release number, so they are checked against the CLI built from that same
/// source instead of failing the whole build.
fn installed_release_version(version: &str) -> Result<(u32, u32, u32), String> {
    let release = version.strip_prefix('v').unwrap_or(version);
    if release.starts_with("dev-") || release.ends_with("-dev") {
        return parse_release_version(env!("CARGO_PKG_VERSION"));
    }
    parse_release_version(release)
}

fn parse_release_version(value: &str) -> Result<(u32, u32, u32), String> {
    let release = value
        .split_once(['-', '+'])
        .map_or(value, |(release, _)| release);
    let numbers = release
        .split('.')
        .map(|part| {
            part.parse::<u32>()
                .map_err(|_| format!("{value:?} is not a semantic release version"))
        })
        .collect::<Result<Vec<_>, _>>()?;
    if numbers.len() != 3 {
        return Err(format!("{value:?} must contain major.minor.patch"));
    }
    Ok((numbers[0], numbers[1], numbers[2]))
}

fn valid_composer_package(value: &str) -> bool {
    let mut parts = value.split('/');
    parts.next().is_some_and(valid_composer_part)
        && parts.next().is_some_and(valid_composer_part)
        && parts.next().is_none()
}

fn valid_composer_part(value: &str) -> bool {
    !value.is_empty()
        && value.len() <= 96
        && value.bytes().all(|byte| {
            byte.is_ascii_lowercase() || byte.is_ascii_digit() || b"._-".contains(&byte)
        })
}

fn valid_php_class_name(value: &str) -> bool {
    !value.starts_with('\\')
        && value.split('\\').all(|part| {
            !part.is_empty()
                && part
                    .bytes()
                    .next()
                    .is_some_and(|byte| byte.is_ascii_alphabetic() || byte == b'_')
                && part
                    .bytes()
                    .all(|byte| byte.is_ascii_alphanumeric() || byte == b'_')
        })
}

fn valid_android_permission(value: &str) -> bool {
    let Some(permission) = value.strip_prefix("android.permission.") else {
        return false;
    };
    if permission.is_empty() || value.len() > 160 {
        return false;
    }
    let parts = permission.split('.').collect::<Vec<_>>();
    parts.iter().enumerate().all(|(index, part)| {
        !part.is_empty()
            && part.bytes().all(|byte| {
                if index + 1 == parts.len() {
                    byte.is_ascii_uppercase() || byte.is_ascii_digit() || byte == b'_'
                } else {
                    byte.is_ascii_lowercase() || byte.is_ascii_digit() || byte == b'_'
                }
            })
    })
}

fn valid_maven_coordinate(value: &str) -> bool {
    let parts = value.split(':').collect::<Vec<_>>();
    (3..=4).contains(&parts.len())
        && value.len() <= 300
        && parts.iter().all(|part| {
            !part.is_empty()
                && part
                    .bytes()
                    .all(|byte| byte.is_ascii_alphanumeric() || b"._-+[](),".contains(&byte))
        })
}

fn validate_relative_path(path: &Path) -> Result<(), String> {
    if path.as_os_str().is_empty()
        || path.is_absolute()
        || path
            .components()
            .any(|component| !matches!(component, Component::Normal(_)))
    {
        return Err(format!("unsafe project-relative path {}", path.display()));
    }
    Ok(())
}

fn validate_composer_install_path(path: &Path) -> Result<(), String> {
    if path.as_os_str().is_empty()
        || path.is_absolute()
        || path
            .components()
            .any(|component| matches!(component, Component::RootDir | Component::Prefix(_)))
    {
        return Err(format!("unsafe Composer install path {}", path.display()));
    }
    Ok(())
}

fn valid_application_id(value: &str) -> bool {
    let parts = value.split('.').collect::<Vec<_>>();
    parts.len() >= 2
        && parts.iter().all(|part| {
            !part.is_empty()
                && part
                    .chars()
                    .next()
                    .is_some_and(|character| character.is_ascii_alphabetic())
                && part
                    .chars()
                    .all(|character| character.is_ascii_alphanumeric() || character == '_')
        })
}

fn valid_module_name(value: &str) -> bool {
    !value.is_empty()
        && value.len() <= 64
        && value.chars().all(|character| {
            character.is_ascii_lowercase()
                || character.is_ascii_digit()
                || matches!(character, '.' | '_' | '-')
        })
}

fn valid_class_name(value: &str) -> bool {
    value.split('.').count() >= 2
        && value.split('.').all(|part| {
            !part.is_empty()
                && part
                    .chars()
                    .next()
                    .is_some_and(|character| character.is_ascii_alphabetic() || character == '_')
                && part
                    .chars()
                    .all(|character| character.is_ascii_alphanumeric() || character == '_')
        })
}

fn valid_swift_class_name(value: &str) -> bool {
    !value.is_empty()
        && value.len() <= 240
        && value.split('.').all(|part| {
            !part.is_empty()
                && part
                    .bytes()
                    .next()
                    .is_some_and(|byte| byte.is_ascii_alphabetic() || byte == b'_')
                && part
                    .bytes()
                    .all(|byte| byte.is_ascii_alphanumeric() || byte == b'_')
        })
}

fn valid_ios_version(value: &str) -> bool {
    parse_ios_version(value).is_some()
}

fn parse_ios_version(value: &str) -> Option<(u32, u32)> {
    let mut parts = value.split('.');
    let major = parts.next()?.parse().ok()?;
    let minor = parts.next()?.parse().ok()?;
    parts.next().is_none().then_some((major, minor))
}

fn native_home() -> Result<PathBuf, String> {
    let mut candidates = Vec::new();
    if let Some(configured) = std::env::var_os("PAM_NATIVE_HOME") {
        candidates.push(PathBuf::from(configured));
    }
    candidates.push(PathBuf::from(env!("CARGO_MANIFEST_DIR")).join("pam-native"));
    if let Ok(executable) = std::env::current_exe()
        && let Some(binary) = executable.parent()
    {
        candidates.push(binary.join("../share/pam/native"));
        candidates.push(binary.join("../lib/pam/native"));
    }
    candidates
        .into_iter()
        .find_map(|candidate| {
            let resolved = fs::canonicalize(candidate).ok()?;
            resolved
                .join("android/settings.gradle.kts")
                .is_file()
                .then_some(resolved)
        })
        .ok_or_else(|| {
            "Pam Native SDK was not found; set PAM_NATIVE_HOME to its verified installation"
                .to_owned()
        })
}

fn pam_home() -> Result<PathBuf, String> {
    let mut candidates = Vec::new();
    if let Some(configured) = std::env::var_os("PAM_HOME") {
        candidates.push(PathBuf::from(configured));
    }
    candidates.push(PathBuf::from(env!("CARGO_MANIFEST_DIR")));
    if let Ok(executable) = std::env::current_exe()
        && let Some(binary) = executable.parent()
    {
        candidates.push(binary.join("../share/pam"));
        candidates.push(binary.join("../lib/pam"));
    }
    candidates
        .into_iter()
        .find_map(|candidate| {
            let resolved = fs::canonicalize(candidate).ok()?;
            resolved
                .join("runtime/catalog.json")
                .is_file()
                .then_some(resolved)
        })
        .ok_or_else(|| "PAM runtime catalog was not found; set PAM_HOME".to_owned())
}

fn load_runtime_catalog(pam_home: &Path) -> Result<RuntimeCatalog, String> {
    let path = pam_home.join("runtime/catalog.json");
    let contents = fs::read_to_string(&path)
        .map_err(|error| format!("cannot read runtime catalog {}: {error}", path.display()))?;
    let catalog: RuntimeCatalog = serde_json::from_str(&contents)
        .map_err(|error| format!("invalid runtime catalog {}: {error}", path.display()))?;
    if catalog.schema_version != 1 {
        return Err(format!(
            "unsupported runtime catalog schema {}; expected 1",
            catalog.schema_version
        ));
    }
    if !catalog.channels.contains_key(&catalog.default) {
        return Err("runtime catalog default does not name a channel".to_owned());
    }
    Ok(catalog)
}

fn resolve_runtime(project: &Project, pam_home: &Path) -> Result<ResolvedRuntime, String> {
    let catalog = load_runtime_catalog(pam_home)?;
    let id = catalog
        .channels
        .get(&project.manifest.runtime.php)
        .ok_or_else(|| {
            format!(
                "PHP {} has no {} runtime in this Pam Native SDK",
                project.manifest.runtime.php, project.manifest.runtime.channel
            )
        })?
        .clone();
    let release = catalog
        .releases
        .get(&id)
        .ok_or_else(|| format!("runtime catalog points to missing release {id}"))?
        .clone();
    Ok(ResolvedRuntime {
        root: pam_home.join("runtime/android").join(&id),
        ios_root: pam_home.join("runtime/ios").join(&id),
        tvos_root: pam_home.join("runtime/tvos").join(&id),
        id,
        release,
    })
}

fn write_runtime_lock(project: &Project, runtime: &ResolvedRuntime) -> Result<(), String> {
    let lock = RuntimeLock {
        schema_version: RUNTIME_LOCK_VERSION,
        runtime_id: &runtime.id,
        php_version: &runtime.release.php_version,
        runtime_revision: runtime.release.runtime_revision,
        channel: &project.manifest.runtime.channel,
        source_sha256: &runtime.release.source_sha256,
        android_api: runtime.release.android_api,
        ndk_version: &runtime.release.ndk_version,
        extensions: &runtime.release.extensions,
    };
    let bytes = serde_json::to_vec_pretty(&lock)
        .map_err(|error| format!("cannot encode runtime lock: {error}"))?;
    write_atomic(
        &project.root.join(".pam-native/runtime.lock.json"),
        &[bytes, b"\n".to_vec()].concat(),
    )
}

fn list_runtimes(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    let pam_home = pam_home()?;
    let catalog = load_runtime_catalog(&pam_home)?;
    println!("Pam Native PHP runtimes\n");
    for (series, id) in &catalog.channels {
        let release = catalog
            .releases
            .get(id)
            .ok_or_else(|| format!("runtime catalog points to missing release {id}"))?;
        let selected = series == &project.manifest.runtime.php;
        let installed = default_abis()
            .into_iter()
            .all(|abi| runtime_ready_at(&pam_home.join("runtime/android").join(id), abi));
        println!(
            "{} PHP {} · {} · {}",
            if selected { "*" } else { " " },
            release.php_version,
            id,
            if installed { "installed" } else { "not built" }
        );
    }
    Ok(0)
}

fn runtime_info(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    let runtime = resolve_runtime(&project, &pam_home()?)?;
    println!("Pam Native runtime\n");
    println!("PHP:          {}", runtime.release.php_version);
    println!("Runtime:      {}", runtime.id);
    println!("Revision:     {}", runtime.release.runtime_revision);
    println!("Android API:  {}", runtime.release.android_api);
    println!("NDK:          {}", runtime.release.ndk_version);
    println!("Extensions:   {}", runtime.release.extensions.join(", "));
    println!("Location:     {}", runtime.root.display());
    Ok(0)
}

fn runtime_use(options: RuntimeUseOptions) -> Result<u8, String> {
    if !matches!(options.php.as_str(), "8.4" | "8.5") {
        return Err("PHP runtime must be 8.4 or 8.5".to_owned());
    }
    let root = fs::canonicalize(&options.project).map_err(|error| {
        format!(
            "cannot resolve mobile project {}: {error}",
            options.project.display()
        )
    })?;
    let path = root.join(MANIFEST_NAME);
    let contents = fs::read_to_string(&path)
        .map_err(|error| format!("cannot read {}: {error}", path.display()))?;
    let mut manifest: serde_json::Value = serde_json::from_str(&contents)
        .map_err(|error| format!("invalid {}: {error}", path.display()))?;
    manifest["runtime"] = serde_json::json!({
        "php": options.php,
        "channel": "stable"
    });
    let bytes = serde_json::to_vec_pretty(&manifest)
        .map_err(|error| format!("cannot serialize {}: {error}", path.display()))?;
    write_atomic(&path, &[bytes, b"\n".to_vec()].concat())?;
    let project = load_project(&root)?;
    let pam_home = pam_home()?;
    let runtime = resolve_runtime(&project, &pam_home)?;
    write_runtime_lock(&project, &runtime)?;
    println!(
        "Selected PHP {} ({}) for {}.",
        runtime.release.php_version, runtime.id, project.manifest.name
    );
    if !default_abis()
        .into_iter()
        .all(|abi| runtime_ready_at(&runtime.root, abi))
    {
        println!(
            "Build it with: {}/runtime-builder/android/build.sh --php {} all",
            pam_home.display(),
            project.manifest.runtime.php
        );
    }
    Ok(0)
}

fn runtime_update(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    let runtime = resolve_runtime(&project, &pam_home()?)?;
    write_runtime_lock(&project, &runtime)?;
    println!(
        "Locked PHP {} to {}.",
        project.manifest.runtime.php, runtime.id
    );
    Ok(0)
}

/// Installs the verified PHP runtime and the prebuilt engines that `abis`
/// need and are missing. A device build (`pam dev`, `pam run`) asks only for
/// the connected device's ABI, so an older PAM without the 32-bit runtimes,
/// or a package without 32-bit engines, never blocks it or downloads the
/// whole runtime bundle again on every run; store builds ask for all four.
fn repair_android(project_path: &Path, abis: &[AndroidAbi]) -> Result<(), String> {
    let project = load_project(project_path)?;
    let pam_home = pam_home()?;
    let native_home = native_home()?;
    let runtime = resolve_runtime(&project, &pam_home)?;
    if let Some(missing) = missing_runtime_abis(&runtime.root, abis).first() {
        install_android_runtime_bundle(&project, &pam_home, abis).map_err(|error| {
            format!(
                "{error}; {}",
                missing_runtime_message(&runtime.release.php_version, *missing, "")
            )
        })?;
    }
    if abis.iter().any(|abi| !engine_ready_at(&native_home, *abi)) {
        install_android_renderer_bundle(&native_home)?;
    }

    write_runtime_lock(&project, &runtime)?;
    Ok(())
}

/// The ABIs of `abis` whose PHP runtime is not installed under `runtime_root`.
fn missing_runtime_abis(runtime_root: &Path, abis: &[AndroidAbi]) -> Vec<AndroidAbi> {
    abis.iter()
        .copied()
        .filter(|abi| !runtime_ready_at(runtime_root, *abi))
        .collect()
}

/// Why an Android build cannot use the PHP runtime for `abi`, with the way
/// out: a newer PAM for the 32-bit runtimes, or fewer ABIs.
fn missing_runtime_message(php_version: &str, abi: AndroidAbi, detail: &str) -> String {
    let hint = if abi.is_32_bit() {
        "; 32-bit runtimes ship with PAM releases after v2.2.20 (run `pam self-update`), or build with --abi arm64-v8a --abi x86_64"
    } else {
        ""
    };
    format!(
        "verified PHP {php_version} Android runtime is missing for {}{detail}{hint}",
        abi.android()
    )
}

fn install_android_runtime(project_path: PathBuf) -> Result<u8, String> {
    repair_android(&project_path, &default_abis())?;
    let project = load_project(&project_path)?;
    let runtime = resolve_runtime(&project, &pam_home()?)?;
    println!(
        "Installed verified PHP {} Android runtime and PAM Native engines.",
        runtime.release.php_version
    );
    Ok(0)
}

fn install_android_runtime_bundle(
    project: &Project,
    pam_home: &Path,
    abis: &[AndroidAbi],
) -> Result<(), String> {
    let asset = "pam-android-runtime.tar.gz";
    let configured_base = std::env::var("PAM_RELEASE_BASE_URL").ok();
    let base = android_runtime_release_base(configured_base.as_deref());
    if !base.starts_with("https://") && std::env::var_os("PAM_RELEASE_BASE_URL").is_none() {
        return Err("refusing a non-HTTPS Android runtime release URL".to_owned());
    }
    let temporary = std::env::temp_dir().join(format!(
        "pam-android-runtime-{}-{}",
        std::process::id(),
        SystemTime::now()
            .duration_since(SystemTime::UNIX_EPOCH)
            .map_err(|error| error.to_string())?
            .as_nanos()
    ));
    fs::create_dir(&temporary)
        .map_err(|error| format!("cannot create {}: {error}", temporary.display()))?;
    let result = (|| {
        let archive = temporary.join(asset);
        let checksum = temporary.join(format!("{asset}.sha256"));
        download_release_asset(
            &format!("{base}/{asset}"),
            &archive,
            MAX_ANDROID_RUNTIME_ARCHIVE_BYTES,
        )?;
        download_release_asset(
            &format!("{base}/{asset}.sha256"),
            &checksum,
            MAX_CHECKSUM_BYTES,
        )?;
        verify_release_checksum(&archive, &checksum, asset)?;

        let listing = Command::new("tar")
            .args(["-tzf"])
            .arg(&archive)
            .output()
            .map_err(|error| format!("cannot inspect Android runtime archive: {error}"))?;
        if !listing.status.success() {
            return Err(format!(
                "cannot inspect Android runtime archive: {}",
                listing.status
            ));
        }
        for line in String::from_utf8_lossy(&listing.stdout).lines() {
            if !safe_android_runtime_archive_path(Path::new(line)) {
                return Err(format!("unsafe Android runtime archive path: {line}"));
            }
        }
        let extracted = temporary.join("extracted");
        fs::create_dir(&extracted)
            .map_err(|error| format!("cannot create {}: {error}", extracted.display()))?;
        let status = Command::new("tar")
            .args(["-xzf"])
            .arg(&archive)
            .arg("-C")
            .arg(&extracted)
            .status()
            .map_err(|error| format!("cannot extract Android runtime archive: {error}"))?;
        if !status.success() {
            return Err(format!("Android runtime extraction failed with {status}"));
        }

        let runtime = resolve_runtime(project, &extracted)?;
        if let Some(abi) = missing_runtime_abis(&runtime.root, abis).first() {
            return Err(missing_runtime_message(
                &runtime.release.php_version,
                *abi,
                " in the downloaded Android runtime archive",
            ));
        }
        copy_tree(
            &extracted.join("runtime/android"),
            &pam_home.join("runtime/android"),
            &[],
        )?;
        Ok(())
    })();
    let cleanup = fs::remove_dir_all(&temporary);
    match (result, cleanup) {
        (Err(error), _) => Err(error),
        (Ok(()), Err(error)) => Err(format!(
            "Android runtime installed, but temporary files could not be removed: {error}"
        )),
        (Ok(()), Ok(())) => Ok(()),
    }
}

fn install_android_renderer_bundle(native_home: &Path) -> Result<(), String> {
    let version = env!("CARGO_PKG_VERSION");
    let asset = format!("pam-native-android-renderer-{version}.tar.gz");
    let base = format!("https://github.com/push-in/pam-native/releases/download/v{version}");
    let temporary = std::env::temp_dir().join(format!(
        "pam-native-renderer-{}-{}",
        std::process::id(),
        SystemTime::now()
            .duration_since(SystemTime::UNIX_EPOCH)
            .map_err(|error| error.to_string())?
            .as_nanos()
    ));
    fs::create_dir(&temporary)
        .map_err(|error| format!("cannot create {}: {error}", temporary.display()))?;
    let result = (|| {
        let archive = temporary.join(&asset);
        let checksum = temporary.join(format!("{asset}.sha256"));
        download_release_asset(
            &format!("{base}/{asset}"),
            &archive,
            MAX_ANDROID_RUNTIME_ARCHIVE_BYTES,
        )?;
        download_release_asset(
            &format!("{base}/{asset}.sha256"),
            &checksum,
            MAX_CHECKSUM_BYTES,
        )?;
        verify_release_checksum(&archive, &checksum, &asset)?;

        let root = format!("pam-native-android-renderer-{version}");
        let mut paths = default_abis()
            .into_iter()
            .map(|abi| {
                format!(
                    "{root}/target/{}/release/libpam_native_engine.a",
                    abi.rust_target()
                )
            })
            .collect::<Vec<_>>();
        paths.push(format!("{root}/{PROTOCOL_SOURCE}"));
        let archive_marker = format!("{root}/{ENGINE_MARKER}");
        let listing = Command::new("tar")
            .args(["-tzf"])
            .arg(&archive)
            .output()
            .map_err(|error| format!("cannot inspect Native renderer archive: {error}"))?;
        if !listing.status.success() {
            return Err(format!(
                "Native renderer archive inspection failed: {}",
                listing.status
            ));
        }
        for line in String::from_utf8_lossy(&listing.stdout).lines() {
            if !safe_android_renderer_archive_path(Path::new(line), &root) {
                return Err(format!("unsafe Native renderer archive path: {line}"));
            }
            // Archives since 1.45.0 carry the engine marker they were built
            // with (version, protocol= and engine=); older ones do not.
            if line == archive_marker {
                paths.push(archive_marker.clone());
            }
        }
        let extracted = temporary.join("extracted");
        fs::create_dir(&extracted)
            .map_err(|error| format!("cannot create {}: {error}", extracted.display()))?;
        let status = Command::new("tar")
            .args(["-xzf"])
            .arg(&archive)
            .arg("-C")
            .arg(&extracted)
            .args(&paths)
            .status()
            .map_err(|error| format!("cannot extract Native renderer engines: {error}"))?;
        if !status.success() {
            return Err(format!(
                "Native renderer engine extraction failed: {status}"
            ));
        }
        let archive_protocol = fs::read(extracted.join(&root).join(PROTOCOL_SOURCE))
            .map(|source| protocol_fingerprint_of(&source))
            .map_err(|error| format!("Native renderer archive has no protocol source: {error}"))?;
        if let Some(local) = protocol_fingerprint(native_home)
            && local != archive_protocol
        {
            // These sources are not the release the archive was built from
            // (a branch or an unreleased commit on the same version): keep
            // the archive out; the engine is compiled from source instead.
            eprintln!(
                "Pam Native {version} release engine has protocol {archive_protocol}, these sources have {local}; building the engine from source."
            );
            return Ok(());
        }
        let archive_engine = fs::read_to_string(extracted.join(&root).join(ENGINE_MARKER))
            .ok()
            .and_then(|marker| recorded_engine_fingerprint(&marker));
        if let (Some(recorded), Some(local)) =
            (&archive_engine, engine_source_fingerprint(native_home))
            && *recorded != local
        {
            // Same protocol, different engine sources (an engine-only fix
            // after the release): compile the engine from these sources.
            eprintln!(
                "Pam Native {version} release engine was built from engine sources {recorded}, these sources are {local}; building the engine from source."
            );
            return Ok(());
        }
        for abi in default_abis() {
            let relative = PathBuf::from(format!(
                "target/{}/release/libpam_native_engine.a",
                abi.rust_target()
            ));
            let source = extracted.join(&root).join(&relative);
            let metadata = fs::symlink_metadata(&source)
                .map_err(|error| format!("cannot inspect {}: {error}", source.display()))?;
            if !metadata.file_type().is_file() || metadata.len() == 0 {
                return Err(format!(
                    "Native renderer engine is not a regular file: {}",
                    source.display()
                ));
            }
            let destination = native_home.join(&relative);
            fs::create_dir_all(destination.parent().expect("engine has a parent"))
                .map_err(|error| format!("cannot create engine directory: {error}"))?;
            let staged = destination.with_extension(format!("a.tmp-{}", std::process::id()));
            fs::copy(&source, &staged)
                .map_err(|error| format!("cannot stage {}: {error}", destination.display()))?;
            fs::rename(&staged, &destination)
                .map_err(|error| format!("cannot activate {}: {error}", destination.display()))?;
        }
        let mut marker = engine_marker(version, &archive_protocol);
        if let Some(engine) = archive_engine {
            marker.push_str(&format!("engine={engine}\n"));
        }
        write_atomic(&native_home.join(ENGINE_MARKER), marker.as_bytes())
    })();
    let cleanup = fs::remove_dir_all(&temporary);
    match (result, cleanup) {
        (Err(error), _) => Err(error),
        (Ok(()), Err(error)) => Err(format!(
            "Native renderer installed, but temporary files remain: {error}"
        )),
        (Ok(()), Ok(())) => Ok(()),
    }
}

fn safe_android_renderer_archive_path(path: &Path, root: &str) -> bool {
    path.starts_with(root)
        && path
            .components()
            .all(|component| matches!(component, Component::Normal(_)))
}

fn android_runtime_release_base(configured: Option<&str>) -> String {
    configured
        .unwrap_or("https://github.com/push-in/pam/releases/latest/download")
        .trim_end_matches('/')
        .to_owned()
}

fn download_release_asset(url: &str, destination: &Path, maximum_bytes: u64) -> Result<(), String> {
    let mut command = Command::new("curl");
    if url.starts_with("https://") {
        command.args([
            "--proto",
            "=https",
            "--tlsv1.2",
            "--fail",
            "--silent",
            "--show-error",
            "--location",
        ]);
    } else if std::env::var_os("PAM_RELEASE_BASE_URL").is_some() {
        command.args(["--fail", "--silent", "--show-error", "--location"]);
    } else {
        return Err("refusing a non-HTTPS Android runtime asset".to_owned());
    }
    let status = command
        .arg("--max-filesize")
        .arg(maximum_bytes.to_string())
        .arg("--output")
        .arg(destination)
        .arg(url)
        .status()
        .map_err(|error| format!("cannot download {url}: {error}"))?;
    status
        .success()
        .then_some(())
        .ok_or_else(|| format!("download of {url} failed with {status}"))
}

fn verify_release_checksum(archive: &Path, checksum: &Path, asset: &str) -> Result<(), String> {
    let metadata = fs::symlink_metadata(checksum)
        .map_err(|error| format!("cannot inspect {}: {error}", checksum.display()))?;
    if !metadata.file_type().is_file() || metadata.len() > MAX_CHECKSUM_BYTES {
        return Err("Android runtime checksum must be a bounded regular file".to_owned());
    }
    let expected_line = fs::read_to_string(checksum)
        .map_err(|error| format!("cannot read {}: {error}", checksum.display()))?;
    let mut fields = expected_line.split_whitespace();
    let expected = fields.next().unwrap_or_default();
    let expected_name = fields.next().unwrap_or_default().trim_start_matches('*');
    if expected.len() != 64
        || !expected.bytes().all(|byte| byte.is_ascii_hexdigit())
        || expected_name != asset
        || fields.next().is_some()
    {
        return Err("invalid Android runtime checksum manifest".to_owned());
    }
    let actual = bounded_file_sha256(
        archive,
        MAX_ANDROID_RUNTIME_ARCHIVE_BYTES,
        "Android runtime archive",
    )?;
    if actual.eq_ignore_ascii_case(expected) {
        Ok(())
    } else {
        Err(format!(
            "Android runtime checksum mismatch: expected {expected}, got {actual}"
        ))
    }
}

fn bounded_file_sha256(path: &Path, maximum_bytes: u64, label: &str) -> Result<String, String> {
    let metadata = fs::symlink_metadata(path)
        .map_err(|error| format!("cannot inspect {label} {}: {error}", path.display()))?;
    if !metadata.file_type().is_file() || metadata.len() > maximum_bytes {
        return Err(format!(
            "{label} must be a regular file no larger than {maximum_bytes} bytes"
        ));
    }
    let mut input =
        fs::File::open(path).map_err(|error| format!("cannot read {}: {error}", path.display()))?;
    let mut digest = Sha256::new();
    let mut buffer = [0_u8; 8192];
    loop {
        let read = input
            .read(&mut buffer)
            .map_err(|error| format!("cannot read {}: {error}", path.display()))?;
        if read == 0 {
            break;
        }
        digest.update(&buffer[..read]);
    }
    Ok(format!("{:x}", digest.finalize()))
}

fn safe_android_runtime_archive_path(path: &Path) -> bool {
    !path.as_os_str().is_empty()
        && !path.is_absolute()
        && path
            .components()
            .all(|component| matches!(component, Component::Normal(_)))
        && (path == Path::new("runtime")
            || path == Path::new("runtime/catalog.json")
            || path.starts_with("runtime/android")
            || path == Path::new("native")
            || path == Path::new("native/target")
            || path.starts_with("native/target"))
}

fn doctor(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    let native_home = native_home()?;
    let runtime = resolve_runtime(&project, &pam_home()?)?;
    let mut healthy = true;
    println!("Pam Native Android doctor\n");
    check("Native SDK", true, native_home.display().to_string());
    check(
        "Project",
        true,
        format!(
            "{} ({})",
            project.manifest.name, project.manifest.application_id
        ),
    );
    let debug_id = ensure_isolated_debug_application_id(&project);
    healthy &= debug_id.is_ok();
    check(
        "Debug application ID",
        debug_id.is_ok(),
        debug_id
            .map(|id| id.to_string())
            .unwrap_or_else(|error| error),
    );
    let java_version = tool_version("java", &["-version"]);
    let java_ready =
        command_exists("java") && java_major_version(&java_version).is_some_and(|v| v >= 17);
    healthy &= java_ready;
    check("Java 17+", java_ready, java_version);
    let engines_ready = default_abis()
        .into_iter()
        .all(|abi| engine_ready_at(&native_home, abi));
    if !engines_ready {
        healthy &= command_exists("cargo");
        check(
            "Rust",
            command_exists("cargo"),
            tool_version("rustc", &["--version"]),
        );
    }
    let sdk = android_sdk();
    healthy &= sdk.is_ok();
    check(
        "Android SDK",
        sdk.is_ok(),
        sdk.as_ref()
            .map(|path| path.display().to_string())
            .unwrap_or_else(|error| error.clone()),
    );
    let ndk_version = &runtime.release.ndk_version;
    let ndk = sdk
        .as_ref()
        .map(|path| path.join("ndk").join(ndk_version))
        .is_ok_and(|path| path.is_dir());
    healthy &= ndk;
    check("Android NDK", ndk, ndk_version.clone());
    let platform = sdk
        .as_ref()
        .map(|path| {
            path.join(format!(
                "platforms/android-{}",
                project.manifest.android.target_sdk
            ))
        })
        .is_ok_and(|path| path.is_dir());
    healthy &= platform;
    check(
        "Android platform",
        platform,
        format!("android-{}", project.manifest.android.target_sdk),
    );
    let cmake = sdk
        .as_ref()
        .map(|path| path.join("cmake/3.22.1"))
        .is_ok_and(|path| path.is_dir());
    healthy &= cmake;
    check("CMake", cmake, "3.22.1".to_owned());
    let adb = sdk
        .as_ref()
        .map(|path| path.join("platform-tools/adb"))
        .is_ok_and(|path| path.is_file());
    healthy &= adb;
    check("ADB", adb, "Android platform-tools".to_owned());
    for abi in default_abis() {
        let ready = runtime_ready_at(&runtime.root, abi);
        healthy &= ready;
        check(
            &format!(
                "PHP {} runtime ({})",
                runtime.release.php_version,
                abi.android()
            ),
            ready,
            runtime.root.join(abi.android()).display().to_string(),
        );
    }
    for abi in default_abis() {
        let engine = engine_ready_at(&native_home, abi);
        let available = if engine {
            true
        } else {
            installed_rust_targets()
                .unwrap_or_default()
                .contains(abi.rust_target())
        };
        healthy &= available;
        check(
            &format!("Native engine ({})", abi.android()),
            available,
            if engine {
                native_engine_path(&native_home, abi).display().to_string()
            } else if available {
                format!("Rust target {} installed", abi.rust_target())
            } else {
                format!("run: rustup target add {}", abi.rust_target())
            },
        );
    }
    if healthy {
        println!("\nPam Native is ready to build Android applications.");
        Ok(0)
    } else {
        Err("Pam Native doctor found blocking Android requirements".to_owned())
    }
}

fn parse_doctor_options(
    arguments: impl Iterator<Item = OsString>,
) -> Result<(PathBuf, bool), String> {
    let mut project = None;
    let mut fix = false;
    for argument in arguments {
        if argument == "--fix" {
            fix = true;
        } else if argument.to_string_lossy().starts_with('-') {
            return Err(format!(
                "unknown doctor option {}",
                argument.to_string_lossy()
            ));
        } else if project.replace(PathBuf::from(&argument)).is_some() {
            return Err("doctor accepts at most one project path".to_owned());
        }
    }
    Ok((project.unwrap_or_else(|| PathBuf::from(".")), fix))
}

fn sdkmanager(sdk: &Path) -> Option<PathBuf> {
    let executable = if cfg!(windows) {
        "sdkmanager.bat"
    } else {
        "sdkmanager"
    };
    let candidates = [
        sdk.join("cmdline-tools/latest/bin").join(executable),
        sdk.join("tools/bin").join(executable),
    ];
    if let Some(found) = candidates.into_iter().find(|path| path.is_file()) {
        return Some(found);
    }
    let versions = fs::read_dir(sdk.join("cmdline-tools")).ok()?;
    versions
        .filter_map(Result::ok)
        .map(|entry| entry.path().join("bin").join(executable))
        .filter(|path| path.is_file())
        .max()
}

fn required_android_packages(project: &Project, runtime: &ResolvedRuntime) -> Vec<String> {
    vec![
        "platform-tools".to_owned(),
        format!("platforms;android-{}", project.manifest.android.target_sdk),
        format!("ndk;{}", runtime.release.ndk_version),
        "cmake;3.22.1".to_owned(),
    ]
}

fn android_packages_ready(project: &Project, runtime: &ResolvedRuntime, sdk: &Path) -> bool {
    sdk.join("platform-tools/adb").is_file()
        && sdk
            .join(format!(
                "platforms/android-{}",
                project.manifest.android.target_sdk
            ))
            .is_dir()
        && sdk.join("ndk").join(&runtime.release.ndk_version).is_dir()
        && sdk.join("cmake/3.22.1").is_dir()
}

fn install_android_packages(
    project: &Project,
    runtime: &ResolvedRuntime,
    accept_licenses: bool,
) -> Result<(), String> {
    let sdk = android_sdk()?;
    if android_packages_ready(project, runtime, &sdk) {
        return Ok(());
    }
    let manager = sdkmanager(&sdk).ok_or_else(|| format!(
        "Android Command-line Tools are missing from {}. Open Android Studio > SDK Manager > SDK Tools, install `Android SDK Command-line Tools (latest)`, then run `pam doctor --fix`",
        sdk.display()
    ))?;
    if accept_licenses {
        println!("Accept the Android SDK licenses below to finish PAM setup.\n");
        let status = Command::new(&manager)
            .arg("--licenses")
            .env("ANDROID_SDK_ROOT", &sdk)
            .status()
            .map_err(|error| format!("cannot start {}: {error}", manager.display()))?;
        if !status.success() {
            return Err("Android SDK licenses were not accepted".to_owned());
        }
    }
    let packages = required_android_packages(project, runtime);
    println!("Installing the Android components required by PAM Native...");
    let status = Command::new(&manager)
        .args(&packages)
        .env("ANDROID_SDK_ROOT", &sdk)
        .status()
        .map_err(|error| format!("cannot start {}: {error}", manager.display()))?;
    if !status.success() {
        return Err("Android SDK setup is incomplete; run `pam doctor --fix` to accept licenses and install the required components".to_owned());
    }
    Ok(())
}

fn repair_android_environment(project_path: &Path) -> Result<(), String> {
    repair_android(project_path, &default_abis())?;
    let project = load_project(project_path)?;
    let runtime = resolve_runtime(&project, &pam_home()?)?;
    install_android_packages(&project, &runtime, true)
}

/// The PHP half of an Apple runtime slot (the engine resolves separately).
fn apple_php_ready(root: &Path) -> bool {
    root.join("PamPhp.xcframework/Info.plist").is_file() && root.join("runtime.json").is_file()
}

/// The iOS engine xcframework must be built from these sources: same SDK
/// version and protocol, recorded next to it like the Android engine marker.
/// Largest prebuilt engine archive accepted from a release.
const MAX_APPLE_ENGINE_ARCHIVE_BYTES: u64 = 256 * 1024 * 1024;

/// The directory holding the `PamNativeEngine.xcframework` built from these
/// pam-native sources: the PHP runtime slot when its engine matches (a local
/// rebuild stays the fallback), else a cache keyed by version, protocol and
/// engine fingerprint, filled once from the release asset
/// `pam-native-ios-engine-<version>-<protocol>-<engine>.zip` after its SHA-256
/// is verified. Projects on different pam-native versions never share, or
/// overwrite, one engine slot.
fn resolve_apple_engine(
    runtime_root: &Path,
    native_home: &Path,
    os: AppleOs,
) -> Result<PathBuf, String> {
    let local = ios_engine_matches(runtime_root, native_home);
    if local.is_ok() || os != AppleOs::Ios {
        return local.map(|()| runtime_root.to_path_buf());
    }
    let version = env!("CARGO_PKG_VERSION");
    let (Some(protocol), Some(engine)) = (
        protocol_fingerprint(native_home),
        engine_source_fingerprint(native_home),
    ) else {
        return local.map(|()| runtime_root.to_path_buf());
    };
    let key = format!("{version}-{protocol}-{engine}");
    let cache = apple_engine_cache_root()?.join("ios").join(&key);
    if ios_engine_matches(&cache, native_home).is_ok() {
        return Ok(cache);
    }
    let base = std::env::var("PAM_NATIVE_RELEASE_BASE_URL").unwrap_or_else(|_| {
        format!("https://github.com/push-in/pam-native/releases/download/v{version}")
    });
    match download_apple_engine(
        base.trim_end_matches('/'),
        &format!("pam-native-ios-engine-{key}.zip"),
        &cache,
    )
    .and_then(|()| ios_engine_matches(&cache, native_home))
    {
        Ok(()) => {
            println!("Using the prebuilt iOS engine {key} ({})", cache.display());
            Ok(cache)
        }
        Err(download) => Err(format!(
            "no prebuilt iOS engine for pam-native {version} could be used ({download}); {}",
            local.unwrap_err()
        )),
    }
}

/// Largest iOS PHP runtime archive accepted from a release.
const MAX_IOS_RUNTIME_ARCHIVE_BYTES: u64 = 512 * 1024 * 1024;

/// Where the verified iOS PHP runtime `runtime_id` comes from: PAM's
/// `runtime/ios-runtimes.json` pins its URL and SHA-256; without that file
/// (PAM before 2.2.22) the immutable `runtime-ios-<id>` release and the
/// `.sha256` published beside it.
fn ios_runtime_source(pam_home: &Path, runtime_id: &str) -> (String, Option<String>) {
    let pinned = fs::read_to_string(pam_home.join("runtime/ios-runtimes.json"))
        .ok()
        .and_then(|text| serde_json::from_str::<serde_json::Value>(&text).ok())
        .and_then(|manifest| manifest.get("runtimes")?.get(runtime_id).cloned())
        .and_then(|entry| {
            let url = entry.get("url")?.as_str()?.to_owned();
            let sha256 = entry.get("sha256")?.as_str()?.to_ascii_lowercase();
            (sha256.len() == 64 && sha256.bytes().all(|byte| byte.is_ascii_hexdigit()))
                .then_some((url, Some(sha256)))
        });
    pinned.unwrap_or_else(|| {
        let base = std::env::var("PAM_IOS_RUNTIME_BASE_URL").unwrap_or_else(|_| {
            format!("https://github.com/push-in/pam/releases/download/runtime-ios-{runtime_id}")
        });
        (
            format!(
                "{}/pam-ios-runtime-{runtime_id}.tar.gz",
                base.trim_end_matches('/')
            ),
            None,
        )
    })
}

/// The cached, verified iOS PHP runtime for `runtime`, downloaded on first use.
fn resolve_ios_php_runtime(runtime: &ResolvedRuntime) -> Result<PathBuf, String> {
    let cache = apple_engine_cache_root()?
        .join("ios-runtime")
        .join(&runtime.id);
    if apple_php_ready(&cache) {
        return Ok(cache);
    }
    let (url, pinned) = ios_runtime_source(&pam_home()?, &runtime.id);
    download_ios_php_runtime(&url, pinned.as_deref(), &runtime.id, &cache)?;
    println!(
        "Using the prebuilt iOS PHP runtime {} ({})",
        runtime.id,
        cache.display()
    );
    Ok(cache)
}

fn download_ios_php_runtime(
    url: &str,
    pinned_sha256: Option<&str>,
    runtime_id: &str,
    destination: &Path,
) -> Result<(), String> {
    let parent = destination
        .parent()
        .ok_or_else(|| format!("invalid runtime cache {}", destination.display()))?;
    fs::create_dir_all(parent)
        .map_err(|error| format!("cannot create {}: {error}", parent.display()))?;
    let temporary = parent.join(format!(
        ".download-{}-{}",
        std::process::id(),
        SystemTime::now()
            .duration_since(SystemTime::UNIX_EPOCH)
            .map_err(|error| error.to_string())?
            .as_nanos()
    ));
    fs::create_dir(&temporary)
        .map_err(|error| format!("cannot create {}: {error}", temporary.display()))?;
    let result = (|| {
        let asset = url
            .rsplit('/')
            .next()
            .unwrap_or("pam-ios-runtime.tar.gz")
            .to_owned();
        let archive = temporary.join(&asset);
        download_release_asset(url, &archive, MAX_IOS_RUNTIME_ARCHIVE_BYTES)?;
        let actual = bounded_file_sha256(
            &archive,
            MAX_IOS_RUNTIME_ARCHIVE_BYTES,
            "iOS runtime archive",
        )?;
        let expected = match pinned_sha256 {
            Some(sha256) => sha256.to_owned(),
            None => {
                let checksum = temporary.join(format!("{asset}.sha256"));
                download_release_asset(&format!("{url}.sha256"), &checksum, MAX_CHECKSUM_BYTES)?;
                fs::read_to_string(&checksum)
                    .map_err(|error| format!("cannot read {}: {error}", checksum.display()))?
                    .split_whitespace()
                    .next()
                    .unwrap_or_default()
                    .to_ascii_lowercase()
            }
        };
        if expected.len() != 64 || !actual.eq_ignore_ascii_case(&expected) {
            return Err(format!(
                "iOS runtime checksum mismatch for {asset}: expected {expected}, got {actual}"
            ));
        }
        let listing = Command::new("tar")
            .arg("-tzf")
            .arg(&archive)
            .output()
            .map_err(|error| format!("cannot inspect the iOS runtime archive: {error}"))?;
        if !listing.status.success() {
            return Err(format!(
                "cannot inspect the iOS runtime archive: {}",
                listing.status
            ));
        }
        for line in String::from_utf8_lossy(&listing.stdout).lines() {
            let path = Path::new(line.trim_start_matches("./"));
            let safe = (path.starts_with("PamPhp.xcframework")
                || path == Path::new("runtime.json"))
                && path
                    .components()
                    .all(|component| matches!(component, Component::Normal(_)));
            if !safe && !line.trim_start_matches("./").is_empty() {
                return Err(format!("unsafe iOS runtime archive path: {line}"));
            }
        }
        let unpacked = temporary.join("unpacked");
        fs::create_dir(&unpacked)
            .map_err(|error| format!("cannot create {}: {error}", unpacked.display()))?;
        let status = Command::new("tar")
            .arg("-xzf")
            .arg(&archive)
            .arg("-C")
            .arg(&unpacked)
            .status()
            .map_err(|error| format!("cannot unpack the iOS runtime: {error}"))?;
        if !status.success() {
            return Err(format!("cannot unpack the iOS runtime: {status}"));
        }
        let manifest: serde_json::Value = serde_json::from_str(
            &fs::read_to_string(unpacked.join("runtime.json"))
                .map_err(|error| format!("the iOS runtime has no runtime.json: {error}"))?,
        )
        .map_err(|error| format!("invalid iOS runtime.json: {error}"))?;
        if manifest.get("runtimeId").and_then(|value| value.as_str()) != Some(runtime_id) {
            return Err(format!("the iOS runtime archive is not {runtime_id}"));
        }
        if !apple_php_ready(&unpacked) {
            return Err("the iOS runtime archive has no PamPhp.xcframework".to_owned());
        }
        if destination.exists() {
            fs::remove_dir_all(destination)
                .map_err(|error| format!("cannot replace {}: {error}", destination.display()))?;
        }
        fs::rename(&unpacked, destination).map_err(|error| {
            format!(
                "cannot store the iOS runtime in {}: {error}",
                destination.display()
            )
        })
    })();
    let _ = fs::remove_dir_all(&temporary);
    result
}

fn apple_engine_cache_root() -> Result<PathBuf, String> {
    if let Some(configured) =
        std::env::var_os("PAM_NATIVE_ENGINE_CACHE").filter(|path| !path.is_empty())
    {
        return Ok(PathBuf::from(configured));
    }
    if let Some(cache) = std::env::var_os("XDG_CACHE_HOME")
        .filter(|path| !path.is_empty())
        .map(PathBuf::from)
        .filter(|cache| cache.is_absolute())
    {
        return Ok(cache.join("pam-native/engines"));
    }
    let home = std::env::var_os("HOME")
        .filter(|path| !path.is_empty())
        .map(PathBuf::from)
        .ok_or_else(|| "HOME is not set; set PAM_NATIVE_ENGINE_CACHE".to_owned())?;
    Ok(if cfg!(target_os = "macos") {
        home.join("Library/Caches/pam-native/engines")
    } else {
        home.join(".cache/pam-native/engines")
    })
}

/// Downloads, verifies and unpacks a prebuilt engine into [destination]
/// (`<destination>/PamNativeEngine.xcframework`), atomically.
fn download_apple_engine(base: &str, asset: &str, destination: &Path) -> Result<(), String> {
    let parent = destination
        .parent()
        .ok_or_else(|| format!("invalid engine cache {}", destination.display()))?;
    fs::create_dir_all(parent)
        .map_err(|error| format!("cannot create {}: {error}", parent.display()))?;
    let temporary = parent.join(format!(
        ".download-{}-{}",
        std::process::id(),
        SystemTime::now()
            .duration_since(SystemTime::UNIX_EPOCH)
            .map_err(|error| error.to_string())?
            .as_nanos()
    ));
    fs::create_dir(&temporary)
        .map_err(|error| format!("cannot create {}: {error}", temporary.display()))?;
    let result = (|| {
        let archive = temporary.join(asset);
        let checksum = temporary.join(format!("{asset}.sha256"));
        download_release_asset(
            &format!("{base}/{asset}"),
            &archive,
            MAX_APPLE_ENGINE_ARCHIVE_BYTES,
        )?;
        download_release_asset(
            &format!("{base}/{asset}.sha256"),
            &checksum,
            MAX_CHECKSUM_BYTES,
        )?;
        verify_release_checksum(&archive, &checksum, asset)?;
        let listing = Command::new("unzip")
            .args(["-Z1"])
            .arg(&archive)
            .output()
            .map_err(|error| format!("cannot inspect the iOS engine archive: {error}"))?;
        if !listing.status.success() {
            return Err(format!(
                "cannot inspect the iOS engine archive: {}",
                listing.status
            ));
        }
        for line in String::from_utf8_lossy(&listing.stdout).lines() {
            let path = Path::new(line);
            let safe = path.starts_with("PamNativeEngine.xcframework")
                && path
                    .components()
                    .all(|component| matches!(component, Component::Normal(_)));
            if !safe {
                return Err(format!("unsafe iOS engine archive path: {line}"));
            }
        }
        let unpacked = temporary.join("unpacked");
        let status = Command::new("unzip")
            .args(["-q"])
            .arg(&archive)
            .arg("-d")
            .arg(&unpacked)
            .status()
            .map_err(|error| format!("cannot unpack the iOS engine: {error}"))?;
        if !status.success() {
            return Err(format!("cannot unpack the iOS engine: {status}"));
        }
        if destination.exists() {
            fs::remove_dir_all(destination)
                .map_err(|error| format!("cannot replace {}: {error}", destination.display()))?;
        }
        fs::rename(&unpacked, destination).map_err(|error| {
            format!(
                "cannot store the iOS engine in {}: {error}",
                destination.display()
            )
        })
    })();
    let _ = fs::remove_dir_all(&temporary);
    result
}

fn ios_engine_matches(ios_root: &Path, native_home: &Path) -> Result<(), String> {
    let marker_path = ios_root.join("PamNativeEngine.xcframework/pam-native-engine-version");
    let marker = fs::read_to_string(&marker_path).unwrap_or_default();
    if engine_marker_matches(&marker, native_home, true) && !marker.trim().is_empty() {
        return Ok(());
    }
    let protocol = protocol_fingerprint(native_home).unwrap_or_else(|| "unknown".to_owned());
    Err(format!(
        "the iOS Pam Native engine at {} was not built from these sources (expected SDK {} with protocol {protocol} and engine sources {}, found {}); rebuild PamNativeEngine.xcframework from {} (cargo build --release -p pam-native-engine for aarch64-apple-ios, aarch64-apple-ios-sim and x86_64-apple-ios) and record it with: printf '{}' > {}",
        ios_root.join("PamNativeEngine.xcframework").display(),
        env!("CARGO_PKG_VERSION"),
        engine_source_fingerprint(native_home).unwrap_or_else(|| "unknown".to_owned()),
        if marker.trim().is_empty() {
            "no marker".to_owned()
        } else {
            marker.split_whitespace().collect::<Vec<_>>().join(" ")
        },
        native_home.display(),
        engine_marker_for(native_home, env!("CARGO_PKG_VERSION"), &protocol).replace('\n', "\\n"),
        marker_path.display(),
    ))
}

fn doctor_ios(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    let runtime = resolve_runtime(&project, &pam_home()?)?;
    let mut healthy = cfg!(target_os = "macos");
    println!("Pam Native iOS doctor\n");
    check(
        "macOS host",
        cfg!(target_os = "macos"),
        std::env::consts::OS.to_owned(),
    );
    // `xcodebuild` uses the historical single-dash spelling for this flag.
    // The generic command probe calls `--version`, which makes a healthy
    // Xcode installation look unavailable on macOS runners and developer Macs.
    let xcode = Command::new("xcodebuild")
        .arg("-version")
        .stdout(Stdio::null())
        .stderr(Stdio::null())
        .status()
        .is_ok_and(|status| status.success());
    healthy &= xcode;
    check("Xcode", xcode, tool_version("xcodebuild", &["-version"]));
    let simctl = Command::new("xcrun")
        .args(["--find", "simctl"])
        .stdout(Stdio::null())
        .stderr(Stdio::null())
        .status()
        .is_ok_and(|status| status.success());
    healthy &= simctl;
    check(
        "Xcode command line tools",
        simctl,
        tool_version("xcrun", &["--find", "simctl"]),
    );
    // An empty slot is fine: ios:prepare downloads the verified runtime.
    let cached = apple_engine_cache_root()
        .map(|root| root.join("ios-runtime").join(&runtime.id))
        .ok()
        .filter(|cache| apple_php_ready(cache));
    let runtime_detail = if apple_php_ready(&runtime.ios_root) {
        runtime.ios_root.display().to_string()
    } else if let Some(cache) = &cached {
        cache.display().to_string()
    } else {
        format!(
            "downloaded on the first ios:prepare ({})",
            ios_runtime_source(&pam_home().unwrap_or_default(), &runtime.id).0
        )
    };
    check(
        &format!("PHP {} iOS runtime", runtime.release.php_version),
        true,
        runtime_detail,
    );
    let targets = installed_rust_targets().unwrap_or_default();
    for target in [
        "aarch64-apple-ios",
        "aarch64-apple-ios-sim",
        "x86_64-apple-ios",
    ] {
        let available = targets.contains(target);
        healthy &= available;
        check(
            &format!("Rust target ({target})"),
            available,
            if available {
                "installed".to_owned()
            } else {
                format!("run: rustup target add {target}")
            },
        );
    }
    if healthy {
        println!("\nPam Native is ready to build iOS applications.");
        Ok(0)
    } else {
        Err("Pam Native doctor found blocking iOS requirements".to_owned())
    }
}

fn prepare_ios(project: &Project) -> Result<PathBuf, String> {
    prepare_apple(project, AppleOs::Ios)
}

fn prepare_apple(project: &Project, os: AppleOs) -> Result<PathBuf, String> {
    let native_home = native_home()?;
    let runtime = resolve_runtime(project, &pam_home()?)?;
    let slot = os.runtime_root(&runtime).to_path_buf();
    let runtime_root = if apple_php_ready(&slot) {
        slot
    } else if os == AppleOs::Ios {
        // PAM releases ship an empty iOS slot: the verified PHP XCFramework
        // is a separate immutable asset, downloaded once and cached.
        resolve_ios_php_runtime(&runtime).map_err(|download| {
            format!(
                "verified PHP {} iOS runtime is missing ({download}). It downloads from the \
                 `runtime-ios-{}` PAM release; to build it locally instead (opt-in, about an \
                 hour), run `runtime-builder/ios/build.sh --php {} all` in a PAM checkout and \
                 point PAM_HOME at it (expected {})",
                runtime.release.php_version,
                runtime.id,
                project.manifest.runtime.php,
                slot.display()
            )
        })?
    } else {
        return Err(format!(
            "verified PHP {} {} runtime is missing; build it on macOS with `runtime-builder/ios/build.sh --php {} tvos` (expected {})",
            runtime.release.php_version,
            os.name(),
            project.manifest.runtime.php,
            slot.display()
        ));
    };
    let engine_root = resolve_apple_engine(&runtime_root, &native_home, os)?;
    write_runtime_lock(project, &runtime)?;
    write_plugin_lock(project)?;
    write_ios_plugin_plan(project)?;

    let source = native_home.join("ios-host");
    let workspace = project
        .root
        .join(".pam-native")
        .join(os.directory())
        .join("App");
    fs::create_dir_all(&workspace)
        .map_err(|error| format!("cannot create {}: {error}", workspace.display()))?;
    prune_tree(&source, &workspace, &["build", "DerivedData"])?;
    copy_tree(&source, &workspace, &["build", "DerivedData"])?;

    let sdk = workspace.join("PamNativeSDK/ios");
    fs::create_dir_all(&sdk)
        .map_err(|error| format!("cannot create {}: {error}", sdk.display()))?;
    copy_tree(&native_home.join("ios"), &sdk, &[".build", ".swiftpm"])?;

    let bridge = workspace.join("Bridge");
    fs::create_dir_all(bridge.join("include"))
        .map_err(|error| format!("cannot create iOS bridge directory: {error}"))?;
    fs::copy(
        native_home.join("ios/Sources/PamNative/Bridge/pam_native_ios_bridge.cpp"),
        bridge.join("pam_native_ios_bridge.cpp"),
    )
    .map_err(|error| format!("cannot stage iOS bridge: {error}"))?;
    fs::copy(
        native_home.join("ios/include/pam_native_ios_bridge.h"),
        bridge.join("include/pam_native_ios_bridge.h"),
    )
    .map_err(|error| format!("cannot stage iOS bridge header: {error}"))?;
    // The native tree encoder is shared with Android; the iOS bridge
    // compiles it into the same translation unit.
    for file in ["pam_tree_encoder.cpp", "pam_tree_encoder.h"] {
        fs::copy(
            native_home.join("android/app/src/main/cpp").join(file),
            bridge.join(file),
        )
        .map_err(|error| format!("cannot stage iOS native tree encoder: {error}"))?;
    }

    let runtime_destination = workspace.join("Runtime");
    fs::create_dir_all(&runtime_destination)
        .map_err(|error| format!("cannot create iOS runtime directory: {error}"))?;
    for (framework, source) in [
        ("PamPhp.xcframework", &runtime_root),
        ("PamNativeEngine.xcframework", &engine_root),
    ] {
        let destination = runtime_destination.join(framework);
        if destination.exists() {
            fs::remove_dir_all(&destination)
                .map_err(|error| format!("cannot replace {}: {error}", destination.display()))?;
        }
        copy_tree(&source.join(framework), &destination, &[])?;
    }

    write_ios_plugin_package(project, &workspace.join("PamNativeSDK"))?;
    let generated_plugins = project.root.join(".pam-native/ios/PamNativePlugins");
    let host_plugins = workspace.join("PamNativePlugins");
    if host_plugins.exists() {
        fs::remove_dir_all(&host_plugins)
            .map_err(|error| format!("cannot replace {}: {error}", host_plugins.display()))?;
    }
    copy_tree(&generated_plugins, &host_plugins, &[".build", ".swiftpm"])?;
    stage_project_at(project, &runtime_destination.join("PamBundle"), true)?;

    let has_app_entitlements = merge_ios_app_metadata(project, &workspace)?;
    integrate_ios_extensions(project, &workspace)?;
    let app_icon = if crate::app_icon::sync_ios_icon(
        project.manifest.ios.icon.as_deref(),
        &project.root,
        &workspace.join("App/PamLaunch.xcassets"),
        write_atomic,
    )? {
        "ASSETCATALOG_COMPILER_APPICON_NAME = AppIcon; "
    } else {
        ""
    };

    let team = std::env::var("PAM_IOS_DEVELOPMENT_TEAM").unwrap_or_default();
    let code_sign_entitlements = if has_app_entitlements {
        "CODE_SIGN_ENTITLEMENTS = App/PamNativeApp.entitlements; "
    } else {
        ""
    };
    if os == AppleOs::Tvos {
        adapt_host_for_tvos(&workspace)?;
    }
    let product_name = project.manifest.ios_product_name();
    replace_ios_placeholders(
        &workspace.join("PamNativeApp.xcodeproj/project.pbxproj"),
        &[
            (
                "__PAM_APPLICATION_ID__",
                project.manifest.ios_application_id(),
            ),
            ("__PAM_APPLICATION_NAME__", product_name.as_str()),
            (
                "__PAM_VERSION_CODE__",
                &project.manifest.version_code.to_string(),
            ),
            (
                "__PAM_VERSION_NAME__",
                project.manifest.version_name.as_str(),
            ),
            (
                "__PAM_IOS_MINIMUM__",
                project.manifest.ios.minimum_version.as_str(),
            ),
            ("__PAM_DEVELOPMENT_TEAM__", team.as_str()),
            ("__PAM_CODE_SIGN_ENTITLEMENTS__", code_sign_entitlements),
            ("__PAM_APP_ICON__", app_icon),
        ],
    )?;
    {
        let path = workspace.join("PamNativeApp.xcodeproj/project.pbxproj");
        let pbx = fs::read_to_string(&path)
            .map_err(|error| format!("cannot read {}: {error}", path.display()))?;
        let patched = apply_ios_project_regions(&pbx, &project.manifest.ios)?;
        if patched != pbx {
            write_atomic(&path, patched.as_bytes())?;
        }
    }
    replace_ios_placeholders(
        &workspace.join("App/PamAppDelegate.swift"),
        &[
            ("__PAM_ENTRY_BASENAME__", "index"),
            ("__PAM_ENTRY_EXTENSION__", "php"),
            (
                "__PAM_DIAGNOSTICS_SCHEME__",
                &ios_diagnostics_scheme(project.manifest.ios_application_id()),
            ),
        ],
    )?;
    replace_ios_placeholders(
        &workspace.join("App/Info.plist"),
        &[(
            "__PAM_DIAGNOSTICS_SCHEME__",
            &ios_diagnostics_scheme(project.manifest.ios_application_id()),
        )],
    )?;
    Ok(workspace)
}

/// Turns the staged iOS host into a tvOS one: tvOS SDK and device family,
/// the tvOS runtime slices on the header paths, and no iPhone-only
/// Info.plist keys.
fn adapt_host_for_tvos(workspace: &Path) -> Result<(), String> {
    let path = workspace.join("PamNativeApp.xcodeproj/project.pbxproj");
    let mut pbx = fs::read_to_string(&path)
        .map_err(|error| format!("cannot read {}: {error}", path.display()))?;
    pbx = pbx
        .replace("SDKROOT = iphoneos;", "SDKROOT = appletvos;")
        .replace(
            "IPHONEOS_DEPLOYMENT_TARGET = __PAM_IOS_MINIMUM__;",
            &format!("TVOS_DEPLOYMENT_TARGET = {TVOS_MINIMUM};"),
        )
        .replace(
            "TARGETED_DEVICE_FAMILY = \"1,2\";",
            "TARGETED_DEVICE_FAMILY = 3;",
        )
        .replace("[sdk=iphoneos*]", "[sdk=appletvos*]")
        .replace("[sdk=iphonesimulator*]", "[sdk=appletvsimulator*]");
    for framework in ["PamPhp.xcframework", "PamNativeEngine.xcframework"] {
        let (device, simulator) = tvos_slices(&workspace.join("Runtime").join(framework))?;
        pbx = pbx
            .replace(
                &format!("{framework}/ios-arm64/"),
                &format!("{framework}/{device}/"),
            )
            .replace(
                &format!("{framework}/ios-arm64_x86_64-simulator/"),
                &format!("{framework}/{simulator}/"),
            );
    }
    write_atomic(&path, pbx.as_bytes())?;

    let info_path = workspace.join("App/Info.plist");
    let mut info = read_apple_plist(&info_path)?;
    if let Some(object) = info.as_object_mut() {
        for key in [
            "LSRequiresIPhoneOS",
            "UIRequiredDeviceCapabilities",
            "UISupportedInterfaceOrientations",
            "UISupportedInterfaceOrientations~ipad",
            "UIRequiresFullScreen",
            "UIViewControllerBasedStatusBarAppearance",
            "UILaunchScreen",
        ] {
            object.remove(key);
        }
    }
    write_apple_plist(&info_path, &info)
}

/// The device and simulator slice directories of a tvOS xcframework (the
/// simulator one stands in for the device when only the simulator was built).
fn tvos_slices(framework: &Path) -> Result<(String, String), String> {
    let mut device = None;
    let mut simulator = None;
    let entries = fs::read_dir(framework)
        .map_err(|error| format!("cannot read {}: {error}", framework.display()))?;
    for entry in entries.flatten() {
        let name = entry.file_name().to_string_lossy().into_owned();
        if !name.starts_with("tvos-") || !entry.path().is_dir() {
            continue;
        }
        if name.ends_with("-simulator") {
            simulator = Some(name);
        } else {
            device = Some(name);
        }
    }
    let simulator = simulator
        .or_else(|| device.clone())
        .ok_or_else(|| format!("{} has no tvOS slice", framework.display()))?;
    Ok((device.unwrap_or_else(|| simulator.clone()), simulator))
}

fn merge_ios_app_metadata(project: &Project, workspace: &Path) -> Result<bool, String> {
    let application_id = project.manifest.ios_application_id();
    let info_path = workspace.join("App/Info.plist");
    let mut info = read_apple_plist(&info_path)?;
    let mut entitlements = serde_json::json!({});
    let mut has_entitlements = false;

    for plugin in &project.plugins {
        let ios = &plugin.manifest.ios;
        if let Some(path) = &ios.info_plist {
            let path = canonical_plugin_path(plugin, path)?;
            let value = replace_plist_application_id(read_apple_plist(&path)?, application_id);
            merge_plist_value(
                &mut info,
                value,
                &format!("plugin {} Info.plist", plugin.package),
            )?;
        }
        for (key, value) in &ios.usage_descriptions {
            // The app owns the wording of any privacy string it declares;
            // plugin defaults only fill keys the app left out.
            if project.manifest.ios.usage_descriptions.contains_key(key) {
                continue;
            }
            let object = info.as_object_mut().ok_or_else(|| {
                format!(
                    "{} must contain a top-level dictionary",
                    info_path.display()
                )
            })?;
            match object.get(key) {
                Some(existing) if existing != value => {
                    return Err(format!(
                        "plugin {} conflicts with the existing iOS value for {key}",
                        plugin.package
                    ));
                }
                Some(_) => {}
                None => {
                    object.insert(key.clone(), serde_json::Value::String(value.clone()));
                }
            }
        }
        if let Some(path) = &ios.entitlements {
            let path = canonical_plugin_path(plugin, path)?;
            let value = replace_plist_application_id(read_apple_plist(&path)?, application_id);
            merge_plist_value(
                &mut entitlements,
                value,
                &format!("plugin {} entitlements", plugin.package),
            )?;
            has_entitlements = true;
        }
    }

    has_entitlements |= merge_ios_links(&project.manifest.ios, &mut info, &mut entitlements)?;
    merge_ios_open_schemes(&project.manifest.linking, &mut info)?;
    merge_ios_app_info(&project.manifest.ios, &mut info)?;
    merge_ios_app_names(&project.manifest.name, &mut info)?;
    let firebase = ios_firebase_config(&project.root);
    has_entitlements |= apply_ios_push_entitlement(&mut entitlements, firebase.is_some());
    if let Some(config) = &firebase {
        warn_ios_firebase_bundle(config, application_id);
        if let Some(object) = info.as_object_mut() {
            // PamAppDelegate owns notifications; Firebase gets the APNs token
            // through PamFirebaseMessaging instead of swizzling the delegate.
            object.insert(
                "FirebaseAppDelegateProxyEnabled".to_owned(),
                serde_json::Value::Bool(false),
            );
        }
    }
    merge_ios_appearance(project, &mut info, &info_path)?;
    write_ios_launch_assets(project, workspace, &mut info, &info_path)?;
    if let Some(object) = info.as_object_mut() {
        object.insert(
            "PamDevErrorOverlay".to_owned(),
            serde_json::Value::from(project.manifest.dev_error_overlay.resource_value()),
        );
    }
    write_apple_plist(&info_path, &info)?;
    if has_entitlements {
        write_apple_plist(
            &workspace.join("App/PamNativeApp.entitlements"),
            &entitlements,
        )?;
    }
    Ok(has_entitlements)
}

/// Build setting the host defines per configuration: `development` for Debug,
/// `production` for Release (archives, TestFlight, App Store).
const IOS_APS_ENVIRONMENT: &str = "$(PAM_APS_ENVIRONMENT)";

/// Remote notifications need `aps-environment` on the app itself, matching
/// the signing configuration. Firebase Messaging turns it on; a plugin value
/// (e.g. a fixed `development`) is replaced so Release always signs for the
/// production APNs gateway.
fn apply_ios_push_entitlement(entitlements: &mut serde_json::Value, firebase: bool) -> bool {
    let Some(object) = entitlements.as_object_mut() else {
        return false;
    };
    if !firebase && !object.contains_key("aps-environment") {
        return false;
    }
    object.insert(
        "aps-environment".to_owned(),
        serde_json::Value::String(IOS_APS_ENVIRONMENT.to_owned()),
    );
    true
}

/// FCM only reaches the app registered for the plist's bundle identifier.
fn warn_ios_firebase_bundle(config: &Path, application_id: &str) {
    let bundle = read_apple_plist(config).ok().and_then(|value| {
        value
            .get("BUNDLE_ID")
            .and_then(serde_json::Value::as_str)
            .map(str::to_owned)
    });
    if let Some(bundle) = bundle.filter(|bundle| bundle != application_id) {
        eprintln!(
            "warning: {} is for {bundle}, but applicationId is {application_id}; FCM pushes will not reach this app until Firebase has an iOS app for {application_id}",
            config.display()
        );
    }
}

/// Exposes the configured appearance to the iOS host, which applies the
/// persisted preference through `overrideUserInterfaceStyle` before the first
/// PHP frame and paints the window with the configured background.
fn merge_ios_appearance(
    project: &Project,
    info: &mut serde_json::Value,
    info_path: &Path,
) -> Result<(), String> {
    let appearance = &project.manifest.appearance;
    let object = info.as_object_mut().ok_or_else(|| {
        format!(
            "{} must contain a top-level dictionary",
            info_path.display()
        )
    })?;
    object.insert(
        "PamAppearanceDefaultMode".to_owned(),
        serde_json::Value::from(appearance.default_mode.value()),
    );
    object.insert(
        "PamFirstFrameWaitsForPHP".to_owned(),
        serde_json::Value::Bool(appearance.first_frame.waits_for_php()),
    );
    object.insert(
        "PamAppearanceLightBackground".to_owned(),
        serde_json::Value::String(crate::appearance::hex(
            appearance.light_palette()?.background,
        )),
    );
    object.insert(
        "PamAppearanceDarkBackground".to_owned(),
        serde_json::Value::String(crate::appearance::hex(
            appearance.dark_palette()?.background,
        )),
    );
    Ok(())
}

/// `appearance.splash` on iOS: the launch screen (`UILaunchScreen`) paints the
/// light/dark `splashBackground` and the PNG logo from `App/PamLaunch.xcassets`;
/// the host keeps the same logo on screen until the first PHP frame.
fn write_ios_launch_assets(
    project: &Project,
    workspace: &Path,
    info: &mut serde_json::Value,
    info_path: &Path,
) -> Result<(), String> {
    let appearance = &project.manifest.appearance;
    let catalog = workspace.join("App/PamLaunch.xcassets");
    let color_set = catalog.join("PamSplashBackground.colorset");
    fs::create_dir_all(&color_set)
        .map_err(|error| format!("Cannot create {}: {error}", color_set.display()))?;
    write_atomic(
        &catalog.join("Contents.json"),
        b"{\n  \"info\" : {\n    \"author\" : \"xcode\",\n    \"version\" : 1\n  }\n}\n",
    )?;
    write_atomic(
        &color_set.join("Contents.json"),
        ios_color_set(
            appearance.light_palette()?.splash_background,
            appearance.dark_palette()?.splash_background,
        )
        .as_bytes(),
    )?;
    let image_set = catalog.join("PamSplashLogo.imageset");
    if image_set.exists() {
        fs::remove_dir_all(&image_set)
            .map_err(|error| format!("Cannot remove {}: {error}", image_set.display()))?;
    }
    let splash = &appearance.splash;
    let mut launch = serde_json::Map::new();
    launch.insert(
        "UIColorName".to_owned(),
        serde_json::Value::String("PamSplashBackground".to_owned()),
    );
    let png_logo = splash
        .logo
        .as_deref()
        .filter(|path| crate::appearance::splash_extension(path) == Some("png"));
    if let Some(logo) = png_logo {
        fs::create_dir_all(&image_set)
            .map_err(|error| format!("Cannot create {}: {error}", image_set.display()))?;
        let mut images = Vec::new();
        for (source, dark) in [(Some(logo), false), (splash.dark_logo.as_deref(), true)] {
            let Some(source) = source else { continue };
            let bytes = fs::read(project.root.join(source))
                .map_err(|error| format!("Cannot read appearance.splash logo {source}: {error}"))?;
            let scale = ios_splash_scale(&bytes, splash.size);
            let name = format!("logo{}@{scale}x.png", if dark { "-dark" } else { "" });
            write_atomic(&image_set.join(&name), &bytes)?;
            images.push(ios_image_entry(&name, scale, dark));
        }
        write_atomic(
            &image_set.join("Contents.json"),
            format!(
                "{{\n  \"images\" : [\n{}\n  ],\n  \"info\" : {{\n    \"author\" : \"xcode\",\n    \"version\" : 1\n  }}\n}}\n",
                images.join(",\n")
            )
            .as_bytes(),
        )?;
        launch.insert(
            "UIImageName".to_owned(),
            serde_json::Value::String("PamSplashLogo".to_owned()),
        );
        launch.insert(
            "UIImageRespectsSafeAreaInsets".to_owned(),
            serde_json::Value::Bool(true),
        );
    } else if splash.logo.is_some() {
        eprintln!(
            "PAM Native: appearance.splash WebP logos are Android-only; the iOS launch screen shows the splash background."
        );
    }
    let object = info.as_object_mut().ok_or_else(|| {
        format!(
            "{} must contain a top-level dictionary",
            info_path.display()
        )
    })?;
    object.insert(
        "UILaunchScreen".to_owned(),
        serde_json::Value::Object(launch),
    );
    if png_logo.is_some() {
        object.insert(
            "PamSplashLogoSize".to_owned(),
            serde_json::Value::from(splash.size),
        );
    } else {
        object.remove("PamSplashLogoSize");
    }
    Ok(())
}

/// Asset-catalog colour set with a dark appearance variant.
fn ios_color_set(light: u32, dark: u32) -> String {
    let entry = |rgb: u32, dark: bool| {
        format!(
            "    {{\n{}      \"color\" : {{\n        \"color-space\" : \"srgb\",\n        \"components\" : {{\n          \"alpha\" : \"1.000\",\n          \"blue\" : \"0x{:02X}\",\n          \"green\" : \"0x{:02X}\",\n          \"red\" : \"0x{:02X}\"\n        }}\n      }},\n      \"idiom\" : \"universal\"\n    }}",
            if dark {
                "      \"appearances\" : [\n        {\n          \"appearance\" : \"luminosity\",\n          \"value\" : \"dark\"\n        }\n      ],\n"
            } else {
                ""
            },
            rgb & 0xFF,
            (rgb >> 8) & 0xFF,
            (rgb >> 16) & 0xFF,
        )
    };
    format!(
        "{{\n  \"colors\" : [\n{},\n{}\n  ],\n  \"info\" : {{\n    \"author\" : \"xcode\",\n    \"version\" : 1\n  }}\n}}\n",
        entry(light, false),
        entry(dark, true)
    )
}

fn ios_image_entry(name: &str, scale: u32, dark: bool) -> String {
    format!(
        "    {{\n{}      \"filename\" : \"{name}\",\n      \"idiom\" : \"universal\",\n      \"scale\" : \"{scale}x\"\n    }}",
        if dark {
            "      \"appearances\" : [\n        {\n          \"appearance\" : \"luminosity\",\n          \"value\" : \"dark\"\n        }\n      ],\n"
        } else {
            ""
        }
    )
}

/// Asset scale (1x–3x) whose point width is closest to the `size` logo box:
/// the launch screen shows images at their natural point size.
fn ios_splash_scale(png: &[u8], size: u32) -> u32 {
    let width = if png.len() >= 24 && png.starts_with(b"\x89PNG\r\n\x1a\n") {
        u32::from_be_bytes([png[16], png[17], png[18], png[19]])
    } else {
        0
    };
    if width == 0 || size == 0 {
        return 3;
    }
    ((f64::from(width) / f64::from(size)).round() as u32).clamp(1, 3)
}

const IOS_ROOT_GROUP_CHILDREN: &str = "children = (400000000000000000000002, 400000000000000000000003, 400000000000000000000004, 400000000000000000000006, 400000000000000000000005);";
const IOS_PRODUCT_GROUP_CHILDREN: &str =
    "children = (200000000000000000000006, 200000000000000000000012); name = Products;";
const IOS_PROJECT_TARGETS: &str = "targets = (500000000000000000000001, 500000000000000000000003);";

fn integrate_ios_extensions(project: &Project, workspace: &Path) -> Result<(), String> {
    let extensions = project
        .plugins
        .iter()
        .flat_map(|plugin| {
            plugin
                .manifest
                .ios
                .extensions
                .iter()
                .map(move |extension| (plugin, extension))
        })
        .collect::<Vec<_>>();
    if extensions.is_empty() {
        return Ok(());
    }

    let mut build_files = String::new();
    let mut file_references = String::new();
    let mut framework_phases = String::new();
    let mut groups = String::new();
    let mut native_targets = String::new();
    let mut resource_phases = String::new();
    let mut source_phases = String::new();
    let mut target_proxies = String::new();
    let mut target_dependencies = String::new();
    let mut configurations = String::new();
    let mut configuration_lists = String::new();
    let mut foundation_embed_files = Vec::new();
    let mut extensionkit_embed_files = Vec::new();
    let mut product_references = Vec::new();
    let mut extension_groups = Vec::new();
    let mut extension_targets = Vec::new();
    let mut app_dependencies = Vec::new();

    for (plugin, extension) in extensions {
        let name = &extension.name;
        let extension_root = workspace.join("Extensions").join(name);
        let sources_root = extension_root.join("Sources");
        let resources_root = extension_root.join("Resources");
        fs::create_dir_all(&sources_root)
            .map_err(|error| format!("cannot create iOS extension {name}: {error}"))?;
        for source in &extension.source_dirs {
            copy_ios_extension_sources(&canonical_plugin_path(plugin, source)?, &sources_root)?;
        }
        for resources in &extension.resource_dirs {
            fs::create_dir_all(&resources_root)
                .map_err(|error| format!("cannot create iOS extension resources: {error}"))?;
            copy_tree(
                &canonical_plugin_path(plugin, resources)?,
                &resources_root,
                &[],
            )?;
        }

        let info_path = extension_root.join("Info.plist");
        let mut info = ios_extension_base_plist(project, extension);
        if let Some(path) = &extension.info_plist {
            let value = replace_plist_application_id(
                read_apple_plist(&canonical_plugin_path(plugin, path)?)?,
                project.manifest.ios_application_id(),
            );
            merge_plist_value(
                &mut info,
                value,
                &format!("plugin {} extension {name} Info.plist", plugin.package),
            )?;
        }
        if extension.kind == IosExtensionKind::Share
            && let Some(types) = plugin_share_types(&project.manifest, plugin)?
        {
            set_ios_share_activation_rule(&mut info, &types)?;
        }
        normalize_ios_extension_plist(&mut info, extension.kind)?;
        write_apple_plist(&info_path, &info)?;

        let entitlements_setting = if let Some(path) = &extension.entitlements {
            let value = replace_plist_application_id(
                read_apple_plist(&canonical_plugin_path(plugin, path)?)?,
                project.manifest.ios_application_id(),
            );
            write_apple_plist(&extension_root.join("Extension.entitlements"), &value)?;
            "CODE_SIGN_ENTITLEMENTS = Extensions/".to_owned() + name + "/Extension.entitlements; "
        } else {
            String::new()
        };

        let target_id = pbx_id(&format!("extension:{name}:target"));
        let product_id = pbx_id(&format!("extension:{name}:product"));
        let group_id = pbx_id(&format!("extension:{name}:group"));
        let sources_phase_id = pbx_id(&format!("extension:{name}:sources"));
        let resources_phase_id = pbx_id(&format!("extension:{name}:resources"));
        let frameworks_phase_id = pbx_id(&format!("extension:{name}:frameworks"));
        let debug_config_id = pbx_id(&format!("extension:{name}:debug"));
        let release_config_id = pbx_id(&format!("extension:{name}:release"));
        let config_list_id = pbx_id(&format!("extension:{name}:config-list"));
        let proxy_id = pbx_id(&format!("extension:{name}:proxy"));
        let dependency_id = pbx_id(&format!("extension:{name}:dependency"));
        let embed_id = pbx_id(&format!("extension:{name}:embed"));

        let mut group_children = Vec::new();
        let mut source_build_ids = Vec::new();
        let mut resource_build_ids = Vec::new();
        for path in collect_tree_files(&extension_root)? {
            let relative = path
                .strip_prefix(&extension_root)
                .map_err(|error| format!("cannot stage iOS extension file: {error}"))?;
            if matches!(
                relative.to_string_lossy().as_ref(),
                "Info.plist" | "Extension.entitlements"
            ) {
                continue;
            }
            let relative_text = relative.to_string_lossy().replace('\\', "/");
            let reference_id = pbx_id(&format!("extension:{name}:file:{relative_text}"));
            let build_id = pbx_id(&format!("extension:{name}:build:{relative_text}"));
            let file_type = xcode_file_type(relative);
            file_references.push_str(&format!(
                "\t\t{reference_id} /* {relative_text} */ = {{isa = PBXFileReference; lastKnownFileType = {file_type}; path = {}; sourceTree = \"<group>\"; }};\n",
                swift_string(&relative_text)
            ));
            group_children.push(format!("{reference_id} /* {relative_text} */"));
            let is_source = matches!(
                relative.extension().and_then(OsStr::to_str),
                Some("swift" | "m" | "mm" | "c" | "cc" | "cpp")
            );
            build_files.push_str(&format!(
                "\t\t{build_id} /* {relative_text} in {} */ = {{isa = PBXBuildFile; fileRef = {reference_id} /* {relative_text} */; }};\n",
                if is_source { "Sources" } else { "Resources" }
            ));
            if is_source {
                source_build_ids.push(format!("{build_id} /* {relative_text} in Sources */"));
            } else {
                resource_build_ids.push(format!("{build_id} /* {relative_text} in Resources */"));
            }
        }

        let is_extensionkit = extension.kind == IosExtensionKind::Intents;
        let product_name = format!("{name}.appex");
        let product_file_type = if is_extensionkit {
            "wrapper.extensionkit-extension"
        } else {
            "wrapper.app-extension"
        };
        let product_type = if is_extensionkit {
            "com.apple.product-type.extensionkit-extension"
        } else {
            "com.apple.product-type.app-extension"
        };
        let embed_phase_name = if is_extensionkit {
            "Embed ExtensionKit Extensions"
        } else {
            "Embed App Extensions"
        };
        build_files.push_str(&format!(
            "\t\t{embed_id} /* {product_name} in {embed_phase_name} */ = {{isa = PBXBuildFile; fileRef = {product_id} /* {product_name} */; settings = {{ATTRIBUTES = (CodeSignOnCopy, RemoveHeadersOnCopy, ); }}; }};\n"
        ));
        file_references.push_str(&format!(
            "\t\t{product_id} /* {product_name} */ = {{isa = PBXFileReference; explicitFileType = \"{product_file_type}\"; path = {}; sourceTree = BUILT_PRODUCTS_DIR; }};\n",
            swift_string(&product_name)
        ));
        groups.push_str(&format!(
            "\t\t{group_id} /* {name} */ = {{isa = PBXGroup; children = ({}); path = {}; sourceTree = \"<group>\"; }};\n",
            group_children.join(", "),
            swift_string(&format!("Extensions/{name}"))
        ));
        framework_phases.push_str(&format!(
            "\t\t{frameworks_phase_id} = {{isa = PBXFrameworksBuildPhase; buildActionMask = 2147483647; files = (); runOnlyForDeploymentPostprocessing = 0; }};\n"
        ));
        source_phases.push_str(&format!(
            "\t\t{sources_phase_id} = {{isa = PBXSourcesBuildPhase; buildActionMask = 2147483647; files = ({}); runOnlyForDeploymentPostprocessing = 0; }};\n",
            source_build_ids.join(", ")
        ));
        resource_phases.push_str(&format!(
            "\t\t{resources_phase_id} = {{isa = PBXResourcesBuildPhase; buildActionMask = 2147483647; files = ({}); runOnlyForDeploymentPostprocessing = 0; }};\n",
            resource_build_ids.join(", ")
        ));
        native_targets.push_str(&format!(
            "\t\t{target_id} /* {name} */ = {{isa = PBXNativeTarget; buildConfigurationList = {config_list_id}; buildPhases = ({sources_phase_id}, {frameworks_phase_id}, {resources_phase_id}); buildRules = (); dependencies = (); name = {name}; productName = {name}; productReference = {product_id} /* {product_name} */; productType = \"{product_type}\"; }};\n"
        ));
        target_proxies.push_str(&format!(
            "\t\t{proxy_id} = {{isa = PBXContainerItemProxy; containerPortal = 500000000000000000000002 /* Project object */; proxyType = 1; remoteGlobalIDString = {target_id}; remoteInfo = {name}; }};\n"
        ));
        target_dependencies.push_str(&format!(
            "\t\t{dependency_id} = {{isa = PBXTargetDependency; target = {target_id} /* {name} */; targetProxy = {proxy_id}; }};\n"
        ));
        let settings = format!(
            "APPLICATION_EXTENSION_API_ONLY = YES; {entitlements_setting}CODE_SIGN_STYLE = Automatic; CURRENT_PROJECT_VERSION = __PAM_VERSION_CODE__; DEVELOPMENT_TEAM = \"__PAM_DEVELOPMENT_TEAM__\"; GENERATE_INFOPLIST_FILE = NO; INFOPLIST_FILE = Extensions/{name}/Info.plist; IPHONEOS_DEPLOYMENT_TARGET = {}; MARKETING_VERSION = __PAM_VERSION_NAME__; PRODUCT_BUNDLE_IDENTIFIER = __PAM_APPLICATION_ID__.{}; PRODUCT_NAME = \"{name}\"; SDKROOT = iphoneos; SKIP_INSTALL = YES; SWIFT_VERSION = 5.0; TARGETED_DEVICE_FAMILY = \"1,2\"; ",
            plugin.manifest.ios.minimum_version, extension.bundle_suffix
        );
        configurations.push_str(&format!(
            "\t\t{debug_config_id} = {{isa = XCBuildConfiguration; buildSettings = {{{settings}}}; name = Debug; }};\n\t\t{release_config_id} = {{isa = XCBuildConfiguration; buildSettings = {{{settings}SWIFT_COMPILATION_MODE = wholemodule; VALIDATE_PRODUCT = YES; }}; name = Release; }};\n"
        ));
        configuration_lists.push_str(&format!(
            "\t\t{config_list_id} = {{isa = XCConfigurationList; buildConfigurations = ({debug_config_id}, {release_config_id}); defaultConfigurationIsVisible = 0; defaultConfigurationName = Release; }};\n"
        ));
        let embed_reference = format!("{embed_id} /* {product_name} in {embed_phase_name} */");
        if is_extensionkit {
            extensionkit_embed_files.push(embed_reference);
        } else {
            foundation_embed_files.push(embed_reference);
        }
        product_references.push(format!("{product_id} /* {product_name} */"));
        extension_groups.push(format!("{group_id} /* {name} */"));
        extension_targets.push(format!("{target_id} /* {name} */"));
        app_dependencies.push(dependency_id);
    }

    let foundation_copy_phase_id = pbx_id("extensions:foundation-embed-phase");
    let extensionkit_copy_phase_id = pbx_id("extensions:extensionkit-embed-phase");
    let mut copy_phases = String::from("/* Begin PBXCopyFilesBuildPhase section */\n");
    let mut app_copy_phases = Vec::new();
    if !foundation_embed_files.is_empty() {
        copy_phases.push_str(&format!(
            "\t\t{foundation_copy_phase_id} /* Embed App Extensions */ = {{isa = PBXCopyFilesBuildPhase; buildActionMask = 2147483647; dstPath = \"\"; dstSubfolderSpec = 13; files = ({}); name = \"Embed App Extensions\"; runOnlyForDeploymentPostprocessing = 0; }};\n",
            foundation_embed_files.join(", ")
        ));
        app_copy_phases.push(foundation_copy_phase_id.clone());
    }
    if !extensionkit_embed_files.is_empty() {
        copy_phases.push_str(&format!(
            "\t\t{extensionkit_copy_phase_id} /* Embed ExtensionKit Extensions */ = {{isa = PBXCopyFilesBuildPhase; buildActionMask = 2147483647; dstPath = \"$(EXTENSIONS_FOLDER_PATH)\"; dstSubfolderSpec = 16; files = ({}); name = \"Embed ExtensionKit Extensions\"; runOnlyForDeploymentPostprocessing = 0; }};\n",
            extensionkit_embed_files.join(", ")
        ));
        app_copy_phases.push(extensionkit_copy_phase_id.clone());
    }
    copy_phases.push_str("/* End PBXCopyFilesBuildPhase section */\n\n");
    let project_path = workspace.join("PamNativeApp.xcodeproj/project.pbxproj");
    let mut pbx = fs::read_to_string(&project_path)
        .map_err(|error| format!("cannot read {}: {error}", project_path.display()))?;
    insert_pbx_section(&mut pbx, "/* End PBXBuildFile section */", &build_files)?;
    insert_pbx_section(
        &mut pbx,
        "/* Begin PBXFileReference section */",
        &copy_phases,
    )?;
    insert_pbx_section(
        &mut pbx,
        "/* End PBXFileReference section */",
        &file_references,
    )?;
    insert_pbx_section(
        &mut pbx,
        "/* End PBXFrameworksBuildPhase section */",
        &framework_phases,
    )?;
    insert_pbx_section(&mut pbx, "/* End PBXGroup section */", &groups)?;
    insert_pbx_section(
        &mut pbx,
        "/* End PBXNativeTarget section */",
        &native_targets,
    )?;
    insert_pbx_section(
        &mut pbx,
        "/* End PBXResourcesBuildPhase section */",
        &resource_phases,
    )?;
    insert_pbx_section(
        &mut pbx,
        "/* End PBXSourcesBuildPhase section */",
        &source_phases,
    )?;
    insert_pbx_section(
        &mut pbx,
        "/* Begin PBXBuildFile section */",
        &format!(
            "/* Begin PBXContainerItemProxy section */\n{target_proxies}/* End PBXContainerItemProxy section */\n\n"
        ),
    )?;
    insert_pbx_section(
        &mut pbx,
        "/* Begin XCBuildConfiguration section */",
        &format!(
            "/* Begin PBXTargetDependency section */\n{target_dependencies}/* End PBXTargetDependency section */\n\n"
        ),
    )?;
    insert_pbx_section(
        &mut pbx,
        "/* End XCBuildConfiguration section */",
        &configurations,
    )?;
    insert_pbx_section(
        &mut pbx,
        "/* End XCConfigurationList section */",
        &configuration_lists,
    )?;
    replace_pbx_once(
        &mut pbx,
        "buildPhases = (300000000000000000000003, 300000000000000000000001, 300000000000000000000002);",
        &format!(
            "buildPhases = (300000000000000000000003, 300000000000000000000001, 300000000000000000000002, {});",
            app_copy_phases.join(", ")
        ),
    )?;
    replace_pbx_once(
        &mut pbx,
        "dependencies = (); name = PamNativeApp;",
        &format!(
            "dependencies = ({}); name = PamNativeApp;",
            app_dependencies.join(", ")
        ),
    )?;
    replace_pbx_once(
        &mut pbx,
        IOS_ROOT_GROUP_CHILDREN,
        &format!(
            "children = (400000000000000000000002, 400000000000000000000003, 400000000000000000000004, 400000000000000000000006, {}, 400000000000000000000005);",
            extension_groups.join(", ")
        ),
    )?;
    replace_pbx_once(
        &mut pbx,
        IOS_PRODUCT_GROUP_CHILDREN,
        &format!(
            "children = (200000000000000000000006, {}, 200000000000000000000012); name = Products;",
            product_references.join(", ")
        ),
    )?;
    replace_pbx_once(
        &mut pbx,
        IOS_PROJECT_TARGETS,
        &format!(
            "targets = (500000000000000000000001, {}, 500000000000000000000003);",
            extension_targets.join(", ")
        ),
    )?;
    write_atomic(&project_path, pbx.as_bytes())
}

fn ios_extension_base_plist(
    project: &Project,
    extension: &PluginIosExtension,
) -> serde_json::Value {
    let point = match extension.kind {
        IosExtensionKind::Share => "com.apple.share-services",
        IosExtensionKind::Widget | IosExtensionKind::LiveActivity => {
            "com.apple.widgetkit-extension"
        }
        IosExtensionKind::NotificationService => "com.apple.usernotifications.service",
        IosExtensionKind::Intents => "com.apple.appintents-extension",
    };
    let mut plist = serde_json::json!({
        "CFBundleDevelopmentRegion": "$(DEVELOPMENT_LANGUAGE)",
        "CFBundleDisplayName": extension.name,
        "CFBundleExecutable": "$(EXECUTABLE_NAME)",
        "CFBundleIdentifier": "$(PRODUCT_BUNDLE_IDENTIFIER)",
        "CFBundleInfoDictionaryVersion": "6.0",
        "CFBundleName": "$(PRODUCT_NAME)",
        "CFBundlePackageType": "$(PRODUCT_BUNDLE_PACKAGE_TYPE)",
        "CFBundleShortVersionString": project.manifest.version_name,
        "CFBundleVersion": project.manifest.version_code.to_string()
    });
    let extension_key = if extension.kind == IosExtensionKind::Intents {
        "EXAppExtensionAttributes"
    } else {
        "NSExtension"
    };
    let point_key = if extension.kind == IosExtensionKind::Intents {
        "EXExtensionPointIdentifier"
    } else {
        "NSExtensionPointIdentifier"
    };
    plist[extension_key] = serde_json::json!({point_key: point});
    plist
}

/// Replaces the Share Extension's `NSExtensionActivationRule` with the one
/// generated from the plugin's resolved share types.
fn set_ios_share_activation_rule(
    plist: &mut serde_json::Value,
    types: &[plugin_share::ShareType],
) -> Result<(), String> {
    let rule = plugin_share::ios_activation_rule(types)?;
    let extension = plist
        .as_object_mut()
        .ok_or_else(|| "iOS extension Info.plist must be a dictionary".to_owned())?
        .entry("NSExtension")
        .or_insert_with(|| serde_json::json!({}));
    let attributes = extension
        .as_object_mut()
        .ok_or_else(|| "iOS Share Extension NSExtension must be a dictionary".to_owned())?
        .entry("NSExtensionAttributes")
        .or_insert_with(|| serde_json::json!({}));
    attributes
        .as_object_mut()
        .ok_or_else(|| "iOS Share Extension NSExtensionAttributes must be a dictionary".to_owned())?
        .insert("NSExtensionActivationRule".to_owned(), rule);
    Ok(())
}

fn normalize_ios_extension_plist(
    plist: &mut serde_json::Value,
    kind: IosExtensionKind,
) -> Result<(), String> {
    let object = plist
        .as_object_mut()
        .ok_or_else(|| "iOS extension Info.plist must be a dictionary".to_owned())?;
    if kind == IosExtensionKind::Intents {
        object.remove("NSExtension");
        object.insert(
            "EXAppExtensionAttributes".to_owned(),
            serde_json::json!({
                "EXExtensionPointIdentifier": "com.apple.appintents-extension"
            }),
        );
    }
    Ok(())
}

fn collect_tree_files(root: &Path) -> Result<Vec<PathBuf>, String> {
    fn visit(root: &Path, files: &mut Vec<PathBuf>) -> Result<(), String> {
        for entry in fs::read_dir(root)
            .map_err(|error| format!("cannot read {}: {error}", root.display()))?
        {
            let entry = entry.map_err(|error| error.to_string())?;
            if entry
                .file_type()
                .map_err(|error| error.to_string())?
                .is_dir()
            {
                visit(&entry.path(), files)?;
            } else {
                files.push(entry.path());
            }
        }
        Ok(())
    }
    let mut files = Vec::new();
    visit(root, &mut files)?;
    files.sort();
    Ok(files)
}

fn copy_ios_extension_sources(source: &Path, destination: &Path) -> Result<(), String> {
    for entry in fs::read_dir(source)
        .map_err(|error| format!("cannot read {}: {error}", source.display()))?
    {
        let entry = entry.map_err(|error| error.to_string())?;
        let file_type = entry
            .file_type()
            .map_err(|error| format!("cannot inspect {}: {error}", entry.path().display()))?;
        if file_type.is_symlink() {
            return Err(format!(
                "refusing symlink in iOS extension sources: {}",
                entry.path().display()
            ));
        }
        let target = destination.join(entry.file_name());
        if file_type.is_dir() {
            fs::create_dir_all(&target)
                .map_err(|error| format!("cannot create {}: {error}", target.display()))?;
            copy_ios_extension_sources(&entry.path(), &target)?;
        } else if file_type.is_file()
            && !matches!(
                entry.path().extension().and_then(OsStr::to_str),
                Some("plist" | "entitlements")
            )
        {
            fs::copy(entry.path(), &target)
                .map_err(|error| format!("cannot copy {}: {error}", entry.path().display()))?;
        }
    }
    Ok(())
}

fn xcode_file_type(path: &Path) -> &'static str {
    match path.extension().and_then(OsStr::to_str) {
        Some("swift") => "sourcecode.swift",
        Some("m") => "sourcecode.c.objc",
        Some("mm") => "sourcecode.cpp.objcpp",
        Some("c") => "sourcecode.c.c",
        Some("cc" | "cpp") => "sourcecode.cpp.cpp",
        Some("plist") => "text.plist.xml",
        Some("xcassets") => "folder.assetcatalog",
        Some("strings") => "text.plist.strings",
        Some("json") => "text.json",
        _ => "file",
    }
}

fn pbx_id(label: &str) -> String {
    Sha256::digest(label.as_bytes())[..12]
        .iter()
        .map(|byte| format!("{byte:02X}"))
        .collect()
}

fn insert_pbx_section(project: &mut String, marker: &str, contents: &str) -> Result<(), String> {
    let position = project
        .find(marker)
        .ok_or_else(|| format!("generated Xcode template is missing {marker}"))?;
    project.insert_str(position, contents);
    Ok(())
}

fn replace_pbx_once(project: &mut String, expected: &str, replacement: &str) -> Result<(), String> {
    if project.matches(expected).count() != 1 {
        return Err(format!(
            "generated Xcode template must contain exactly one {expected:?}"
        ));
    }
    *project = project.replacen(expected, replacement, 1);
    Ok(())
}

fn read_apple_plist(path: &Path) -> Result<serde_json::Value, String> {
    let output = Command::new("plutil")
        .args(["-convert", "json", "-o", "-"])
        .arg(path)
        .output()
        .map_err(|error| format!("cannot start plutil for {}: {error}", path.display()))?;
    if !output.status.success() {
        return Err(format!(
            "cannot read Apple property list {}: {}",
            path.display(),
            String::from_utf8_lossy(&output.stderr).trim()
        ));
    }
    serde_json::from_slice(&output.stdout)
        .map_err(|error| format!("invalid property list {}: {error}", path.display()))
}

fn write_apple_plist(path: &Path, value: &serde_json::Value) -> Result<(), String> {
    let mut bytes = serde_json::to_vec_pretty(value)
        .map_err(|error| format!("cannot encode {}: {error}", path.display()))?;
    bytes.push(b'\n');
    write_atomic(path, &bytes)?;
    let output = Command::new("plutil")
        .args(["-convert", "xml1"])
        .arg(path)
        .output()
        .map_err(|error| format!("cannot start plutil for {}: {error}", path.display()))?;
    if output.status.success() {
        Ok(())
    } else {
        Err(format!(
            "cannot write Apple property list {}: {}",
            path.display(),
            String::from_utf8_lossy(&output.stderr).trim()
        ))
    }
}

fn replace_plist_application_id(
    value: serde_json::Value,
    application_id: &str,
) -> serde_json::Value {
    match value {
        serde_json::Value::String(value) => {
            serde_json::Value::String(value.replace("$(PAM_NATIVE_APPLICATION_ID)", application_id))
        }
        serde_json::Value::Array(values) => serde_json::Value::Array(
            values
                .into_iter()
                .map(|value| replace_plist_application_id(value, application_id))
                .collect(),
        ),
        serde_json::Value::Object(values) => serde_json::Value::Object(
            values
                .into_iter()
                .map(|(key, value)| (key, replace_plist_application_id(value, application_id)))
                .collect(),
        ),
        value => value,
    }
}

fn merge_plist_value(
    target: &mut serde_json::Value,
    incoming: serde_json::Value,
    source: &str,
) -> Result<(), String> {
    match (target, incoming) {
        (serde_json::Value::Object(target), serde_json::Value::Object(incoming)) => {
            for (key, value) in incoming {
                if let Some(existing) = target.get_mut(&key) {
                    merge_plist_value(existing, value, source)
                        .map_err(|error| format!("{error} at {key}"))?;
                } else {
                    target.insert(key, value);
                }
            }
            Ok(())
        }
        (serde_json::Value::Array(target), serde_json::Value::Array(incoming)) => {
            for value in incoming {
                if !target.contains(&value) {
                    target.push(value);
                }
            }
            Ok(())
        }
        (target, incoming) if *target == incoming => Ok(()),
        _ => Err(format!(
            "conflicting Apple property-list values from {source}"
        )),
    }
}

fn replace_ios_placeholders(path: &Path, replacements: &[(&str, &str)]) -> Result<(), String> {
    let mut contents = fs::read_to_string(path)
        .map_err(|error| format!("cannot read {}: {error}", path.display()))?;
    for (placeholder, value) in replacements {
        if value.contains(['\n', '\r', '\0', '"']) {
            return Err(format!("unsafe iOS project value for {placeholder}"));
        }
        contents = contents.replace(placeholder, value);
    }
    write_atomic(path, contents.as_bytes())
}

fn build_ios_intermediate(project_path: PathBuf, release: bool) -> Result<PathBuf, String> {
    build_apple_intermediate(project_path, release, AppleOs::Ios)
}

fn build_apple_intermediate(
    project_path: PathBuf,
    release: bool,
    os: AppleOs,
) -> Result<PathBuf, String> {
    set_release_staging(release);
    if !cfg!(target_os = "macos") {
        return Err(format!("{} builds require macOS with Xcode", os.name()));
    }
    let project = load_project(&project_path)?;
    let workspace = prepare_apple(&project, os)?;
    let configuration = if release { "Release" } else { "Debug" };
    let derived = workspace.join("DerivedData");
    let status = Command::new("xcodebuild")
        .args([
            "-project",
            "PamNativeApp.xcodeproj",
            "-scheme",
            "PamNativeApp",
            "-configuration",
            configuration,
            "-destination",
            os.simulator_destination(),
            "-derivedDataPath",
        ])
        .arg(&derived)
        .args(simulator_archs(&workspace))
        .args(["CODE_SIGNING_ALLOWED=NO", "build"])
        .current_dir(&workspace)
        .status()
        .map_err(|error| format!("cannot start xcodebuild: {error}"))?;
    if !status.success() {
        return Err(format!("xcodebuild exited with {status}"));
    }
    let app = derived
        .join("Build/Products")
        .join(format!("{configuration}-{}", os.simulator_sdk()))
        .join(format!("{}.app", project.manifest.ios_product_name()));
    if !app.is_dir() {
        return Err(format!("Xcode did not produce {}", app.display()));
    }
    println!("Built {}", app.display());
    Ok(app)
}

/// `ARCHS=…` limited to the simulator architectures the PHP runtime ships
/// (a runtime built only for the Intel simulator links only x86_64); none
/// when it cannot be read, so Xcode keeps its default.
fn simulator_archs(workspace: &Path) -> Option<String> {
    let info = read_apple_plist(&workspace.join("Runtime/PamPhp.xcframework/Info.plist")).ok()?;
    let archs = info["AvailableLibraries"]
        .as_array()?
        .iter()
        .find(|library| library["SupportedPlatformVariant"].as_str() == Some("simulator"))?
        ["SupportedArchitectures"]
        .as_array()?
        .iter()
        .filter_map(serde_json::Value::as_str)
        .collect::<Vec<_>>()
        .join(" ");
    (!archs.is_empty()).then(|| format!("ARCHS={archs}"))
}

fn build_ios(project_path: PathBuf, release: bool) -> Result<PathBuf, String> {
    build_apple(project_path, release, AppleOs::Ios)
}

fn build_apple(project_path: PathBuf, release: bool, os: AppleOs) -> Result<PathBuf, String> {
    let project = load_project(&project_path)?;
    with_ios_build_cleanup(&project.root, || {
        let app = build_apple_intermediate(project.root.clone(), release, os)?;
        let output = project.root.join("dist");
        fs::create_dir_all(&output)
            .map_err(|error| format!("cannot create {}: {error}", output.display()))?;
        let destination = output.join(format!(
            "{}-{}-{}-{}.app",
            android_artifact_stem(&project),
            project.manifest.version_name,
            os.directory(),
            if release { "release" } else { "debug" }
        ));
        if destination.exists() {
            fs::remove_dir_all(&destination)
                .map_err(|error| format!("cannot replace {}: {error}", destination.display()))?;
        }
        copy_tree(&app, &destination, &[])?;
        println!("Preserved {}", destination.display());
        Ok(destination)
    })
}

fn booted_ios_simulator() -> Result<String, String> {
    booted_simulator(AppleOs::Ios)
}

/// The first booted simulator of [os] (simctl groups devices by runtime,
/// `com.apple.CoreSimulator.SimRuntime.iOS-…` or `….tvOS-…`).
fn booted_simulator(os: AppleOs) -> Result<String, String> {
    let name = os.name();
    let output = Command::new("xcrun")
        .args(["simctl", "list", "devices", "booted", "--json"])
        .output()
        .map_err(|error| format!("cannot query {name} simulators: {error}"))?;
    if !output.status.success() {
        return Err(format!("cannot query booted {name} simulators"));
    }
    let value: serde_json::Value = serde_json::from_slice(&output.stdout)
        .map_err(|error| format!("invalid simctl response: {error}"))?;
    let runtime = format!(".SimRuntime.{name}-");
    value["devices"]
        .as_object()
        .into_iter()
        .flatten()
        .filter(|(key, _)| key.contains(&runtime))
        .filter_map(|(_, devices)| devices.as_array())
        .flatten()
        .find_map(|device| device["udid"].as_str().map(str::to_owned))
        .ok_or_else(|| {
            format!("no booted {name} simulator; open Simulator or run `xcrun simctl boot <udid>`")
        })
}

fn run_tvos(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    with_ios_build_cleanup(&project.root, || {
        let simulator = booted_simulator(AppleOs::Tvos)?;
        let app = build_apple_intermediate(project.root.clone(), false, AppleOs::Tvos)?;
        install_and_launch_ios(&project, &simulator, &app)?;
        Ok(0)
    })
}

fn run_ios(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    with_ios_build_cleanup(&project.root, || {
        let simulator = booted_ios_simulator()?;
        let app = build_ios_intermediate(project.root.clone(), false)?;
        install_and_launch_ios(&project, &simulator, &app)?;
        Ok(0)
    })
}

fn install_and_launch_ios(project: &Project, simulator: &str, app: &Path) -> Result<(), String> {
    command_status(
        "xcrun",
        &["simctl", "install", simulator, &app.to_string_lossy()],
    )?;
    command_status(
        "xcrun",
        &[
            "simctl",
            "launch",
            simulator,
            project.manifest.ios_application_id(),
        ],
    )?;
    println!(
        "Started {} on {simulator}",
        project.manifest.ios_application_id()
    );
    Ok(())
}

fn dev_ios(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    let root = project.root.clone();
    with_ios_build_cleanup(&root, || dev_ios_intermediate(project))
}

fn dev_ios_intermediate(project: Project) -> Result<u8, String> {
    crate::dev_event::emit(
        crate::dev_event::EventCode::SessionStarting,
        crate::dev_event::SurfaceCode::Ios,
        &project.root,
        serde_json::json!({}),
    );
    clean_ios_dev_artifacts(&project.root)?;
    let simulator = booted_ios_simulator()?;
    let app = build_ios_intermediate(project.root.clone(), false)?;
    install_and_launch_ios(&project, &simulator, &app)?;
    println!(
        "Pam Native iOS hot reload listening on 127.0.0.1:{DEFAULT_PORT}. Press Ctrl+C to stop."
    );
    let listener = TcpListener::bind(("127.0.0.1", DEFAULT_PORT))
        .map_err(|error| format!("cannot bind iOS hot reload server: {error}"))?;
    run_dev_sync(
        &project,
        listener,
        DevSurface::Ios,
        serde_json::json!({"deviceId": simulator, "port": DEFAULT_PORT}),
        |_| {},
    )
}

fn clean_android_dev_artifacts(project_path: &Path) -> Result<(), String> {
    let project = load_project(project_path)?;
    let generated = project.root.join(".pam-native/android");
    let paths = [
        generated.join("app/build"),
        generated.join("build"),
        project.root.join(".pam-native/gradle-home/caches"),
        project.root.join(".pam-native/gradle-home/daemon"),
        project.root.join(".pam-native/gradle-home/native"),
        project.root.join(".pam-native/gradle-home/notifications"),
        project.root.join(".pam-native/gradle-home/workers"),
    ];
    clean_dev_paths(&project.root, &paths)
}

fn with_android_build_cleanup<T>(
    project_path: &Path,
    operation: impl FnOnce() -> Result<T, String>,
) -> Result<T, String> {
    let outcome = operation();
    let cleanup = clean_android_dev_artifacts(project_path);
    match (outcome, cleanup) {
        (Err(error), Err(cleanup_error)) => {
            eprintln!(
                "PAM Native could not complete mandatory Android build cleanup: {cleanup_error}"
            );
            Err(error)
        }
        (Err(error), Ok(())) => Err(error),
        (Ok(_), Err(error)) => Err(error),
        (Ok(value), Ok(())) => Ok(value),
    }
}

fn clean_ios_dev_artifacts(project_root: &Path) -> Result<(), String> {
    clean_dev_paths(
        project_root,
        &[
            project_root.join(".pam-native/ios/App/DerivedData"),
            project_root.join(".pam-native/ios/App/build"),
            project_root.join(".pam-native/tvos/App/DerivedData"),
            project_root.join(".pam-native/tvos/App/build"),
            project_root.join(".pam-native/ios/HotReloadBundle"),
        ],
    )
}

fn with_ios_build_cleanup<T>(
    project_root: &Path,
    operation: impl FnOnce() -> Result<T, String>,
) -> Result<T, String> {
    let outcome = operation();
    let cleanup = clean_ios_dev_artifacts(project_root);
    match (outcome, cleanup) {
        (Err(error), Err(cleanup_error)) => {
            eprintln!("PAM Native could not complete mandatory iOS build cleanup: {cleanup_error}");
            Err(error)
        }
        (Err(error), Ok(())) => Err(error),
        (Ok(_), Err(error)) => Err(error),
        (Ok(value), Ok(())) => Ok(value),
    }
}

fn clean_dev_paths(project_root: &Path, paths: &[PathBuf]) -> Result<(), String> {
    let generated_root = project_root.join(".pam-native");
    let mut removed = 0_u64;
    for path in paths {
        if !path.starts_with(&generated_root) || path == &generated_root {
            return Err(format!(
                "refusing to clean development artifacts outside {}",
                generated_root.display()
            ));
        }
        if !path.exists() {
            continue;
        }
        removed = removed.saturating_add(directory_size(path)?);
        fs::remove_dir_all(path)
            .map_err(|error| format!("cannot clean {}: {error}", path.display()))?;
    }
    if removed > 0 {
        println!(
            "Cleaned {} of previous development build artifacts.",
            human_bytes(removed)
        );
    }
    Ok(())
}

fn directory_size(path: &Path) -> Result<u64, String> {
    let mut bytes = 0_u64;
    for entry in
        fs::read_dir(path).map_err(|error| format!("cannot inspect {}: {error}", path.display()))?
    {
        let entry = entry.map_err(|error| error.to_string())?;
        let file_type = entry
            .file_type()
            .map_err(|error| format!("cannot inspect {}: {error}", entry.path().display()))?;
        if file_type.is_dir() {
            bytes = bytes.saturating_add(directory_size(&entry.path())?);
        } else if file_type.is_file() {
            bytes =
                bytes.saturating_add(entry.metadata().map_err(|error| error.to_string())?.len());
        }
    }
    Ok(bytes)
}

fn human_bytes(bytes: u64) -> String {
    const UNITS: [&str; 5] = ["B", "KiB", "MiB", "GiB", "TiB"];
    let mut value = bytes as f64;
    let mut unit = 0;
    while value >= 1024.0 && unit < UNITS.len() - 1 {
        value /= 1024.0;
        unit += 1;
    }
    if unit == 0 {
        format!("{bytes} {}", UNITS[unit])
    } else {
        format!("{value:.1} {}", UNITS[unit])
    }
}

fn devices_ios(project_path: PathBuf) -> Result<u8, String> {
    load_project(&project_path)?;
    command_status("xcrun", &["simctl", "list", "devices", "available"])?;
    Ok(0)
}

fn logs_ios(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    let simulator = booted_ios_simulator()?;
    let predicate = format!("process == {:?}", project.manifest.ios_product_name());
    command_status(
        "xcrun",
        &[
            "simctl",
            "spawn",
            &simulator,
            "log",
            "stream",
            "--level",
            "debug",
            "--predicate",
            &predicate,
        ],
    )?;
    Ok(0)
}

fn screenshot_ios(options: ScreenshotOptions) -> Result<u8, String> {
    let project = load_project(&options.project)?;
    let simulator = booted_ios_simulator()?;
    let capture_directory = project.root.join(".pam-native/screenshots");
    fs::create_dir_all(&capture_directory).map_err(|error| {
        format!(
            "cannot create temporary screenshot directory {}: {error}",
            capture_directory.display()
        )
    })?;
    let temporary = capture_directory.join(format!("capture-{}.png", std::process::id()));
    let status = Command::new("xcrun")
        .args(["simctl", "io", &simulator, "screenshot"])
        .arg(&temporary)
        .status()
        .map_err(|error| format!("cannot capture iOS screenshot: {error}"))?;
    if !status.success() {
        let _ = fs::remove_file(&temporary);
        return Err(format!("iOS screenshot failed with {status}"));
    }
    let bytes = fs::read(&temporary)
        .map_err(|error| format!("cannot read {}: {error}", temporary.display()));
    let _ = fs::remove_file(&temporary);
    let path = write_screenshot(&project.root, &options.output, &bytes?, options.force)?;
    println!("Captured iOS screenshot at {}", path.display());
    Ok(0)
}

fn write_screenshot(
    project_root: &Path,
    relative: &Path,
    bytes: &[u8],
    force: bool,
) -> Result<PathBuf, String> {
    const PNG_SIGNATURE: &[u8] = b"\x89PNG\r\n\x1a\n";
    if bytes.len() < 24 || !bytes.starts_with(PNG_SIGNATURE) || &bytes[12..16] != b"IHDR" {
        return Err("captured image is not a valid PNG".to_owned());
    }
    let destination = project_root.join(relative);
    let parent = destination
        .parent()
        .ok_or_else(|| "screenshot output has no parent directory".to_owned())?;
    fs::create_dir_all(parent)
        .map_err(|error| format!("cannot create {}: {error}", parent.display()))?;
    let canonical_parent = fs::canonicalize(parent)
        .map_err(|error| format!("cannot resolve {}: {error}", parent.display()))?;
    if !canonical_parent.starts_with(project_root) {
        return Err("screenshot output escapes the project through a symbolic link".to_owned());
    }
    if destination.exists() || destination.symlink_metadata().is_ok() {
        if !force {
            return Err(format!(
                "screenshot already exists at {}; pass --force to replace it",
                destination.display()
            ));
        }
        let metadata = destination
            .symlink_metadata()
            .map_err(|error| error.to_string())?;
        if metadata.is_dir() {
            return Err(format!(
                "screenshot output is a directory: {}",
                destination.display()
            ));
        }
        fs::remove_file(&destination)
            .map_err(|error| format!("cannot replace {}: {error}", destination.display()))?;
    }
    let mut file = fs::OpenOptions::new()
        .write(true)
        .create_new(true)
        .open(&destination)
        .map_err(|error| format!("cannot create {}: {error}", destination.display()))?;
    file.write_all(bytes)
        .and_then(|()| file.sync_all())
        .map_err(|error| format!("cannot write {}: {error}", destination.display()))?;
    Ok(destination)
}

fn validate_ios_signing(project: &Project) -> Result<(String, PathBuf), String> {
    let team = std::env::var("PAM_IOS_DEVELOPMENT_TEAM")
        .map_err(|_| "PAM_IOS_DEVELOPMENT_TEAM is required for an iOS release".to_owned())?;
    if team.len() != 10 || !team.bytes().all(|byte| byte.is_ascii_alphanumeric()) {
        return Err("PAM_IOS_DEVELOPMENT_TEAM must be a 10-character Apple team ID".to_owned());
    }
    let options = std::env::var_os("PAM_IOS_EXPORT_OPTIONS_PLIST")
        .map(PathBuf::from)
        .ok_or_else(|| {
            "PAM_IOS_EXPORT_OPTIONS_PLIST must point to release export options".to_owned()
        })?;
    if !options.is_file() {
        return Err(format!(
            "iOS export options do not exist: {}",
            options.display()
        ));
    }
    let _ = project;
    Ok((team, options))
}

fn signing_status_ios(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    match validate_ios_signing(&project) {
        Ok((team, options)) => {
            println!(
                "iOS release signing is configured for team {team} with {}.",
                options.display()
            );
            Ok(0)
        }
        Err(error) => {
            println!("{error}");
            Ok(1)
        }
    }
}

fn package_ios(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    with_ios_build_cleanup(&project.root, || package_ios_intermediate(project_path))
}

fn package_ios_intermediate(project_path: PathBuf) -> Result<u8, String> {
    if !cfg!(target_os = "macos") {
        return Err("iOS packaging requires macOS with Xcode".to_owned());
    }
    let project = load_project(&project_path)?;
    let (team, export_options) = validate_ios_signing(&project)?;
    let workspace = prepare_ios(&project)?;
    let archive = workspace.join("build/PamNativeApp.xcarchive");
    let export = workspace.join("build/export");
    let status = Command::new("xcodebuild")
        .args([
            "-project",
            "PamNativeApp.xcodeproj",
            "-scheme",
            "PamNativeApp",
            "-configuration",
            "Release",
            "-destination",
            "generic/platform=iOS",
            "-archivePath",
        ])
        .arg(&archive)
        .arg(format!("DEVELOPMENT_TEAM={team}"))
        .args(["-allowProvisioningUpdates", "archive"])
        .current_dir(&workspace)
        .status()
        .map_err(|error| format!("cannot archive iOS application: {error}"))?;
    if !status.success() {
        return Err(format!("iOS archive failed with {status}"));
    }
    let status = Command::new("xcodebuild")
        .args(["-exportArchive", "-archivePath"])
        .arg(&archive)
        .args(["-exportPath"])
        .arg(&export)
        .args(["-exportOptionsPlist"])
        .arg(&export_options)
        .arg("-allowProvisioningUpdates")
        .status()
        .map_err(|error| format!("cannot export iOS application: {error}"))?;
    if !status.success() {
        return Err(format!("iOS export failed with {status}"));
    }
    let ipa = files_in(&export)?
        .into_iter()
        .find(|path| path.extension() == Some(OsStr::new("ipa")))
        .ok_or_else(|| format!("Xcode did not produce an IPA in {}", export.display()))?;
    let dist = project.root.join("dist");
    fs::create_dir_all(&dist)
        .map_err(|error| format!("cannot create {}: {error}", dist.display()))?;
    let destination = dist.join(format!(
        "{}-{}-ios.ipa",
        project
            .manifest
            .ios_product_name()
            .to_ascii_lowercase()
            .replace(' ', "-"),
        project.manifest.version_name
    ));
    fs::copy(&ipa, &destination).map_err(|error| format!("cannot copy IPA: {error}"))?;
    write_artifact_checksum(&destination)?;
    println!("Packaged {}", destination.display());
    Ok(0)
}

fn audit_mobile(options: MobileAuditOptions) -> Result<u8, String> {
    let project = load_project(&options.project)?;
    let findings = collect_mobile_audit_findings(&project);
    let failed = findings
        .iter()
        .any(|finding| finding.severity() >= options.deny);
    let report = MobileAuditReport {
        schema_version: 1,
        surface_code: 2,
        result_code: if failed { 2 } else { 1 },
        deny_severity_code: options.deny as u8,
        application_identifier: &project.manifest.application_id,
        counts: mobile_audit_counts(&findings),
        findings: &findings,
    };
    if options.json {
        println!(
            "{}",
            serde_json::to_string_pretty(&report)
                .map_err(|error| format!("cannot encode mobile audit: {error}"))?
        );
    } else {
        print_mobile_audit(&report);
    }
    Ok(if failed { 1 } else { 0 })
}

fn collect_mobile_audit_findings(project: &Project) -> Vec<MobileAuditFinding> {
    let mut findings = Vec::new();
    for permission in &project.manifest.android.permissions {
        audit_android_permission("application", permission, &mut findings);
    }
    for link in &project.manifest.android.deep_links {
        findings.push(MobileAuditFinding::new(
            if link.auto_verify {
                MobileAuditSeverity::Warning
            } else {
                MobileAuditSeverity::Info
            },
            if link.auto_verify {
                "android.verified-deep-link"
            } else {
                "android.deep-link"
            },
            format!("application:{}", link.scheme),
            "The application accepts external navigation into a declared route.",
            "Validate every incoming route and parameter, and keep verified domain ownership current.",
        ));
    }
    let share_types = android_share_types(project)
        .map(|types| types.len())
        .unwrap_or(project.manifest.android.share_targets.len());
    if share_types > 0 {
        findings.push(MobileAuditFinding::new(
            MobileAuditSeverity::Warning,
            "android.share-target",
            format!("{share_types} MIME types"),
            "Other applications can send content into this application.",
            "Accept only necessary MIME types and validate size, content and provenance before processing.",
        ));
    }

    for plugin in &project.plugins {
        audit_mobile_plugin(plugin, &mut findings);
    }
    findings.sort_by(|left, right| {
        right
            .severity_code
            .cmp(&left.severity_code)
            .then_with(|| left.rule.cmp(right.rule))
            .then_with(|| left.resource.cmp(&right.resource))
    });
    findings
}

fn audit_mobile_plugin(plugin: &NativePlugin, findings: &mut Vec<MobileAuditFinding>) {
    let version = plugin.package_version.trim();
    if version.is_empty() || version.starts_with("dev-") || version.ends_with("-dev") {
        findings.push(MobileAuditFinding::new(
            if version.is_empty() {
                MobileAuditSeverity::Critical
            } else {
                MobileAuditSeverity::High
            },
            if version.is_empty() {
                "plugin.unversioned"
            } else {
                "plugin.development-version"
            },
            &plugin.package,
            "The native plugin does not use an immutable release version.",
            "Release from a reviewed immutable package version and retain Composer lock metadata.",
        ));
    }
    for permission in &plugin.manifest.android.permissions {
        audit_android_permission(&plugin.package, permission, findings);
    }
    for repository in &plugin.manifest.android.repositories {
        findings.push(MobileAuditFinding::new(
            MobileAuditSeverity::Warning,
            "android.external-repository",
            &plugin.package,
            "The plugin adds an external Maven repository to dependency resolution.",
            "Prefer Maven Central or Google, and pin repository content through the release lock and CI provenance.",
        ));
        if repository.contains("jitpack.io") {
            findings.push(MobileAuditFinding::new(
                MobileAuditSeverity::High,
                "android.source-build-repository",
                &plugin.package,
                "The plugin resolves Android artifacts from a source-build repository.",
                "Publish reviewed immutable artifacts to a controlled repository before release.",
            ));
        }
    }
    for dependency in &plugin.manifest.android.dependencies {
        if dependency.contains('+')
            || dependency.to_ascii_lowercase().contains("latest")
            || dependency.to_ascii_uppercase().contains("SNAPSHOT")
        {
            findings.push(MobileAuditFinding::new(
                MobileAuditSeverity::Critical,
                "android.dependency-unpinned",
                format!("{}:{dependency}", plugin.package),
                "The Maven dependency can resolve to different code without a manifest change.",
                "Use one immutable release version and refresh it only through a reviewed dependency update.",
            ));
        }
    }
    for (key, value) in &plugin.manifest.ios.usage_descriptions {
        findings.push(MobileAuditFinding::new(
            ios_usage_severity(key),
            if key == "NSUserTrackingUsageDescription" {
                "ios.tracking"
            } else {
                "ios.protected-resource"
            },
            format!("{}:{key}", plugin.package),
            "The plugin requests access to an iOS protected resource.",
            if value.trim().len() < 24 {
                "Use a specific, user-facing purpose string and request access only at the feature boundary."
            } else {
                "Request access only from an explicit feature action and disclose how the data is used."
            },
        ));
    }
    if plugin.manifest.ios.entitlements.is_some() {
        findings.push(MobileAuditFinding::new(
            MobileAuditSeverity::High,
            "ios.application-entitlements",
            &plugin.package,
            "The plugin merges entitlements into the signed application identity.",
            "Review the entitlement plist during every plugin update and keep only required production grants.",
        ));
    }
    for extension in &plugin.manifest.ios.extensions {
        findings.push(MobileAuditFinding::new(
            if extension.entitlements.is_some()
                || matches!(extension.kind, IosExtensionKind::NotificationService)
            {
                MobileAuditSeverity::High
            } else {
                MobileAuditSeverity::Warning
            },
            "ios.extension",
            format!("{}:{}", plugin.package, extension.name),
            "The plugin adds a separately executing iOS extension to the application bundle.",
            "Review its activation rules, data sharing, entitlements and bounded execution behavior.",
        ));
    }
    for package in &plugin.manifest.ios.swift_packages {
        let severity = match package.requirement.kind {
            SwiftPackageRequirementKind::Branch => MobileAuditSeverity::Critical,
            SwiftPackageRequirementKind::From | SwiftPackageRequirementKind::UpToNextMinor => {
                MobileAuditSeverity::High
            }
            SwiftPackageRequirementKind::Exact | SwiftPackageRequirementKind::Revision => continue,
        };
        findings.push(MobileAuditFinding::new(
            severity,
            "ios.dependency-unpinned",
            format!("{}:{}", plugin.package, package.url),
            "The Swift package requirement can select different source without a plugin descriptor change.",
            "Use an exact release or immutable revision and review lockfile changes in CI.",
        ));
    }
}

fn audit_android_permission(owner: &str, permission: &str, findings: &mut Vec<MobileAuditFinding>) {
    let name = permission
        .strip_prefix("android.permission.")
        .unwrap_or(permission);
    let (severity, rule) = if matches!(
        name,
        "MANAGE_EXTERNAL_STORAGE"
            | "REQUEST_INSTALL_PACKAGES"
            | "QUERY_ALL_PACKAGES"
            | "SYSTEM_ALERT_WINDOW"
    ) {
        (MobileAuditSeverity::Critical, "android.broad-permission")
    } else if name.contains("LOCATION")
        || name.contains("CONTACTS")
        || name.contains("CALENDAR")
        || name.contains("SMS")
        || name.contains("CALL")
        || name.contains("HEALTH")
        || name.contains("BODY_SENSORS")
        || name.contains("READ_MEDIA")
        || name.contains("PHONE")
        || matches!(
            name,
            "CAMERA"
                | "RECORD_AUDIO"
                | "BLUETOOTH_SCAN"
                | "BLUETOOTH_CONNECT"
                | "NEARBY_WIFI_DEVICES"
        )
    {
        (MobileAuditSeverity::High, "android.sensitive-permission")
    } else if matches!(name, "INTERNET" | "ACCESS_NETWORK_STATE") {
        (MobileAuditSeverity::Info, "android.network-permission")
    } else {
        (MobileAuditSeverity::Warning, "android.permission")
    };
    findings.push(MobileAuditFinding::new(
        severity,
        rule,
        format!("{owner}:{permission}"),
        "The application package declares an Android platform permission.",
        "Keep the permission only when a shipped feature requires it and request runtime access at a clear user action.",
    ));
}

fn ios_usage_severity(key: &str) -> MobileAuditSeverity {
    if key == "NSUserTrackingUsageDescription" {
        MobileAuditSeverity::Critical
    } else if key.contains("Camera")
        || key.contains("Microphone")
        || key.contains("Location")
        || key.contains("Contacts")
        || key.contains("Calendars")
        || key.contains("PhotoLibrary")
        || key.contains("Health")
        || key.contains("FaceID")
        || key.contains("Bluetooth")
        || key.starts_with("NFC")
    {
        MobileAuditSeverity::High
    } else {
        MobileAuditSeverity::Warning
    }
}

fn mobile_audit_counts(findings: &[MobileAuditFinding]) -> MobileAuditCounts {
    MobileAuditCounts {
        info: findings
            .iter()
            .filter(|finding| finding.severity() == MobileAuditSeverity::Info)
            .count(),
        warning: findings
            .iter()
            .filter(|finding| finding.severity() == MobileAuditSeverity::Warning)
            .count(),
        high: findings
            .iter()
            .filter(|finding| finding.severity() == MobileAuditSeverity::High)
            .count(),
        critical: findings
            .iter()
            .filter(|finding| finding.severity() == MobileAuditSeverity::Critical)
            .count(),
    }
}

fn print_mobile_audit(report: &MobileAuditReport<'_>) {
    println!(
        "PAM Native release audit · {}",
        report.application_identifier
    );
    println!(
        "Critical {} · High {} · Warning {} · Info {}\n",
        report.counts.critical, report.counts.high, report.counts.warning, report.counts.info
    );
    if report.findings.is_empty() {
        println!("No declared native authority requires review.");
    } else {
        for finding in report.findings {
            println!(
                "[{}] {} · {}\n  {}\n  Next: {}",
                finding.severity().label(),
                finding.rule,
                finding.resource,
                finding.message,
                finding.remediation
            );
        }
    }
    println!(
        "\nResult: {} (deny severity {} or higher)",
        if report.result_code == 1 {
            "pass"
        } else {
            "fail"
        },
        report.deny_severity_code
    );
}

fn list_plugins(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    if project.plugins.is_empty() {
        println!("No Pam Native Composer plugins are installed.");
        return Ok(0);
    }
    println!(
        "Pam Native plugins · protocol {} · SDK {}\n",
        PLUGIN_PROTOCOL_VERSION,
        env!("CARGO_PKG_VERSION")
    );
    for plugin in &project.plugins {
        println!(
            "{} {} · {} module(s) · {} view(s){}",
            plugin.package,
            if plugin.package_version.is_empty() {
                "unknown"
            } else {
                &plugin.package_version
            },
            plugin.manifest.modules.len(),
            plugin.manifest.views.len(),
            plugin
                .manifest
                .php
                .provider
                .as_deref()
                .map(|provider| format!(" · provider {provider}"))
                .unwrap_or_default(),
        );
        println!("  {}", plugin.descriptor.display());
    }
    Ok(0)
}

fn doctor_plugins(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    println!("Pam Native plugin doctor\n");
    let composer_metadata = project.root.join("vendor/composer/installed.json");
    check(
        "Composer metadata",
        composer_metadata.is_file(),
        if composer_metadata.is_file() {
            composer_metadata.display().to_string()
        } else {
            "not generated; no Composer plugins can be discovered".to_owned()
        },
    );
    check(
        "Plugin protocol",
        true,
        format!("version {PLUGIN_PROTOCOL_VERSION}"),
    );
    check("Installed plugins", true, project.plugins.len().to_string());
    let lock_errors = plugin_lock_errors(&project)?;
    check(
        "Composer plugin lock",
        lock_errors.is_empty(),
        if lock_errors.is_empty() {
            "every plugin is pinned by name and exact version".to_owned()
        } else {
            lock_errors.join("; ")
        },
    );
    for plugin in &project.plugins {
        check(
            &plugin.package,
            true,
            format!(
                "{} · descriptor {}",
                if plugin.package_version.is_empty() {
                    "unknown"
                } else {
                    &plugin.package_version
                },
                &plugin.descriptor_digest[..16],
            ),
        );
    }
    if lock_errors.is_empty() {
        println!(
            "\nAll discovered plugins are compatible, independent, locked, and safe to autolink."
        );
        Ok(0)
    } else {
        println!("\nPlugin certification failed; regenerate and commit composer.lock.");
        Ok(1)
    }
}

fn plugin_lock_errors(project: &Project) -> Result<Vec<String>, String> {
    let path = project.root.join("composer.lock");
    let bytes =
        fs::read(&path).map_err(|error| format!("cannot read {}: {error}", path.display()))?;
    if bytes.len() > 16 * 1024 * 1024 {
        return Err("composer.lock exceeds the 16 MiB certification limit".to_owned());
    }
    let document: serde_json::Value = serde_json::from_slice(&bytes)
        .map_err(|error| format!("invalid {}: {error}", path.display()))?;
    let mut locked = BTreeMap::new();
    for key in ["packages", "packages-dev"] {
        for package in document
            .get(key)
            .and_then(serde_json::Value::as_array)
            .into_iter()
            .flatten()
        {
            if let (Some(name), Some(version)) = (
                package.get("name").and_then(serde_json::Value::as_str),
                package.get("version").and_then(serde_json::Value::as_str),
            ) {
                locked.insert(name, version);
            }
        }
    }
    let mut errors = Vec::new();
    for plugin in &project.plugins {
        match locked.get(plugin.package.as_str()) {
            None => errors.push(format!("{} is absent from composer.lock", plugin.package)),
            Some(version) if *version != plugin.package_version => errors.push(format!(
                "{} installed {} but lock pins {}",
                plugin.package, plugin.package_version, version
            )),
            Some(_) => {}
        }
        if plugin.package_version.is_empty()
            || plugin.package_version.starts_with("dev-")
            || plugin.package_version.ends_with("-dev")
        {
            errors.push(format!(
                "{} does not use an immutable release version",
                plugin.package
            ));
        }
    }
    Ok(errors)
}

fn check(label: &str, okay: bool, detail: String) {
    println!(
        "[{}] {:<28} {}",
        if okay { "ok" } else { "missing" },
        label,
        detail.lines().next().unwrap_or_default()
    );
}

fn tool_version(command: &str, arguments: &[&str]) -> String {
    Command::new(command)
        .args(arguments)
        .output()
        .map(|output| {
            let stderr = String::from_utf8_lossy(&output.stderr);
            let stdout = String::from_utf8_lossy(&output.stdout);
            if stdout.trim().is_empty() {
                stderr.trim().to_owned()
            } else {
                stdout.trim().to_owned()
            }
        })
        .unwrap_or_else(|error| error.to_string())
}

fn java_major_version(version_output: &str) -> Option<u32> {
    let marker = version_output.find("version \"")? + "version \"".len();
    let version = version_output.get(marker..)?.split('"').next()?;
    let first = version.split('.').next()?.parse::<u32>().ok()?;
    if first == 1 {
        version.split('.').nth(1)?.parse().ok()
    } else {
        Some(first)
    }
}

fn command_exists(command: &str) -> bool {
    Command::new(command)
        .arg("--version")
        .stdout(Stdio::null())
        .stderr(Stdio::null())
        .status()
        .is_ok_and(|status| status.success())
}

fn prepare(project: &Project, native_home: &Path, abis: &[AndroidAbi]) -> Result<PathBuf, String> {
    let runtime = resolve_runtime(project, &pam_home()?)?;
    write_runtime_lock(project, &runtime)?;
    let workspace = sync_android_host(project, native_home)?;
    configure_android(project, native_home, &runtime, &workspace, abis)?;
    generate_modules(project, &workspace)?;
    generate_views(project, &workspace)?;
    stage_project(project, &workspace, true)?;
    Ok(workspace)
}

fn sync_android_host(project: &Project, native_home: &Path) -> Result<PathBuf, String> {
    let source = native_home.join("android");
    let destination = project.root.join(".pam-native/android");
    fs::create_dir_all(&destination)
        .map_err(|error| format!("cannot create {}: {error}", destination.display()))?;
    prune_tree(
        &source,
        &destination,
        &[".gradle", "build", ".cxx", "local.properties"],
    )?;
    copy_tree(
        &source,
        &destination,
        &[".gradle", "build", ".cxx", "local.properties"],
    )?;
    Ok(destination)
}

fn prune_tree(source: &Path, destination: &Path, ignored: &[&str]) -> Result<(), String> {
    for entry in fs::read_dir(destination)
        .map_err(|error| format!("cannot read {}: {error}", destination.display()))?
    {
        let entry = entry.map_err(|error| error.to_string())?;
        let name = entry.file_name();
        if ignored.iter().any(|ignored| OsStr::new(ignored) == name) {
            continue;
        }
        let target = entry.path();
        let expected = source.join(&name);
        let file_type = entry
            .file_type()
            .map_err(|error| format!("cannot inspect {}: {error}", target.display()))?;
        if file_type.is_symlink() {
            return Err(format!(
                "refusing symlink in generated Android workspace: {}",
                target.display()
            ));
        }
        if !expected.exists() {
            if file_type.is_dir() {
                fs::remove_dir_all(&target)
                    .map_err(|error| format!("cannot prune {}: {error}", target.display()))?;
            } else {
                fs::remove_file(&target)
                    .map_err(|error| format!("cannot prune {}: {error}", target.display()))?;
            }
            continue;
        }
        let expected_type = expected
            .metadata()
            .map_err(|error| format!("cannot inspect {}: {error}", expected.display()))?;
        if file_type.is_dir() && expected_type.is_dir() {
            prune_tree(&expected, &target, ignored)?;
        } else if file_type.is_dir() != expected_type.is_dir() {
            if file_type.is_dir() {
                fs::remove_dir_all(&target)
                    .map_err(|error| format!("cannot replace {}: {error}", target.display()))?;
            } else {
                fs::remove_file(&target)
                    .map_err(|error| format!("cannot replace {}: {error}", target.display()))?;
            }
        }
    }
    Ok(())
}

fn copy_tree(source: &Path, destination: &Path, ignored: &[&str]) -> Result<(), String> {
    for entry in fs::read_dir(source)
        .map_err(|error| format!("cannot read {}: {error}", source.display()))?
    {
        let entry = entry.map_err(|error| error.to_string())?;
        let name = entry.file_name();
        if ignored.iter().any(|ignored| OsStr::new(ignored) == name) {
            continue;
        }
        let file_type = entry
            .file_type()
            .map_err(|error| format!("cannot inspect {}: {error}", entry.path().display()))?;
        if file_type.is_symlink() {
            return Err(format!(
                "refusing symlink in Pam Native SDK template: {}",
                entry.path().display()
            ));
        }
        let target = destination.join(&name);
        if file_type.is_dir() {
            fs::create_dir_all(&target)
                .map_err(|error| format!("cannot create {}: {error}", target.display()))?;
            copy_tree(&entry.path(), &target, ignored)?;
        } else if file_type.is_file() {
            target
                .parent()
                .map(fs::create_dir_all)
                .transpose()
                .map_err(|error| {
                    format!("cannot create parent for {}: {error}", target.display())
                })?;
            fs::copy(entry.path(), &target)
                .map_err(|error| format!("cannot copy {}: {error}", entry.path().display()))?;
        }
    }
    Ok(())
}

fn configure_android(
    project: &Project,
    native_home: &Path,
    runtime: &ResolvedRuntime,
    workspace: &Path,
    abis: &[AndroidAbi],
) -> Result<(), String> {
    let sdk = android_sdk()?;
    let assets = workspace.join("app/src/main/assets");
    // 32-bit Android runs the native app when the build has a 32-bit ABI.
    // A TV build without one (`--abi arm64-v8a`) still reaches 32-bit TVs
    // through the web build (PamWebActivity), carried as armeabi-v7a and x86.
    let native_32_bit = abis.iter().any(|abi| abi.is_32_bit());
    let web_fallback = if project.manifest.targets_android_tv() && !native_32_bit {
        crate::web_tv::android_fallback(&project.root, &assets)?
    } else {
        crate::web_tv::remove_android_fallback(&assets)?;
        false
    };
    let web_abis = if web_fallback {
        vec![AndroidAbi::ArmV7, AndroidAbi::X86]
    } else {
        Vec::new()
    };
    let mut gradle_abis = display_abis(abis);
    if !web_abis.is_empty() {
        gradle_abis.push(',');
        gradle_abis.push_str(&display_abis(&web_abis));
    }
    write_atomic(
        &workspace.join("local.properties"),
        format!("sdk.dir={}\n", property_value(&sdk.to_string_lossy())).as_bytes(),
    )?;
    let properties = format!(
        "nativeHome={}\nruntimeHome={}\nprojectRoot={}\napplicationId={}\ndebugApplicationIdSuffix={}\ndebugFirebase={}\nbenchmarkApplicationIdSuffix={}\napplicationName={}\nminSdk={}\ntargetSdk={}\nversionCode={}\nversionName={}\nabis={}\nwebAbis={}\n",
        property_value(&native_home.to_string_lossy()),
        property_value(&runtime.root.to_string_lossy()),
        property_value(&project.root.to_string_lossy()),
        project.manifest.application_id,
        project
            .manifest
            .android
            .debug_application_id_suffix
            .as_deref()
            .unwrap_or(""),
        project.manifest.android.debug_firebase,
        project
            .manifest
            .android
            .benchmark_application_id_suffix
            .as_deref()
            .unwrap_or(""),
        property_value(&project.manifest.name),
        project.manifest.android.min_sdk,
        project.manifest.android.target_sdk,
        project.manifest.version_code,
        property_value(&project.manifest.version_name),
        gradle_abis,
        display_abis(&web_abis),
    );
    write_atomic(
        &workspace.join("pam-native.properties"),
        properties.as_bytes(),
    )?;
    project
        .manifest
        .appearance
        .write_android_resources(&workspace.join("app/src/main/res"), write_atomic)?;
    sync_splash_logos(project, &workspace.join("app/src/main/res"))?;
    crate::app_icon::sync_android_icon(
        project.manifest.android.icon.as_ref(),
        project.manifest.android.min_sdk,
        &project.root,
        &workspace.join("app/src/main/res"),
        write_atomic,
    )?;
    write_atomic(
        &workspace.join("app/src/main/res/values/pam_safe_area.xml"),
        safe_area_resources(project.manifest.android.safe_area_bottom_fallback).as_bytes(),
    )?;
    write_atomic(
        &workspace.join("app/src/main/res/values/pam_error_overlay.xml"),
        error_overlay_resources(project.manifest.dev_error_overlay).as_bytes(),
    )?;
    generate_plugin_projects(project, workspace)?;
    write_plugin_lock(project)?;
    write_ios_plugin_plan(project)?;
    write_ios_plugin_package(project, native_home)?;
    let permissions = project
        .plugins
        .iter()
        .flat_map(|plugin| plugin.manifest.android.permissions.iter())
        .chain(project.manifest.android.permissions.iter())
        .cloned()
        .collect::<BTreeSet<_>>()
        .into_iter()
        .collect::<Vec<_>>();
    sync_permissions(
        &workspace.join("app/src/main/AndroidManifest.xml"),
        &permissions,
    )?;
    add_deep_links(
        &workspace.join("app/src/main/AndroidManifest.xml"),
        &project.manifest.android.deep_links,
    )?;
    add_share_targets(
        &workspace.join("app/src/main/AndroidManifest.xml"),
        &android_share_types(project)?,
    )?;
    add_queries(
        &workspace.join("app/src/main/AndroidManifest.xml"),
        &project.manifest.android.queries,
    )?;
    set_screen_orientation(
        &workspace.join("app/src/main/AndroidManifest.xml"),
        android_screen_orientation(&project.manifest.android.orientations),
    )?;
    set_pam_activity_attribute(
        &workspace.join("app/src/main/AndroidManifest.xml"),
        "supportsPictureInPicture",
        project
            .manifest
            .android
            .picture_in_picture
            .then_some("true"),
    )?;
    add_open_scheme_queries(
        &workspace.join("app/src/main/AndroidManifest.xml"),
        &project.manifest.linking.open_schemes,
    )?;
    write_atomic(
        &workspace.join("app/src/main/res/values/pam_linking.xml"),
        linking_resources(&project.manifest.linking.open_schemes).as_bytes(),
    )?;
    configure_android_tv(project, workspace)
}

/// `linking.openSchemes` as the string array SystemModule accepts.
fn linking_resources(schemes: &[String]) -> String {
    let mut items = String::new();
    for scheme in schemes {
        items.push_str(&format!("        <item>{scheme}</item>\n"));
    }
    format!(
        "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<!-- Generated from pam-native.json \"linking.openSchemes\" by the PAM Native CLI. -->\n<resources>\n    <string-array name=\"pam_open_url_schemes\" translatable=\"false\">\n{items}    </string-array>\n</resources>\n"
    )
}

/// One `<queries>` VIEW intent per `linking.openSchemes` entry, so
/// `Linking::canOpen()` sees the apps that handle it on Android 11+.
fn add_open_scheme_queries(manifest: &Path, schemes: &[String]) -> Result<(), String> {
    const START: &str = "        <!-- pam-native:open-schemes:start -->";
    const END: &str = "        <!-- pam-native:open-schemes:end -->";

    let mut contents = fs::read_to_string(manifest)
        .map_err(|error| format!("cannot read {}: {error}", manifest.display()))?;
    if let Some(start) = contents.find(START)
        && let Some(end_offset) = contents[start..].find(END)
    {
        let end = start + end_offset + END.len();
        let trailing = usize::from(contents.as_bytes().get(end) == Some(&b'\n'));
        contents.replace_range(start..end + trailing, "");
    }
    if !schemes.is_empty() {
        let close = contents
            .find("    </queries>")
            .ok_or_else(|| "Android manifest has no queries element".to_owned())?;
        let mut block = format!("{START}\n");
        for scheme in schemes {
            block.push_str(&format!(
                "        <intent>\n            <action android:name=\"android.intent.action.VIEW\" />\n            <data android:scheme=\"{scheme}\" />\n        </intent>\n"
            ));
        }
        block.push_str(END);
        block.push('\n');
        contents.insert_str(close, &block);
    }
    write_atomic(manifest, contents.as_bytes())
}

/// `targets: ["android-tv"]`: the TV launcher entry (LEANBACK_LAUNCHER), a
/// banner, and features that let TVs without a touch screen install the APK.
/// The same APK still runs on phones and tablets.
fn configure_android_tv(project: &Project, workspace: &Path) -> Result<(), String> {
    let tv = &project.manifest.android.tv;
    write_atomic(
        &workspace.join("app/src/main/res/values/pam_tv.xml"),
        format!(
            "<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<resources>\n    <bool name=\"pam_tv_overscan\">{}</bool>\n</resources>\n",
            tv.overscan
        )
        .as_bytes(),
    )?;
    let enabled = project.manifest.targets_android_tv();
    let manifest = workspace.join("app/src/main/AndroidManifest.xml");
    replace_between_markers(
        &manifest,
        "    <!-- pam-native:tv-features:start -->",
        "    <!-- pam-native:tv-features:end -->",
        if enabled {
            "    <uses-feature android:name=\"android.software.leanback\" android:required=\"false\" />\n    <uses-feature android:name=\"android.hardware.touchscreen\" android:required=\"false\" />\n"
        } else {
            ""
        },
    )?;
    replace_between_markers(
        &manifest,
        "            <!-- pam-native:tv-launcher:start -->",
        "            <!-- pam-native:tv-launcher:end -->",
        if enabled {
            "            <intent-filter>\n                <action android:name=\"android.intent.action.MAIN\" />\n                <category android:name=\"android.intent.category.LEANBACK_LAUNCHER\" />\n            </intent-filter>\n"
        } else {
            ""
        },
    )?;
    if let Some(banner) = &tv.banner {
        let source = project.root.join(banner);
        if source.extension() != Some(OsStr::new("png")) || !source.is_file() {
            return Err(format!(
                "android.tv.banner must be a PNG file inside the project: {}",
                source.display()
            ));
        }
        let resources = workspace.join("app/src/main/res");
        let default = resources.join("drawable/pam_tv_banner.xml");
        if default.exists() {
            fs::remove_file(&default)
                .map_err(|error| format!("cannot replace {}: {error}", default.display()))?;
        }
        let destination = resources.join("drawable-xhdpi/pam_tv_banner.png");
        fs::create_dir_all(destination.parent().expect("drawable directory"))
            .map_err(|error| format!("cannot create {}: {error}", destination.display()))?;
        fs::copy(&source, &destination)
            .map_err(|error| format!("cannot copy {}: {error}", source.display()))?;
    }
    Ok(())
}

/// Replaces what lies between two marker lines (kept) with `body`.
fn replace_between_markers(path: &Path, start: &str, end: &str, body: &str) -> Result<(), String> {
    let mut contents = fs::read_to_string(path)
        .map_err(|error| format!("cannot read {}: {error}", path.display()))?;
    let from = contents
        .find(start)
        .ok_or_else(|| format!("{} has no marker {}", path.display(), start.trim()))?
        + start.len();
    let to = contents[from..]
        .find(end)
        .map(|offset| from + offset)
        .ok_or_else(|| format!("{} has no marker {}", path.display(), end.trim()))?;
    contents.replace_range(from..to, &format!("\n{body}"));
    write_atomic(path, contents.as_bytes())
}

fn property_value(value: &str) -> String {
    value
        .replace('\\', "\\\\")
        .replace('\n', "\\n")
        .replace('\r', "\\r")
        .replace('=', "\\=")
        .replace(':', "\\:")
}

const OPTIONAL_ANDROID_PERMISSIONS: &[&str] = &[
    "android.permission.VIBRATE",
    "android.permission.POST_NOTIFICATIONS",
    "android.permission.WAKE_LOCK",
    "android.permission.CAMERA",
    "android.permission.RECORD_AUDIO",
    "android.permission.ACCESS_FINE_LOCATION",
    "android.permission.ACCESS_COARSE_LOCATION",
    "android.permission.READ_CONTACTS",
    "android.permission.READ_EXTERNAL_STORAGE",
    "android.permission.READ_MEDIA_IMAGES",
    "android.permission.READ_MEDIA_VIDEO",
    "android.permission.READ_MEDIA_VISUAL_USER_SELECTED",
];

fn sync_permissions(manifest: &Path, permissions: &[String]) -> Result<(), String> {
    let mut contents = fs::read_to_string(manifest)
        .map_err(|error| format!("cannot read {}: {error}", manifest.display()))?;
    let selected = permissions
        .iter()
        .map(String::as_str)
        .collect::<BTreeSet<_>>();
    for permission in OPTIONAL_ANDROID_PERMISSIONS {
        if selected.contains(permission) {
            continue;
        }
        contents = contents.replace(
            &format!("    <uses-permission android:name=\"{permission}\" />\n"),
            "",
        );
    }
    if !selected.contains("android.permission.READ_EXTERNAL_STORAGE") {
        contents = contents.replace(
            "    <uses-permission\n        android:name=\"android.permission.READ_EXTERNAL_STORAGE\"\n        android:maxSdkVersion=\"32\" />\n",
            "",
        );
    }
    let marker = "    <application";
    let position = contents
        .find(marker)
        .ok_or_else(|| "Android manifest has no application element".to_owned())?;
    let mut declarations = String::new();
    for permission in permissions {
        if !contents.contains(&format!("android:name=\"{permission}\"")) {
            declarations.push_str(&android_permission_declaration(permission));
        }
    }
    contents.insert_str(position, &declarations);
    write_atomic(manifest, contents.as_bytes())
}

/// Legacy storage permissions are only meaningful on the Android versions that
/// still enforce them, so PAM caps them instead of granting broad access on
/// modern devices.
fn android_permission_declaration(permission: &str) -> String {
    let max_sdk = match permission {
        "android.permission.WRITE_EXTERNAL_STORAGE" => Some(28),
        "android.permission.BLUETOOTH" | "android.permission.BLUETOOTH_ADMIN" => Some(30),
        _ => None,
    };
    match max_sdk {
        Some(version) => format!(
            "    <uses-permission\n        android:name=\"{permission}\"\n        android:maxSdkVersion=\"{version}\" />\n"
        ),
        None => format!("    <uses-permission android:name=\"{permission}\" />\n"),
    }
}

fn add_deep_links(manifest: &Path, links: &[AndroidDeepLink]) -> Result<(), String> {
    const START: &str = "            <!-- pam-native:deep-links:start -->";
    const END: &str = "            <!-- pam-native:deep-links:end -->";

    let mut contents = fs::read_to_string(manifest)
        .map_err(|error| format!("cannot read {}: {error}", manifest.display()))?;
    if let Some(start) = contents.find(START)
        && let Some(end_offset) = contents[start..].find(END)
    {
        let end = start + end_offset + END.len();
        let trailing = usize::from(contents.as_bytes().get(end) == Some(&b'\n'));
        contents.replace_range(start..end + trailing, "");
    }
    if links.is_empty() {
        return write_atomic(manifest, contents.as_bytes());
    }
    let activity = contents
        .find("<activity\n            android:name=\".PamActivity\"")
        .ok_or_else(|| "Android manifest has no PamActivity element".to_owned())?;
    let close = contents[activity..]
        .find("        </activity>")
        .map(|offset| activity + offset)
        .ok_or_else(|| "PamActivity element is not closed".to_owned())?;
    let mut filters = String::new();
    filters.push_str(START);
    filters.push('\n');
    for link in links {
        filters.push_str("            <intent-filter");
        if link.auto_verify {
            filters.push_str(" android:autoVerify=\"true\"");
        }
        filters.push_str(">\n");
        filters
            .push_str("                <action android:name=\"android.intent.action.VIEW\" />\n");
        filters.push_str(
            "                <category android:name=\"android.intent.category.DEFAULT\" />\n",
        );
        filters.push_str(
            "                <category android:name=\"android.intent.category.BROWSABLE\" />\n",
        );
        filters.push_str("                <data android:scheme=\"");
        filters.push_str(&link.scheme);
        filters.push('"');
        if let Some(host) = &link.host {
            filters.push_str(" android:host=\"");
            filters.push_str(host);
            filters.push('"');
        }
        if let Some(path) = &link.path_prefix {
            filters.push_str(" android:pathPrefix=\"");
            filters.push_str(path);
            filters.push('"');
        }
        filters.push_str(" />\n");
        filters.push_str("            </intent-filter>\n");
    }
    filters.push_str(END);
    filters.push('\n');
    contents.insert_str(close, &filters);
    write_atomic(manifest, contents.as_bytes())
}

fn add_share_targets(
    manifest: &Path,
    share_types: &[plugin_share::ShareType],
) -> Result<(), String> {
    const START: &str = "            <!-- pam-native:share-targets:start -->";
    const END: &str = "            <!-- pam-native:share-targets:end -->";

    let mut contents = fs::read_to_string(manifest)
        .map_err(|error| format!("cannot read {}: {error}", manifest.display()))?;
    let start = contents
        .find(START)
        .ok_or_else(|| "Android manifest has no share-target start marker".to_owned())?;
    let end_offset = contents[start..]
        .find(END)
        .ok_or_else(|| "Android manifest has no share-target end marker".to_owned())?;
    let end = start + end_offset + END.len();
    let mut filters = String::new();
    filters.push_str(START);
    filters.push('\n');
    filters.push_str(&plugin_share::android_intent_filters(
        share_types,
        "            ",
    ));
    filters.push_str(END);
    contents.replace_range(start..end, &filters);
    write_atomic(manifest, contents.as_bytes())
}

/// `android.queries` between the `<queries>` markers of the manifest.
fn add_queries(manifest: &Path, queries: &AndroidQueries) -> Result<(), String> {
    let mut body = String::new();
    for package in &queries.packages {
        body.push_str(&format!("        <package android:name=\"{package}\" />\n"));
    }
    for intent in &queries.intents {
        body.push_str("        <intent>\n");
        body.push_str(&format!(
            "            <action android:name=\"{}\" />\n",
            intent.action
        ));
        if intent.scheme.is_some() || intent.mime_type.is_some() {
            body.push_str("            <data");
            if let Some(scheme) = &intent.scheme {
                body.push_str(&format!(" android:scheme=\"{scheme}\""));
            }
            if let Some(mime_type) = &intent.mime_type {
                body.push_str(&format!(" android:mimeType=\"{mime_type}\""));
            }
            body.push_str(" />\n");
        }
        body.push_str("        </intent>\n");
    }
    replace_between_markers(
        manifest,
        "        <!-- pam-native:queries:start -->",
        "        <!-- pam-native:queries:end -->",
        &body,
    )
}

/// Sets (or clears) `android:screenOrientation` on the PamActivity element.
/// Optional screen features a locked orientation would otherwise make Google
/// Play require (a `screenOrientation` implies `android.hardware.screen.*`).
const OPTIONAL_SCREEN_FEATURES: &str = "    <uses-feature android:name=\"android.hardware.screen.portrait\" android:required=\"false\" />\n    <uses-feature android:name=\"android.hardware.screen.landscape\" android:required=\"false\" />\n";

fn set_screen_orientation(manifest: &Path, orientation: Option<&str>) -> Result<(), String> {
    set_pam_activity_attribute(manifest, "screenOrientation", orientation)?;
    let mut contents = fs::read_to_string(manifest)
        .map_err(|error| format!("cannot read {}: {error}", manifest.display()))?;
    let declared = contents.contains(OPTIONAL_SCREEN_FEATURES);
    if orientation.is_some() && !declared {
        let application = contents
            .find("    <application")
            .ok_or_else(|| "Android manifest has no application element".to_owned())?;
        contents.insert_str(application, OPTIONAL_SCREEN_FEATURES);
    } else if orientation.is_none() && declared {
        contents = contents.replacen(OPTIONAL_SCREEN_FEATURES, "", 1);
    } else {
        return Ok(());
    }
    write_atomic(manifest, contents.as_bytes())
}

/// Sets (or clears, with `None`) one `android:` attribute of PamActivity.
fn set_pam_activity_attribute(
    manifest: &Path,
    name: &str,
    value: Option<&str>,
) -> Result<(), String> {
    const NAME: &str = "<activity\n            android:name=\".PamActivity\"\n";
    let mut contents = fs::read_to_string(manifest)
        .map_err(|error| format!("cannot read {}: {error}", manifest.display()))?;
    let activity = contents
        .find(NAME)
        .ok_or_else(|| "Android manifest has no PamActivity element".to_owned())?
        + NAME.len();
    let open_end = contents[activity..]
        .find('>')
        .map(|offset| activity + offset)
        .ok_or_else(|| "PamActivity element is not closed".to_owned())?;
    let prefix = format!("            android:{name}=\"");
    if let Some(offset) = contents[activity..open_end].find(&prefix) {
        let start = activity + offset;
        let end = contents[start..]
            .find('\n')
            .map(|offset| start + offset + 1)
            .ok_or_else(|| "PamActivity element is not closed".to_owned())?;
        contents.replace_range(start..end, "");
    }
    if let Some(value) = value {
        contents.insert_str(activity, &format!("{prefix}{value}\"\n"));
    }
    write_atomic(manifest, contents.as_bytes())
}

fn generate_plugin_projects(project: &Project, workspace: &Path) -> Result<(), String> {
    let plugins_directory = workspace.join("pam-plugins");
    if plugins_directory.exists() {
        fs::remove_dir_all(&plugins_directory).map_err(|error| {
            format!(
                "cannot clean generated plugin projects {}: {error}",
                plugins_directory.display()
            )
        })?;
    }
    fs::create_dir_all(&plugins_directory).map_err(|error| {
        format!(
            "cannot create generated plugin projects {}: {error}",
            plugins_directory.display()
        )
    })?;

    let android_plugins = project
        .plugins
        .iter()
        .filter(|plugin| has_android_payload(&plugin.manifest))
        .collect::<Vec<_>>();
    let repositories = android_plugins
        .iter()
        .flat_map(|plugin| plugin.manifest.android.repositories.iter())
        .collect::<BTreeSet<_>>();
    let mut properties = format!(
        "plugin.count={}\nrepository.count={}\n",
        android_plugins.len(),
        repositories.len()
    );
    for (index, repository) in repositories.iter().enumerate() {
        properties.push_str(&format!(
            "repository.{index}={}\n",
            property_value(repository)
        ));
    }

    for (index, plugin) in android_plugins.iter().enumerate() {
        let module_name = format!(":pam-plugin-{index}");
        let module_directory = plugins_directory.join(format!("plugin-{index}"));
        fs::create_dir_all(module_directory.join("src/main")).map_err(|error| {
            format!(
                "cannot create generated project for {}: {error}",
                plugin.package
            )
        })?;
        let generated_manifest = module_directory.join("src/main/AndroidManifest.xml");
        write_atomic(
            &generated_manifest,
            b"<?xml version=\"1.0\" encoding=\"utf-8\"?>\n<manifest />\n",
        )?;
        let namespace = plugin
            .manifest
            .android
            .namespace
            .clone()
            .unwrap_or_else(|| generated_namespace(index, &plugin.package));
        let build_script = plugin_build_script(plugin, &namespace, &generated_manifest)?;
        write_atomic(
            &module_directory.join("build.gradle.kts"),
            build_script.as_bytes(),
        )?;
        properties.push_str(&format!(
            "plugin.{index}.module={}\nplugin.{index}.dir={}\nplugin.{index}.package={}\n",
            property_value(&module_name),
            property_value(&module_directory.to_string_lossy()),
            property_value(&plugin.package),
        ));
    }

    write_atomic(
        &workspace.join("pam-plugins.properties"),
        properties.as_bytes(),
    )
}

fn has_android_payload(manifest: &PluginManifest) -> bool {
    !manifest.modules.is_empty()
        || !manifest.views.is_empty()
        || !manifest.android.permissions.is_empty()
        || !manifest.android.repositories.is_empty()
        || !manifest.android.dependencies.is_empty()
        || !manifest.android.local_aars.is_empty()
        || !manifest.android.source_dirs.is_empty()
        || !manifest.android.resource_dirs.is_empty()
        || !manifest.android.asset_dirs.is_empty()
        || !manifest.android.jni_lib_dirs.is_empty()
        || manifest.android.manifest.is_some()
        || manifest.android.consumer_rules.is_some()
}

fn generated_namespace(index: usize, package: &str) -> String {
    let package = package
        .bytes()
        .map(|byte| {
            if byte.is_ascii_alphanumeric() {
                char::from(byte)
            } else {
                '_'
            }
        })
        .collect::<String>();
    format!("dev.pam.generated.plugin{index}.{package}")
}

fn plugin_build_script(
    plugin: &NativePlugin,
    namespace: &str,
    generated_manifest: &Path,
) -> Result<String, String> {
    let android = &plugin.manifest.android;
    let manifest = match &android.manifest {
        Some(path) => canonical_plugin_path(plugin, path)?,
        None => generated_manifest.to_path_buf(),
    };
    let mut source = format!(
        "plugins {{\n    id(\"com.android.library\")\n}}\n\n\
         android {{\n    namespace = {}\n    compileSdk = 36\n\n\
         \x20   defaultConfig {{\n        minSdk = {}\n",
        kotlin_string(namespace),
        android.min_sdk,
    );
    if let Some(rules) = &android.consumer_rules {
        source.push_str(&format!(
            "        consumerProguardFiles({})\n",
            kotlin_string(&canonical_plugin_path(plugin, rules)?.to_string_lossy())
        ));
    }
    source.push_str(
        "    }\n\n    compileOptions {\n        sourceCompatibility = JavaVersion.VERSION_17\n\
         \x20       targetCompatibility = JavaVersion.VERSION_17\n    }\n\n\
         \x20   sourceSets {\n        getByName(\"main\") {\n",
    );
    source.push_str(&format!(
        "            manifest.srcFile({})\n",
        kotlin_string(&manifest.to_string_lossy())
    ));
    append_source_directories(&mut source, "java", plugin, &android.source_dirs, false)?;
    append_source_directories(&mut source, "res", plugin, &android.resource_dirs, false)?;
    append_source_directories(&mut source, "assets", plugin, &android.asset_dirs, false)?;
    append_source_directories(&mut source, "jniLibs", plugin, &android.jni_lib_dirs, false)?;
    if !android.source_dirs.is_empty() {
        let values = android
            .source_dirs
            .iter()
            .map(|path| {
                canonical_plugin_path(plugin, path)
                    .map(|path| kotlin_string(&path.to_string_lossy()))
            })
            .collect::<Result<Vec<_>, _>>()?
            .join(", ");
        source.push_str(&format!(
            "            kotlin.directories.addAll(listOf({values}))\n"
        ));
    }
    source.push_str(
        "        }\n    }\n\n    lint {\n        abortOnError = true\n\
         \x20       warningsAsErrors = true\n        disable += setOf(\n\
         \x20           \"AndroidGradlePluginVersion\",\n            \"GradleDependency\",\n\
         \x20       )\n    }\n}\n\n\
         dependencies {\n    api(project(\":plugin-api\"))\n",
    );
    for dependency in &android.dependencies {
        source.push_str(&format!(
            "    implementation({})\n",
            kotlin_string(dependency)
        ));
    }
    for aar in &android.local_aars {
        let resolved = canonical_plugin_path(plugin, aar)?;
        if resolved.extension() != Some(OsStr::new("aar")) || !resolved.is_file() {
            return Err(format!(
                "plugin {} local AAR {} must point to an .aar file",
                plugin.package,
                aar.display()
            ));
        }
        source.push_str(&format!(
            "    implementation(files({}))\n",
            kotlin_string(&resolved.to_string_lossy())
        ));
    }
    source.push_str("}\n");
    Ok(source)
}

fn append_source_directories(
    output: &mut String,
    kind: &str,
    plugin: &NativePlugin,
    paths: &[PathBuf],
    allow_files: bool,
) -> Result<(), String> {
    if paths.is_empty() {
        return Ok(());
    }
    let values = paths
        .iter()
        .map(|path| {
            let resolved = canonical_plugin_path(plugin, path)?;
            if !allow_files && !resolved.is_dir() {
                return Err(format!(
                    "plugin {} {} path {} must be a directory",
                    plugin.package,
                    kind,
                    path.display()
                ));
            }
            Ok(kotlin_string(&resolved.to_string_lossy()))
        })
        .collect::<Result<Vec<_>, String>>()?
        .join(", ");
    output.push_str(&format!(
        "            {kind}.directories.addAll(listOf({values}))\n"
    ));
    Ok(())
}

fn canonical_plugin_path(plugin: &NativePlugin, path: &Path) -> Result<PathBuf, String> {
    let resolved = fs::canonicalize(plugin.root.join(path)).map_err(|error| {
        format!(
            "plugin {} path {} cannot be resolved: {error}",
            plugin.package,
            path.display()
        )
    })?;
    if !resolved.starts_with(&plugin.root) {
        return Err(format!(
            "plugin {} path {} escapes its Composer package",
            plugin.package,
            path.display()
        ));
    }
    Ok(resolved)
}

fn kotlin_string(value: &str) -> String {
    format!(
        "\"{}\"",
        value
            .replace('\\', "\\\\")
            .replace('"', "\\\"")
            .replace('$', "\\$")
            .replace('\n', "\\n")
            .replace('\r', "\\r")
    )
}

fn write_plugin_lock(project: &Project) -> Result<(), String> {
    let entries = project
        .plugins
        .iter()
        .map(|plugin| PluginLockEntry {
            package: &plugin.package,
            package_version: &plugin.package_version,
            descriptor_sha256: &plugin.descriptor_digest,
            idl_sha256: plugin.idl_digest.as_deref(),
            php_provider: plugin.manifest.php.provider.as_deref(),
            modules: plugin
                .manifest
                .modules
                .iter()
                .map(|module| module.name.as_str())
                .collect(),
            views: plugin
                .manifest
                .views
                .iter()
                .map(|view| view.name.as_str())
                .collect(),
            android_dependencies: plugin
                .manifest
                .android
                .dependencies
                .iter()
                .map(String::as_str)
                .collect(),
            ios_minimum_version: &plugin.manifest.ios.minimum_version,
            ios_source_directories: plugin
                .manifest
                .ios
                .source_dirs
                .iter()
                .map(PathBuf::as_path)
                .collect(),
            ios_resource_directories: plugin
                .manifest
                .ios
                .resource_dirs
                .iter()
                .map(PathBuf::as_path)
                .collect(),
            ios_swift_packages: plugin
                .manifest
                .ios
                .swift_packages
                .iter()
                .map(|package| package.url.as_str())
                .collect(),
            ios_frameworks: plugin
                .manifest
                .ios
                .frameworks
                .iter()
                .map(String::as_str)
                .collect(),
            ios_extensions: plugin
                .manifest
                .ios
                .extensions
                .iter()
                .map(|extension| extension.name.as_str())
                .collect(),
        })
        .collect();
    let pam_native_version = installed_pam_native_version(&project.root)?;
    let lock = PluginLock {
        version: PLUGIN_LOCK_VERSION,
        protocol: PLUGIN_PROTOCOL_VERSION,
        pam_native: &pam_native_version,
        plugins: entries,
    };
    let bytes = serde_json::to_vec_pretty(&lock)
        .map_err(|error| format!("cannot encode plugin lock: {error}"))?;
    let target = project.root.join(".pam-native/plugins.lock.json");
    let mut bytes = bytes;
    bytes.push(b'\n');
    write_atomic(&target, &bytes)
}

fn write_ios_plugin_plan(project: &Project) -> Result<(), String> {
    let plugins = project
        .plugins
        .iter()
        .filter(|plugin| has_ios_payload(&plugin.manifest))
        .map(|plugin| {
            let ios = &plugin.manifest.ios;
            let source_dirs = canonical_plugin_paths(plugin, &ios.source_dirs)?;
            let resource_dirs = canonical_plugin_paths(plugin, &ios.resource_dirs)?;
            let entitlements = ios
                .entitlements
                .as_ref()
                .map(|path| canonical_plugin_path(plugin, path))
                .transpose()?;
            let info_plist = ios
                .info_plist
                .as_ref()
                .map(|path| canonical_plugin_path(plugin, path))
                .transpose()?;
            let extensions = ios
                .extensions
                .iter()
                .map(|extension| {
                    Ok(serde_json::json!({
                        "kind": extension.kind,
                        "name": extension.name,
                        "bundleSuffix": extension.bundle_suffix,
                        "sourceDirs": canonical_plugin_paths(plugin, &extension.source_dirs)?,
                        "resourceDirs": canonical_plugin_paths(plugin, &extension.resource_dirs)?,
                        "entitlements": extension.entitlements.as_ref()
                            .map(|path| canonical_plugin_path(plugin, path)).transpose()?,
                        "infoPlist": extension.info_plist.as_ref()
                            .map(|path| canonical_plugin_path(plugin, path)).transpose()?,
                    }))
                })
                .collect::<Result<Vec<serde_json::Value>, String>>()?;
            Ok(serde_json::json!({
                "package": plugin.package,
                "packageVersion": plugin.package_version,
                "descriptorSha256": plugin.descriptor_digest,
                "minimumVersion": ios.minimum_version,
                "sourceDirs": source_dirs,
                "resourceDirs": resource_dirs,
                "swiftPackages": ios.swift_packages,
                "frameworks": ios.frameworks,
                "usageDescriptions": ios.usage_descriptions,
                "entitlements": entitlements,
                "infoPlist": info_plist,
                "extensions": extensions,
                "modules": plugin.manifest.modules.iter().filter_map(|binding| {
                    binding.ios_class.as_ref().map(|class| serde_json::json!({
                        "name": binding.name,
                        "class": class,
                    }))
                }).collect::<Vec<_>>(),
                "views": plugin.manifest.views.iter().filter_map(|binding| {
                    binding.ios_class.as_ref().map(|class| serde_json::json!({
                        "name": binding.name,
                        "class": class,
                    }))
                }).collect::<Vec<_>>(),
            }))
        })
        .collect::<Result<Vec<serde_json::Value>, String>>()?;
    let plan = serde_json::json!({
        "version": 1,
        "protocol": PLUGIN_PROTOCOL_VERSION,
        "applicationId": project.manifest.application_id,
        "plugins": plugins,
    });
    let mut bytes = serde_json::to_vec_pretty(&plan)
        .map_err(|error| format!("cannot encode iOS plugin plan: {error}"))?;
    bytes.push(b'\n');
    write_atomic(&project.root.join(".pam-native/ios/plugins.json"), &bytes)
}

fn canonical_plugin_paths(
    plugin: &NativePlugin,
    paths: &[PathBuf],
) -> Result<Vec<PathBuf>, String> {
    paths
        .iter()
        .map(|path| canonical_plugin_path(plugin, path))
        .collect()
}

fn has_ios_payload(manifest: &PluginManifest) -> bool {
    manifest
        .modules
        .iter()
        .any(|binding| binding.ios_class.is_some())
        || manifest
            .views
            .iter()
            .any(|binding| binding.ios_class.is_some())
        || !manifest.ios.source_dirs.is_empty()
        || !manifest.ios.resource_dirs.is_empty()
        || !manifest.ios.swift_packages.is_empty()
        || !manifest.ios.frameworks.is_empty()
        || !manifest.ios.usage_descriptions.is_empty()
        || manifest.ios.entitlements.is_some()
        || manifest.ios.info_plist.is_some()
        || !manifest.ios.extensions.is_empty()
}

fn write_ios_plugin_package(project: &Project, native_home: &Path) -> Result<(), String> {
    let package_root = project.root.join(".pam-native/ios/PamNativePlugins");
    if package_root.exists() {
        fs::remove_dir_all(&package_root).map_err(|error| {
            format!(
                "cannot clean generated iOS plugin package {}: {error}",
                package_root.display()
            )
        })?;
    }
    fs::create_dir_all(package_root.join("Sources/PamNativePlugins"))
        .map_err(|error| format!("cannot create generated iOS package: {error}"))?;

    let plugins = project
        .plugins
        .iter()
        .filter(|plugin| has_ios_payload(&plugin.manifest))
        .collect::<Vec<_>>();
    let firebase_config = ios_firebase_config(&project.root);
    let firebase_package = ios_firebase_swift_package();
    let mut package_dependencies = BTreeMap::<String, &PluginSwiftPackage>::new();
    let mut target_names = Vec::new();
    let mut targets = String::new();
    let mut registry_imports = String::from("import PamNative\n");
    let mut module_entries = Vec::new();
    let mut view_entries = Vec::new();

    for (index, plugin) in plugins.iter().enumerate() {
        let target = swift_target_name(index, &plugin.package);
        target_names.push(target.clone());
        registry_imports.push_str(&format!("import {target}\n"));
        for binding in &plugin.manifest.modules {
            if let Some(class) = &binding.ios_class {
                module_entries.push(format!(
                    "            {}: {}(),",
                    swift_string(&binding.name),
                    swift_class_reference(class)
                ));
            }
        }
        for binding in &plugin.manifest.views {
            if let Some(class) = &binding.ios_class {
                view_entries.push(format!(
                    "            {}: {}(),",
                    swift_string(&binding.name),
                    swift_class_reference(class)
                ));
            }
        }
        let target_root = package_root.join("Sources").join(&target);
        fs::create_dir_all(&target_root)
            .map_err(|error| format!("cannot create Swift target {target}: {error}"))?;
        for source in &plugin.manifest.ios.source_dirs {
            copy_tree(&canonical_plugin_path(plugin, source)?, &target_root, &[])?;
        }
        let resources_root = target_root.join("Resources");
        for resources in &plugin.manifest.ios.resource_dirs {
            fs::create_dir_all(&resources_root)
                .map_err(|error| format!("cannot create Swift resources: {error}"))?;
            copy_tree(
                &canonical_plugin_path(plugin, resources)?,
                &resources_root,
                &[],
            )?;
        }
        if plugin.manifest.ios.source_dirs.is_empty() {
            write_atomic(
                &target_root.join("GeneratedPlugin.swift"),
                format!("public enum {target}Plugin {{}}\n").as_bytes(),
            )?;
        }

        let mut dependencies = vec![".product(name: \"PamNative\", package: \"ios\")".to_owned()];
        for package in &plugin.manifest.ios.swift_packages {
            let identity = swift_package_identity(&package.url)?;
            if let Some(existing) = package_dependencies.get(&package.url) {
                if existing.requirement.kind != package.requirement.kind
                    || existing.requirement.value != package.requirement.value
                {
                    return Err(format!(
                        "Swift package {} has conflicting requirements across plugins",
                        package.url
                    ));
                }
            } else {
                package_dependencies.insert(package.url.clone(), package);
            }
            for product in &package.products {
                dependencies.push(format!(
                    ".product(name: {}, package: {})",
                    swift_string(product),
                    swift_string(&identity)
                ));
            }
        }
        let frameworks = plugin
            .manifest
            .ios
            .frameworks
            .iter()
            .map(|framework| format!(".linkedFramework({})", swift_string(framework)))
            .collect::<Vec<_>>();
        targets.push_str(&format!(
            "        .target(\n            name: {},\n            dependencies: [{}],\n            path: {},{}{}\n        ),\n",
            swift_string(&target),
            dependencies.join(", "),
            swift_string(&format!("Sources/{target}")),
            if plugin.manifest.ios.resource_dirs.is_empty() {
                ""
            } else {
                "\n            resources: [.process(\"Resources\")],"
            },
            if frameworks.is_empty() {
                String::new()
            } else {
                format!("\n            linkerSettings: [{}],", frameworks.join(", "))
            },
        ));
    }

    let aggregate_target_dependencies = target_names
        .iter()
        .map(|target| swift_string(target))
        .collect::<Vec<_>>()
        .join(", ");
    let mut aggregate_dependencies = if aggregate_target_dependencies.is_empty() {
        ".product(name: \"PamNative\", package: \"ios\")".to_owned()
    } else {
        format!(".product(name: \"PamNative\", package: \"ios\"), {aggregate_target_dependencies}")
    };
    // GoogleService-Info.plist turns on Firebase Messaging like
    // google-services.json does on Android: the aggregate target compiles the
    // FCM token bridge and bundles the plist it configures Firebase from.
    let mut aggregate_resources = "";
    let mut registry_install = "";
    if let Some(config) = &firebase_config {
        package_dependencies
            .entry(firebase_package.url.clone())
            .or_insert(&firebase_package);
        let identity = swift_package_identity(&firebase_package.url)?;
        for product in &firebase_package.products {
            aggregate_dependencies.push_str(&format!(
                ", .product(name: {}, package: {})",
                swift_string(product),
                swift_string(&identity)
            ));
        }
        let sources = package_root.join("Sources/PamNativePlugins");
        fs::copy(config, sources.join("GoogleService-Info.plist"))
            .map_err(|error| format!("cannot bundle {} for iOS: {error}", config.display()))?;
        let bridge = native_home.join(IOS_FIREBASE_BRIDGE);
        fs::copy(&bridge, sources.join("PamFirebaseMessaging.swift"))
            .map_err(|error| format!("cannot stage {}: {error}", bridge.display()))?;
        aggregate_resources = "\n            resources: [.copy(\"GoogleService-Info.plist\")],";
        registry_install = "PamFirebaseMessaging.install()\n        return ";
    }
    let swift_dictionary = |entries: &[String]| {
        if entries.is_empty() {
            "[:]".to_owned()
        } else {
            format!("[\n{}\n        ]", entries.join("\n"))
        }
    };
    let registry = format!(
        "{}\npublic enum PamNativePluginRegistry {{\n    public static func modules() -> [String: NativeModule] {{\n        {}{}\n    }}\n\n    public static func views() -> [String: NativeViewFactory] {{\n        {}\n    }}\n}}\n",
        registry_imports,
        registry_install,
        swift_dictionary(&module_entries),
        swift_dictionary(&view_entries),
    );
    write_atomic(
        &package_root.join("Sources/PamNativePlugins/PamNativePlugins.swift"),
        registry.as_bytes(),
    )?;
    targets.push_str(&format!(
        "        .target(\n            name: \"PamNativePlugins\",\n            dependencies: [{aggregate_dependencies}],\n            path: \"Sources/PamNativePlugins\",{aggregate_resources}\n        ),\n"
    ));
    let external_dependencies = package_dependencies
        .values()
        .map(|package| swift_package_declaration(package))
        .collect::<Result<Vec<_>, _>>()?;
    let pam_native_path = native_home.join("ios");
    let manifest = format!(
        "// swift-tools-version: 5.9\n\nimport PackageDescription\n\nlet package = Package(\n    name: \"PamNativePlugins\",\n    platforms: [.iOS({}), .tvOS(\"15.0\")],\n    products: [.library(name: \"PamNativePlugins\", targets: [\"PamNativePlugins\"])],\n    dependencies: [\n        .package(path: {}),{}\n    ],\n    targets: [\n{}    ]\n)\n",
        swift_string(&project.manifest.ios.minimum_version),
        swift_string(&pam_native_path.to_string_lossy()),
        if external_dependencies.is_empty() {
            String::new()
        } else {
            format!("\n        {},", external_dependencies.join(",\n        "))
        },
        targets,
    );
    write_atomic(&package_root.join("Package.swift"), manifest.as_bytes())
}

/// Firebase Messaging bridge compiled into the generated plugin package
/// (path inside the staged native SDK).
const IOS_FIREBASE_BRIDGE: &str = "ios/Firebase/PamFirebaseMessaging.swift";

/// `GoogleService-Info.plist` that turns on FCM tokens on iOS, looked up like
/// Android's google-services.json (`.pam/` first, then the project root).
fn ios_firebase_config(root: &Path) -> Option<PathBuf> {
    [
        root.join(".pam/GoogleService-Info.plist"),
        root.join("GoogleService-Info.plist"),
    ]
    .into_iter()
    .find(|path| path.is_file())
}

/// Firebase SDK pinned like the pam-native-firebase plugin, so both resolve
/// to one package when an app uses both.
fn ios_firebase_swift_package() -> PluginSwiftPackage {
    PluginSwiftPackage {
        url: "https://github.com/firebase/firebase-ios-sdk.git".to_owned(),
        requirement: PluginSwiftPackageRequirement {
            kind: SwiftPackageRequirementKind::Exact,
            value: "12.17.0".to_owned(),
        },
        products: vec!["FirebaseCore".to_owned(), "FirebaseMessaging".to_owned()],
    }
}

fn swift_target_name(index: usize, package: &str) -> String {
    let name = package
        .split(|character: char| !character.is_ascii_alphanumeric())
        .filter(|part| !part.is_empty())
        .map(|part| {
            let mut characters = part.chars();
            characters
                .next()
                .map(|first| first.to_ascii_uppercase().to_string() + characters.as_str())
                .unwrap_or_default()
        })
        .collect::<String>();
    format!("PamPlugin{index}{name}")
}

fn swift_package_identity(url: &str) -> Result<String, String> {
    url.rsplit('/')
        .next()
        .and_then(|name| name.strip_suffix(".git"))
        .filter(|name| !name.is_empty())
        .map(str::to_ascii_lowercase)
        .ok_or_else(|| format!("cannot derive Swift package identity from {url}"))
}

fn swift_class_reference(value: &str) -> &str {
    value.rsplit('.').next().unwrap_or(value)
}

fn swift_package_declaration(package: &PluginSwiftPackage) -> Result<String, String> {
    let url = swift_string(&package.url);
    let value = swift_string(&package.requirement.value);
    match package.requirement.kind {
        SwiftPackageRequirementKind::Exact => Ok(format!(".package(url: {url}, exact: {value})")),
        SwiftPackageRequirementKind::From => Ok(format!(".package(url: {url}, from: {value})")),
        SwiftPackageRequirementKind::Branch => Ok(format!(".package(url: {url}, branch: {value})")),
        SwiftPackageRequirementKind::Revision => {
            Ok(format!(".package(url: {url}, revision: {value})"))
        }
        SwiftPackageRequirementKind::UpToNextMinor => Ok(format!(
            ".package(url: {url}, .upToNextMinor(from: {value}))"
        )),
    }
}

fn swift_string(value: &str) -> String {
    format!(
        "\"{}\"",
        value
            .replace('\\', "\\\\")
            .replace('"', "\\\"")
            .replace('\n', "\\n")
            .replace('\r', "\\r")
    )
}

fn generate_typed_contracts(project: &Project) -> Result<(), String> {
    let configuration = project.root.join("pam-native.contracts.php");
    if !configuration.is_file() {
        return Ok(());
    }
    let generator = project.root.join("vendor/bin/pam-native-contracts");
    if !generator.is_file() {
        return Err(format!(
            "{} exists but {} is missing; run `pam composer install`",
            configuration.display(),
            generator.display()
        ));
    }
    let status = Command::new("php")
        .arg(&generator)
        .current_dir(&project.root)
        .status()
        .map_err(|error| format!("cannot start typed contract generator: {error}"))?;
    if !status.success() {
        return Err(format!("typed contract generator exited with {status}"));
    }
    Ok(())
}

fn generate_modules(project: &Project, workspace: &Path) -> Result<(), String> {
    let target =
        workspace.join("app/src/main/java/dev/pam/nativeapp/modules/GeneratedPamModules.kt");
    let mut source = String::from(
        "package dev.pam.nativeapp.modules\n\nimport android.content.Context\n\n\
         /** Generated by `pam mobile codegen`. */\nobject GeneratedPamModules {\n\
         \x20   // Only constructs plugin modules; opt-in APIs (media3 UnstableApi) stay inside each plugin.\n\
         \x20   @android.annotation.SuppressLint(\"UnsafeOptInUsageError\")\n\
         \x20   fun create(context: Context): Map<String, NativeModule> = buildMap {\n",
    );
    for module in project.manifest.modules.iter().chain(
        project
            .plugins
            .iter()
            .flat_map(|plugin| plugin.manifest.modules.iter()),
    ) {
        source.push_str(&format!(
            "        put({:?}, {}(context))\n",
            module.name, module.class
        ));
    }
    if project.manifest.modules.is_empty()
        && project
            .plugins
            .iter()
            .all(|plugin| plugin.manifest.modules.is_empty())
    {
        source.push_str("        context.applicationContext\n");
    }
    source.push_str("    }\n}\n");
    write_atomic(&target, source.as_bytes())
}

fn generate_views(project: &Project, workspace: &Path) -> Result<(), String> {
    let target = workspace.join("app/src/main/java/dev/pam/nativeapp/views/GeneratedPamViews.kt");
    let mut source = String::from(
        "package dev.pam.nativeapp.views\n\nimport android.content.Context\n\n\
         /** Generated by `pam mobile codegen`. */\nobject GeneratedPamViews {\n\
         \x20   fun create(context: Context): Map<String, NativeViewFactory> = buildMap {\n",
    );
    for view in project.manifest.views.iter().chain(
        project
            .plugins
            .iter()
            .flat_map(|plugin| plugin.manifest.views.iter()),
    ) {
        source.push_str(&format!(
            "        put({:?}, {}(context))\n",
            view.name, view.class
        ));
    }
    if project.manifest.views.is_empty()
        && project
            .plugins
            .iter()
            .all(|plugin| plugin.manifest.views.is_empty())
    {
        source.push_str("        context.applicationContext\n");
    }
    source.push_str("    }\n}\n");
    write_atomic(&target, source.as_bytes())
}

fn stage_project(project: &Project, workspace: &Path, precompile: bool) -> Result<(), String> {
    stage_android_bundle(project, workspace, precompile, |_| Ok(()))
}

/// Stages the bundle tree under `assets/pam`, lets `inspect` read the full
/// tree (hot reload encodes it), then moves its PHP code into the single
/// `PNB1` pack the Android host installs from (see [`write_bundle_pack`]).
fn stage_android_bundle(
    project: &Project,
    workspace: &Path,
    precompile: bool,
    inspect: impl FnOnce(&Path) -> Result<(), String>,
) -> Result<(), String> {
    let assets = workspace.join("app/src/main/assets");
    let destination = assets.join("pam");
    stage_project_at(project, &destination, precompile)?;
    inspect(&destination)?;
    // 1.14 hosts installed from a per-file listing; the pack replaces it.
    let legacy_listing = assets.join("pam-files.txt");
    if legacy_listing.exists() {
        fs::remove_file(&legacy_listing)
            .map_err(|error| format!("cannot remove {}: {error}", legacy_listing.display()))?;
    }
    write_bundle_pack(&destination, &assets.join(ANDROID_BUNDLE_PACK))
}

const ANDROID_BUNDLE_PACK: &str = "pam-bundle.pnb";

/// Bundle files the Android host may read straight from the APK
/// (`asset://`, fonts, `Files.copyAsset`) stay plain assets; PHP code and
/// the prebuilt component cache go into the pack.
fn packed_bundle_path(relative: &str) -> bool {
    relative.starts_with("pam-prebuilt/")
        || relative.ends_with(".php")
        || relative.ends_with(".pam")
}

/// Uncompressed bytes per independently deflated pack chunk.
const BUNDLE_PACK_CHUNK_BYTES: usize = 512 * 1024;

/// Writes the `PNB1` pack: `PNB1`, little-endian u32 index length, the UTF-8
/// index, then raw-deflate chunks. Index lines: `<sha256> <size> a <path>`
/// (plain APK asset `pam/<path>`), `c <compressed> <uncompressed>` (starts a
/// chunk) and `<sha256> <size> p <path>` (a file of the current chunk, in
/// order). Packed files are removed from `root`: the APK carries the PHP code
/// as one asset (stored, since its chunks are already compressed) that the
/// host installs with parallel workers instead of one AssetManager open per
/// file.
fn write_bundle_pack(root: &Path, target: &Path) -> Result<(), String> {
    let mut plain = String::new();
    let mut chunks = String::new();
    let mut data = Vec::new();
    let mut chunk_index = String::new();
    let mut chunk = Vec::new();
    let mut packed = Vec::new();
    let flush =
        |chunk: &mut Vec<u8>, chunk_index: &mut String, chunks: &mut String, data: &mut Vec<u8>| {
            if chunk.is_empty() {
                return;
            }
            let compressed = miniz_oxide::deflate::compress_to_vec(chunk, 9);
            chunks.push_str(&format!("c {} {}\n", compressed.len(), chunk.len()));
            chunks.push_str(chunk_index);
            data.extend_from_slice(&compressed);
            chunk.clear();
            chunk_index.clear();
        };
    for file in files_in(root)? {
        let relative = file
            .strip_prefix(root)
            .map_err(|error| error.to_string())?
            .to_string_lossy()
            .replace('\\', "/");
        let contents =
            fs::read(&file).map_err(|error| format!("cannot read {}: {error}", file.display()))?;
        let digest = Sha256::digest(&contents);
        if packed_bundle_path(&relative) {
            chunk_index.push_str(&format!("{digest:x} {} p {relative}\n", contents.len()));
            chunk.extend_from_slice(&contents);
            packed.push(file);
            if chunk.len() >= BUNDLE_PACK_CHUNK_BYTES {
                flush(&mut chunk, &mut chunk_index, &mut chunks, &mut data);
            }
        } else {
            plain.push_str(&format!("{digest:x} {} a {relative}\n", contents.len()));
        }
    }
    flush(&mut chunk, &mut chunk_index, &mut chunks, &mut data);
    let index = plain + &chunks;
    let index_length =
        u32::try_from(index.len()).map_err(|_| "bundle pack index is too large".to_owned())?;
    let mut pack = Vec::with_capacity(8 + index.len() + data.len());
    pack.extend_from_slice(b"PNB1");
    pack.extend_from_slice(&index_length.to_le_bytes());
    pack.extend_from_slice(index.as_bytes());
    pack.extend_from_slice(&data);
    write_atomic(target, &pack)?;
    for file in packed {
        fs::remove_file(&file)
            .map_err(|error| format!("cannot remove {}: {error}", file.display()))?;
    }
    remove_empty_directories(root)
}

fn remove_empty_directories(directory: &Path) -> Result<(), String> {
    for entry in fs::read_dir(directory)
        .map_err(|error| format!("cannot read {}: {error}", directory.display()))?
    {
        let entry = entry.map_err(|error| error.to_string())?;
        if entry
            .file_type()
            .map_err(|error| error.to_string())?
            .is_dir()
        {
            let path = entry.path();
            remove_empty_directories(&path)?;
            if fs::read_dir(&path)
                .map_err(|error| error.to_string())?
                .next()
                .is_none()
            {
                fs::remove_dir(&path)
                    .map_err(|error| format!("cannot remove {}: {error}", path.display()))?;
            }
        }
    }
    Ok(())
}

/// The host PHP used for build-time steps: PAM_NATIVE_PHP, PAM_PHP, `pam`, then `php`.
pub(crate) fn host_php() -> String {
    std::env::var("PAM_NATIVE_PHP")
        .ok()
        .filter(|value| !value.is_empty())
        .or_else(|| {
            std::env::var("PAM_PHP")
                .ok()
                .filter(|value| !value.is_empty())
        })
        .unwrap_or_else(|| {
            if command_exists("pam") {
                "pam".to_owned()
            } else {
                "php".to_owned()
            }
        })
}

/// A command for the host PHP that precompiles and audits components. PAM
/// runs package executables with `PHP_INI_SCAN_DIR=""` so its own ini never
/// reaches another PHP; a distribution PHP then skips its `conf.d` and loses
/// every shared extension, tokenizer included ("Call to undefined function
/// token_get_all"). The host PHP gets its own configuration back.
pub(crate) fn php_command(php: &str) -> Command {
    php_command_with_scan_dir(php, std::env::var_os("PHP_INI_SCAN_DIR"))
}

fn php_command_with_scan_dir(php: &str, scan_dir: Option<std::ffi::OsString>) -> Command {
    let mut command = Command::new(php);
    if scan_dir.is_some_and(|value| value.is_empty()) {
        command.env_remove("PHP_INI_SCAN_DIR");
    }
    command
}

pub(crate) fn host_php_command() -> Command {
    php_command(&host_php())
}

const TV_AUDIT: &str = "require 'vendor/autoload.php';\n\
    $audit = 'Pam\\\\Native\\\\Tooling\\\\TvAudit';\n\
    if (!class_exists($audit)) { exit(0); }\n\
    exit($audit::run(getcwd()));\n";

/// Warns, without failing the build, about elements a TV remote cannot reach
/// (touch-only gestures with no press, key handler or focus stop) when the
/// app targets android-tv.
fn audit_tv_reachability(destination: &Path) {
    if !destination.join("vendor/autoload.php").is_file() {
        return;
    }
    match host_php_command()
        .arg("-r")
        .arg(TV_AUDIT)
        .current_dir(destination)
        .env_remove("PAM_NATIVE_MODE")
        .env_remove("PAM_NATIVE_STRICT")
        .status()
    {
        Ok(status) if status.success() => {}
        Ok(status) => eprintln!("PAM Native warning: the TV reachability audit stopped ({status})"),
        Err(error) => {
            eprintln!("PAM Native warning: cannot run the TV reachability audit: {error}")
        }
    }
}

const RUNTIME_EXTENSION_AUDIT: &str = "require 'vendor/autoload.php';\n\
    $audit = 'Pam\\\\Native\\\\Tooling\\\\MobileRuntimeAudit';\n\
    if (!class_exists($audit)) { exit(0); }\n\
    exit($audit::run(getcwd(), (string) getenv('PAM_NATIVE_RUNTIME_EXTENSIONS')));\n";

/// Warns, without failing the build, about functions and classes of PHP
/// extensions the Android/iOS runtime does not compile (intl, iconv, gd...).
/// ext-mbstring is covered by the SDK polyfill. See
/// docs/platform-runtime.md#php-extensions.
fn audit_runtime_extensions(project: &Project, destination: &Path) {
    if !destination.join("vendor/autoload.php").is_file() {
        return;
    }
    let extensions = pam_home()
        .and_then(|home| resolve_runtime(project, &home))
        .map(|runtime| runtime.release.extensions.join(","))
        .unwrap_or_default();
    match host_php_command()
        .arg("-r")
        .arg(RUNTIME_EXTENSION_AUDIT)
        .current_dir(destination)
        .env("PAM_NATIVE_RUNTIME_EXTENSIONS", extensions)
        .env_remove("PAM_NATIVE_MODE")
        .env_remove("PAM_NATIVE_STRICT")
        .status()
    {
        Ok(status) if status.success() => {}
        Ok(status) => {
            eprintln!("PAM Native warning: the mobile PHP extension audit stopped ({status})")
        }
        Err(error) => {
            eprintln!("PAM Native warning: cannot run the mobile PHP extension audit: {error}")
        }
    }
}

/// Compiles the bundle's `.pam` components on the build host into the
/// relocatable cache the runtime loads at boot (`pam-prebuilt/components`),
/// so the first launch after an install or update compiles nothing.
fn prebuild_components(destination: &Path) -> Result<(), String> {
    if !destination.join("src").is_dir()
        || !destination.join("composer.json").is_file()
        || !destination.join("vendor/autoload.php").is_file()
    {
        return Ok(());
    }
    let php = host_php();
    // Strict validation only rejects code (PAM2104/PAM2105): the compiled
    // output is the same, and the runtime accepts a strict-validated cache in
    // every mode. Release and benchmark devices run strict, so a lenient cache
    // would be ignored there and every component recompiled on the phone.
    let strict = run_component_prebuild(&php, destination, true)?;
    if strict.success() {
        return Ok(());
    }
    if RELEASE_STAGING.load(Ordering::Relaxed) {
        return Err(format!(
            "precompiling PAM components in strict mode failed ({strict}); release builds run \
             strict, so these components would abort the app at boot (see the PAM210x errors above)"
        ));
    }
    eprintln!(
        "PAM Native warning: components fail strict validation (see above). This debug build \
         precompiles them leniently; a release build of the same code fails."
    );
    let status = run_component_prebuild(&php, destination, false)?;
    if !status.success() {
        return Err(format!("precompiling PAM components failed ({status})"));
    }
    Ok(())
}

/// Whether the bundle being staged ships in a release or benchmark build,
/// whose devices compile components in strict production mode.
static RELEASE_STAGING: AtomicBool = AtomicBool::new(false);

fn set_release_staging(release: bool) {
    RELEASE_STAGING.store(release, Ordering::Relaxed);
}

fn run_component_prebuild(
    php: &str,
    destination: &Path,
    strict: bool,
) -> Result<ExitStatus, String> {
    let script = "require 'vendor/autoload.php';\n\
        $compiler = 'Pam\\\\Native\\\\Internal\\\\PamPhpCompiler';\n\
        if (!class_exists($compiler) || !method_exists($compiler, 'prebuild')) { exit(0); }\n\
        $count = $compiler::prebuild(getcwd(), getcwd().'/src');\n\
        fwrite(STDOUT, \"Precompiled {$count} PAM components\\n\");\n";
    let mut command = php_command(php);
    command
        .arg("-r")
        .arg(script)
        .current_dir(destination)
        .env_remove("PAM_NATIVE_MODE");
    if strict {
        command.env("PAM_NATIVE_STRICT", "1");
    } else {
        command.env_remove("PAM_NATIVE_STRICT");
    }
    command
        .status()
        .map_err(|error| format!("cannot start {php} to precompile PAM components: {error}"))
}

fn stage_project_at(project: &Project, destination: &Path, precompile: bool) -> Result<(), String> {
    if destination.exists() {
        fs::remove_dir_all(destination)
            .map_err(|error| format!("cannot clean {}: {error}", destination.display()))?;
    }
    fs::create_dir_all(destination)
        .map_err(|error| format!("cannot create {}: {error}", destination.display()))?;
    let mut budget = CopyBudget::default();
    let exclusions = read_bundle_exclusions(&project.root)?;
    copy_project_files(
        &project.root,
        &project.root,
        destination,
        &mut budget,
        &exclusions,
    )?;
    if project.manifest.entry != Path::new("index.php") {
        let entry = project.manifest.entry.to_string_lossy().replace('\\', "/");
        if entry.contains('\'') {
            return Err("mobile entry cannot contain a single quote".to_owned());
        }
        write_atomic(
            &destination.join("index.php"),
            format!("<?php\n\ndeclare(strict_types=1);\n\nrequire __DIR__.'/{entry}';\n")
                .as_bytes(),
        )?;
    }
    if precompile {
        prebuild_components(destination)?;
        audit_runtime_extensions(project, destination);
        if project.manifest.targets_android_tv() {
            audit_tv_reachability(destination);
        }
    }
    prune_build_tooling(destination)?;
    let version = directory_digest(destination)?;
    write_atomic(
        &destination.join("manifest.sha256"),
        format!("{version}\n").as_bytes(),
    )
}

#[derive(Default)]
struct CopyBudget {
    files: usize,
    bytes: u64,
}

fn copy_project_files(
    root: &Path,
    current: &Path,
    destination: &Path,
    budget: &mut CopyBudget,
    exclusions: &[PathBuf],
) -> Result<(), String> {
    let mut entries = fs::read_dir(current)
        .map_err(|error| format!("cannot read {}: {error}", current.display()))?
        .collect::<Result<Vec<_>, _>>()
        .map_err(|error| error.to_string())?;
    entries.sort_by_key(|entry| entry.file_name());
    for entry in entries {
        let relative = entry
            .path()
            .strip_prefix(root)
            .map_err(|error| error.to_string())?
            .to_path_buf();
        if ignored_project_path(&relative)
            || exclusions.iter().any(|path| relative.starts_with(path))
        {
            continue;
        }
        let file_type = entry
            .file_type()
            .map_err(|error| format!("cannot inspect {}: {error}", entry.path().display()))?;
        if file_type.is_symlink() {
            return Err(format!(
                "mobile application bundles cannot contain symlinks: {}",
                relative.display()
            ));
        }
        let target = destination.join(&relative);
        if file_type.is_dir() {
            fs::create_dir_all(&target)
                .map_err(|error| format!("cannot create {}: {error}", target.display()))?;
            copy_project_files(root, &entry.path(), destination, budget, exclusions)?;
        } else if file_type.is_file() {
            let bytes = entry.metadata().map_err(|error| error.to_string())?.len();
            budget.files += 1;
            budget.bytes = budget.bytes.saturating_add(bytes);
            if budget.files > MAX_PROJECT_FILES
                || bytes > MAX_FILE_BYTES
                || budget.bytes > MAX_PROJECT_BYTES
            {
                return Err(
                    "mobile application exceeds the safe bundle file or size limits".to_owned(),
                );
            }
            target
                .parent()
                .map(fs::create_dir_all)
                .transpose()
                .map_err(|error| {
                    format!("cannot create parent for {}: {error}", target.display())
                })?;
            fs::copy(entry.path(), &target)
                .map_err(|error| format!("cannot copy {}: {error}", relative.display()))?;
        }
    }
    Ok(())
}

/// Exact project-relative files/directories; deliberately not gitignore globs.
fn read_bundle_exclusions(root: &Path) -> Result<Vec<PathBuf>, String> {
    let file = root.join(".pamignore");
    let source = match fs::read_to_string(&file) {
        Ok(source) => source,
        Err(error) if error.kind() == std::io::ErrorKind::NotFound => return Ok(Vec::new()),
        Err(error) => return Err(format!("cannot read {}: {error}", file.display())),
    };
    parse_bundle_exclusions(&source)
}

fn parse_bundle_exclusions(source: &str) -> Result<Vec<PathBuf>, String> {
    source
        .lines()
        .map(str::trim)
        .filter(|line| !line.is_empty() && !line.starts_with('#'))
        .map(|line| {
            let path = PathBuf::from(line.trim_end_matches('/'));
            if path.as_os_str().is_empty()
                || line.contains(['*', '?', '!', ':', '\\'])
                || path
                    .components()
                    .any(|part| !matches!(part, Component::Normal(_)))
            {
                return Err(format!(
                    "invalid .pamignore path: {line}; use exact project-relative paths"
                ));
            }
            Ok(path)
        })
        .collect()
}

/// The SDK's build-time audits (`Pam\Native\Tooling`) run from the staged
/// tree above; no device process loads them, so they leave the bundle.
fn prune_build_tooling(destination: &Path) -> Result<(), String> {
    let tooling = destination.join("vendor/pushinbr/pam-native/packages/native/src/Tooling");
    if tooling.is_dir() {
        fs::remove_dir_all(&tooling)
            .map_err(|error| format!("cannot remove {}: {error}", tooling.display()))?;
    }
    Ok(())
}

fn ignored_project_path(path: &Path) -> bool {
    let components = path
        .components()
        .filter_map(|component| match component {
            Component::Normal(value) => value.to_str(),
            _ => None,
        })
        .collect::<Vec<_>>();
    let Some(first) = components.first().copied() else {
        return false;
    };

    crate::bundle_paths::is_sdk_host_material(path)
        || first.starts_with('.')
        || components
            .iter()
            .any(|component| component.starts_with('.'))
        || components.contains(&"__pycache__")
        || matches!(
            path.extension().and_then(OsStr::to_str),
            Some("pyc" | "pyo")
        )
        || components
            .iter()
            .any(|component| matches!(*component, "node_modules" | "target" | "dist" | "build"))
        || components
            .iter()
            .skip(1)
            .any(|component| *component == "vendor")
}

fn directory_digest(root: &Path) -> Result<String, String> {
    let mut files = files_in(root)?;
    files.retain(|file| file.file_name() != Some(OsStr::new("manifest.sha256")));
    let mut digest = Sha256::new();
    for file in files {
        let relative = file
            .strip_prefix(root)
            .map_err(|error| error.to_string())?
            .to_string_lossy()
            .replace('\\', "/");
        digest.update(relative.as_bytes());
        digest.update([0]);
        let mut input = fs::File::open(&file)
            .map_err(|error| format!("cannot read {}: {error}", file.display()))?;
        let mut buffer = [0_u8; 8192];
        loop {
            let read = input.read(&mut buffer).map_err(|error| error.to_string())?;
            if read == 0 {
                break;
            }
            digest.update(&buffer[..read]);
        }
    }
    Ok(format!("{:x}", digest.finalize()))
}

fn files_in(root: &Path) -> Result<Vec<PathBuf>, String> {
    fn visit(root: &Path, files: &mut Vec<PathBuf>) -> Result<(), String> {
        for entry in fs::read_dir(root)
            .map_err(|error| format!("cannot read {}: {error}", root.display()))?
        {
            let entry = entry.map_err(|error| error.to_string())?;
            if entry
                .file_type()
                .map_err(|error| error.to_string())?
                .is_dir()
            {
                visit(&entry.path(), files)?;
            } else {
                files.push(entry.path());
            }
        }
        Ok(())
    }
    let mut files = Vec::new();
    visit(root, &mut files)?;
    files.sort_by(|left, right| {
        left.strip_prefix(root)
            .unwrap_or(left)
            .cmp(right.strip_prefix(root).unwrap_or(right))
    });
    Ok(files)
}

struct BuiltApk {
    project: Project,
    path: PathBuf,
    mode: BuildMode,
    installable: bool,
}

fn build_intermediate(options: MobileOptions, installable: bool) -> Result<BuiltApk, String> {
    let project = load_project(&options.project)?;
    set_release_staging(options.mode == BuildMode::Release);
    if options.mode == BuildMode::Debug {
        ensure_isolated_debug_application_id(&project)?;
    }
    let abis = effective_abis(&project, &options.abis);
    repair_android(&options.project, &abis)?;
    let native_home = native_home()?;
    let runtime = resolve_runtime(&project, &pam_home()?)?;
    install_android_packages(&project, &runtime, false)?;
    if let Some(abi) = missing_runtime_abis(&runtime.root, &abis).first() {
        return Err(missing_runtime_message(
            &runtime.release.php_version,
            *abi,
            &format!(
                " (expected {}; build it with `runtime-builder/android/build.sh --php {} {}`)",
                runtime.root.join(abi.android()).display(),
                project.manifest.runtime.php,
                abi.android()
            ),
        ));
    }
    let workspace = prepare(&project, &native_home, &abis)?;
    for abi in &abis {
        build_engine(&native_home, *abi)?;
    }
    let gradlew = workspace.join("gradlew");
    let status = gradle_status_with_retry(|| {
        let mut command = Command::new(&gradlew);
        command
            .arg(format!(":app:{}", options.mode.gradle_task(installable)))
            .arg("--stacktrace")
            .env("GRADLE_USER_HOME", android_gradle_user_home(&project.root))
            .current_dir(&workspace);
        command
    })
    .map_err(|error| format!("cannot start Gradle: {error}"))?;
    if !status.success() {
        return Err(format!("Gradle exited with status {status}"));
    }
    let output_directory = workspace
        .join("app/build/outputs/apk")
        .join(options.mode.directory(installable));
    let variant = options.mode.directory(installable);
    let signed_apk = output_directory.join(format!("app-{variant}.apk"));
    let unsigned_apk = output_directory.join(format!("app-{variant}-unsigned.apk"));
    let apk = if signed_apk.is_file() {
        signed_apk
    } else if unsigned_apk.is_file() {
        unsigned_apk
    } else {
        return Err(format!(
            "Gradle did not produce an APK in {}",
            output_directory.display()
        ));
    };
    println!("Built {}", apk.display());
    Ok(BuiltApk {
        project,
        path: apk,
        mode: options.mode,
        installable,
    })
}

fn android_gradle_user_home(project_root: &Path) -> PathBuf {
    std::env::var_os("PAM_NATIVE_GRADLE_HOME")
        .or_else(|| std::env::var_os("GRADLE_USER_HOME"))
        .map(PathBuf::from)
        .or_else(|| {
            std::env::var_os("XDG_CACHE_HOME")
                .filter(|path| !path.is_empty())
                .map(PathBuf::from)
                .filter(|cache| cache.is_absolute())
                .map(|cache| cache.join("pam-native/gradle"))
        })
        .or_else(|| {
            std::env::var_os("HOME")
                .filter(|path| !path.is_empty())
                .map(PathBuf::from)
                .filter(|home| home.is_absolute())
                .map(|home| home.join(".cache/pam-native/gradle"))
        })
        .unwrap_or_else(|| project_root.join(".pam-native/gradle-home"))
}

fn android_artifact_stem(project: &Project) -> String {
    project
        .manifest
        .name
        .to_ascii_lowercase()
        .chars()
        .map(|character| {
            if character.is_ascii_alphanumeric() {
                character
            } else {
                '-'
            }
        })
        .collect::<String>()
        .trim_matches('-')
        .to_owned()
}

fn persist_built_apk(mut built: BuiltApk) -> Result<BuiltApk, String> {
    let output = built.project.root.join("dist");
    fs::create_dir_all(&output)
        .map_err(|error| format!("cannot create {}: {error}", output.display()))?;
    let destination = output.join(format!(
        "{}-{}-android-{}.apk",
        android_artifact_stem(&built.project),
        built.project.manifest.version_name,
        built.mode.artifact_label(built.installable)
    ));
    fs::copy(&built.path, &destination)
        .map_err(|error| format!("cannot copy {}: {error}", destination.display()))?;
    write_artifact_checksum(&destination)?;
    built.path = destination;
    Ok(built)
}

fn build(options: MobileOptions, installable: bool) -> Result<BuiltApk, String> {
    let project_root = options.project.clone();
    with_android_build_cleanup(&project_root, || {
        persist_built_apk(build_intermediate(options, installable)?)
    })
}

fn package_android(options: MobileOptions) -> Result<u8, String> {
    let project_root = options.project.clone();
    with_android_build_cleanup(&project_root, || package_android_intermediate(options))
}

/// Whether a failed Gradle run hit a transient repository error (Maven
/// Central rate limits and server errors, timeouts) rather than a build error.
fn transient_repository_error(output: &str) -> bool {
    [
        "status code 429 from server",
        "Too Many Requests",
        "Read timed out",
        "Connect timed out",
    ]
    .iter()
    .any(|needle| output.contains(needle))
        || (500..600).any(|code| output.contains(&format!("status code {code} from server")))
}

/// Runs Gradle, streaming its output, and retries (up to three times, 20 s
/// apart and growing) only when it failed on a transient repository error: a
/// first build downloads hundreds of artifacts and Maven Central answers 429
/// under load. Build and test failures are returned at once.
fn gradle_status_with_retry(
    mut command: impl FnMut() -> Command,
) -> std::io::Result<std::process::ExitStatus> {
    use std::io::{BufRead, BufReader, Write};
    use std::sync::{Arc, Mutex};
    const TAIL_BYTES: usize = 256 * 1024;
    let mut attempt = 1;
    loop {
        let mut child = command()
            .stdout(std::process::Stdio::piped())
            .stderr(std::process::Stdio::piped())
            .spawn()?;
        let tail = Arc::new(Mutex::new(String::new()));
        let pump = |stream: Box<dyn std::io::Read + Send>, to_stderr: bool| {
            let tail = Arc::clone(&tail);
            std::thread::spawn(move || {
                for line in BufReader::new(stream).lines().map_while(Result::ok) {
                    if to_stderr {
                        let _ = writeln!(std::io::stderr(), "{line}");
                    } else {
                        let _ = writeln!(std::io::stdout(), "{line}");
                    }
                    let mut tail = tail.lock().unwrap_or_else(|poison| poison.into_inner());
                    tail.push_str(&line);
                    tail.push('\n');
                    if tail.len() > TAIL_BYTES {
                        let cut = tail.len() - TAIL_BYTES;
                        let cut = (cut..tail.len())
                            .find(|index| tail.is_char_boundary(*index))
                            .unwrap_or(0);
                        tail.drain(..cut);
                    }
                }
            })
        };
        let out = child
            .stdout
            .take()
            .map(|stream| pump(Box::new(stream), false));
        let err = child
            .stderr
            .take()
            .map(|stream| pump(Box::new(stream), true));
        let status = child.wait()?;
        for handle in [out, err].into_iter().flatten() {
            let _ = handle.join();
        }
        let transient =
            transient_repository_error(&tail.lock().unwrap_or_else(|poison| poison.into_inner()));
        if status.success() || attempt == 4 || !transient {
            return Ok(status);
        }
        let wait = 20 * attempt;
        eprintln!(
            "Transient repository error (Maven 429 or timeout); retrying Gradle in {wait} s ({attempt} of 3)."
        );
        std::thread::sleep(std::time::Duration::from_secs(wait));
        attempt += 1;
    }
}

fn package_android_intermediate(options: MobileOptions) -> Result<u8, String> {
    let signing_project = load_project(&options.project)?;
    validate_android_signing(&signing_project)?;
    let built = build_intermediate(options, false)?;
    let workspace = built.project.root.join(".pam-native/android");
    let gradlew = workspace.join("gradlew");
    let status = gradle_status_with_retry(|| {
        let mut command = Command::new(&gradlew);
        command
            .args([":app:bundleRelease", "--stacktrace"])
            .env(
                "GRADLE_USER_HOME",
                android_gradle_user_home(&built.project.root),
            )
            .current_dir(&workspace);
        command
    })
    .map_err(|error| format!("cannot create Android App Bundle: {error}"))?;
    if !status.success() {
        return Err(format!("Android App Bundle failed with {status}"));
    }
    let source = workspace.join("app/build/outputs/bundle/release/app-release.aab");
    if !source.is_file() {
        return Err(format!("Gradle did not produce {}", source.display()));
    }
    let output = built.project.root.join("dist");
    fs::create_dir_all(&output)
        .map_err(|error| format!("cannot create {}: {error}", output.display()))?;
    let name = android_artifact_stem(&built.project);
    let destination = output.join(format!(
        "{}-{}-android.aab",
        name, built.project.manifest.version_name
    ));
    fs::copy(&source, &destination)
        .map_err(|error| format!("cannot copy {}: {error}", destination.display()))?;
    write_artifact_checksum(&destination)?;
    let apk_destination = output.join(format!(
        "{}-{}-android.apk",
        name, built.project.manifest.version_name
    ));
    fs::copy(&built.path, &apk_destination)
        .map_err(|error| format!("cannot copy {}: {error}", apk_destination.display()))?;
    write_artifact_checksum(&apk_destination)?;
    let metadata = serde_json::json!({
        "schemaVersion": 1,
        "platform": 1,
        "applicationId": built.project.manifest.application_id,
        "versionCode": built.project.manifest.version_code,
        "versionName": built.project.manifest.version_name,
        "runtime": built.project.manifest.runtime.php,
        "artifacts": [
            destination.file_name().unwrap_or_default().to_string_lossy(),
            apk_destination.file_name().unwrap_or_default().to_string_lossy()
        ]
    });
    let metadata_path = output.join("android-release.json");
    let mut metadata_bytes = serde_json::to_vec_pretty(&metadata)
        .map_err(|error| format!("cannot serialize Android release metadata: {error}"))?;
    metadata_bytes.push(b'\n');
    write_atomic(&metadata_path, &metadata_bytes)?;
    println!("Packaged {}", destination.display());
    println!("Packaged {}", apk_destination.display());
    println!("Metadata {}", metadata_path.display());
    Ok(0)
}

fn release(options: ReleaseOptions) -> Result<u8, String> {
    if doctor(options.project.clone())? != 0 {
        return Err("release stopped because PAM Native doctor failed".to_owned());
    }
    if doctor_plugins(options.project.clone())? != 0 {
        return Err("release stopped because plugin certification failed".to_owned());
    }
    match options.platform {
        ReleasePlatform::Android => package_android(MobileOptions {
            project: options.project,
            mode: BuildMode::Release,
            abis: default_abis(),
        }),
        ReleasePlatform::Ios => package_ios(options.project),
        ReleasePlatform::All => {
            if !cfg!(target_os = "macos") {
                return Err(
                    "--platform all requires macOS because iOS packaging uses Xcode".to_owned(),
                );
            }
            package_android(MobileOptions {
                project: options.project.clone(),
                mode: BuildMode::Release,
                abis: default_abis(),
            })?;
            package_ios(options.project)
        }
    }
}

fn certify(options: ReleaseOptions) -> Result<u8, String> {
    let project = load_project(&options.project)?;
    println!(
        "PAM Native production certification: {}",
        project.manifest.name
    );
    if doctor(options.project.clone())? != 0 {
        return Err("production certification stopped because PAM Native doctor failed".to_owned());
    }
    if doctor_plugins(options.project.clone())? != 0 {
        return Err(
            "production certification stopped because plugin certification failed".to_owned(),
        );
    }
    let audit = audit_mobile(MobileAuditOptions {
        project: options.project.clone(),
        json: false,
        deny: MobileAuditSeverity::High,
    })?;
    if audit != 0 {
        return Err("production certification stopped because the security audit found a high-severity issue".to_owned());
    }
    generate_typed_contracts(&project)?;
    match options.platform {
        ReleasePlatform::Android => {
            build(
                MobileOptions {
                    project: options.project,
                    mode: BuildMode::Release,
                    abis: default_abis(),
                },
                false,
            )?;
        }
        ReleasePlatform::Ios => {
            build_ios(options.project, true)?;
        }
        ReleasePlatform::All => {
            if !cfg!(target_os = "macos") {
                return Err(
                    "--platform all requires macOS; use --platform android on this host".to_owned(),
                );
            }
            build(
                MobileOptions {
                    project: options.project.clone(),
                    mode: BuildMode::Release,
                    abis: default_abis(),
                },
                false,
            )?;
            build_ios(options.project, true)?;
        }
    }
    println!("PAM Native production certification passed.");
    Ok(0)
}

fn write_artifact_checksum(path: &Path) -> Result<(), String> {
    let bytes =
        fs::read(path).map_err(|error| format!("cannot hash {}: {error}", path.display()))?;
    let checksum = format!(
        "{:x}  {}\n",
        Sha256::digest(bytes),
        path.file_name().unwrap_or_default().to_string_lossy()
    );
    let extension = format!(
        "{}.sha256",
        path.extension().unwrap_or_default().to_string_lossy()
    );
    fs::write(path.with_extension(extension), checksum)
        .map_err(|error| format!("cannot write package checksum: {error}"))
}

fn signing_status(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    match validate_android_signing(&project) {
        Ok(()) => {
            println!(
                "Android release signing is configured for {}.",
                project.manifest.name
            );
            Ok(0)
        }
        Err(error) => {
            println!("{error}");
            Ok(1)
        }
    }
}

fn validate_android_signing(project: &Project) -> Result<(), String> {
    let required = [
        "PAM_ANDROID_KEYSTORE",
        "PAM_ANDROID_KEY_ALIAS",
        "PAM_ANDROID_KEYSTORE_PASSWORD",
        "PAM_ANDROID_KEY_PASSWORD",
    ];
    let missing = required
        .into_iter()
        .filter(|name| std::env::var_os(name).is_none_or(|value| value.is_empty()))
        .collect::<Vec<_>>();
    if !missing.is_empty() {
        return Err(format!(
            "Android release signing is not configured for {}. Set: {}. PAM never writes signing passwords into the project.",
            project.manifest.name,
            missing.join(", ")
        ));
    }
    let keystore = PathBuf::from(std::env::var_os("PAM_ANDROID_KEYSTORE").unwrap_or_default());
    if !keystore.is_file() {
        return Err(format!(
            "Android keystore does not exist: {}",
            keystore.display()
        ));
    }
    Ok(())
}

fn benchmark(project_path: PathBuf) -> Result<u8, String> {
    run_android_performance_suite(
        project_path,
        "dev.pam.nativeapp.benchmark.PamNativeBenchmark",
        "Benchmark",
    )
}

fn baseline_profile(project_path: PathBuf) -> Result<u8, String> {
    run_android_performance_suite(
        project_path,
        "dev.pam.nativeapp.benchmark.BaselineProfileGenerator",
        "Baseline Profile",
    )
}

fn toggle_devtools(project_path: PathBuf) -> Result<u8, String> {
    let (root, manifest) = load_project_manifest(&project_path)?;
    let application_id = debug_application_id_for(&root, &manifest);
    let running = Command::new("adb")
        .args(["shell", "pidof", &application_id])
        .output()
        .map_err(|error| format!("cannot query Android device: {error}"))?;
    if !running.status.success() || running.stdout.is_empty() {
        return Err(format!(
            "{application_id} is not running; start it with `pam mobile dev {}` first",
            root.display()
        ));
    }
    command_status(
        "adb",
        &[
            "shell",
            "am",
            "broadcast",
            "-a",
            "dev.pam.nativeapp.action.TOGGLE_DEVTOOLS",
            "-p",
            &application_id,
        ],
    )?;
    println!("Toggled Pam Native DevTools in {application_id}");
    Ok(0)
}

fn adb_for(device: Option<&str>) -> Command {
    let mut command = Command::new("adb");
    if let Some(serial) = device {
        command.args(["-s", serial]);
    }
    command
}

fn capture_android_diagnostics(options: NativeDiagnosticsOptions) -> Result<u8, String> {
    const MAX_SNAPSHOT_BYTES: usize = 64 * 1024;
    const ATTEMPTS: usize = 30;

    let (root, manifest) = load_project_manifest(&options.project)?;
    let application_id = debug_application_id_for(&root, &manifest);
    let running = adb_for(options.device.as_deref())
        .args(["shell", "pidof", &application_id])
        .output()
        .map_err(|error| format!("cannot query Android device: {error}"))?;
    if !running.status.success() || running.stdout.is_empty() {
        return Err(format!(
            "{application_id} is not running; start it with `pam dev` first"
        ));
    }
    let request_id = diagnostic_request_id(&root);
    let file = format!("cache/pam-diagnostics-{request_id}.json");
    let broadcast = adb_for(options.device.as_deref())
        .args([
            "shell",
            "am",
            "broadcast",
            "-a",
            "dev.pam.nativeapp.action.CAPTURE_DIAGNOSTICS",
            "-p",
            &application_id,
            "--es",
            "requestId",
            &request_id,
        ])
        .status()
        .map_err(|error| format!("cannot request Native diagnostics through adb: {error}"))?;
    if !broadcast.success() {
        return Err("adb could not request Native diagnostics from the selected device".to_owned());
    }

    let mut snapshot = None;
    for _ in 0..ATTEMPTS {
        let output = adb_for(options.device.as_deref())
            .args(["exec-out", "run-as", &application_id, "cat", &file])
            .output()
            .map_err(|error| format!("cannot read Native diagnostics through adb: {error}"))?;
        if output.status.success() && !output.stdout.is_empty() {
            snapshot = Some(output.stdout);
            break;
        }
        std::thread::sleep(Duration::from_millis(50));
    }
    let _ = adb_for(options.device.as_deref())
        .args(["shell", "run-as", &application_id, "rm", "-f", &file])
        .status();
    let snapshot = snapshot.ok_or_else(|| {
        "Native diagnostic snapshot was not published; restart the debug app and retry".to_owned()
    })?;
    if snapshot.len() > MAX_SNAPSHOT_BYTES {
        return Err("Native diagnostic snapshot exceeds 64 KiB".to_owned());
    }
    let snapshot: serde_json::Value = serde_json::from_slice(&snapshot)
        .map_err(|error| format!("Native diagnostic snapshot is invalid JSON: {error}"))?;
    validate_native_diagnostic_snapshot(&snapshot)?;
    println!(
        "{}",
        serde_json::to_string_pretty(&snapshot)
            .map_err(|error| format!("cannot encode Native diagnostics: {error}"))?
    );
    Ok(0)
}

fn capture_native_diagnostics(options: NativeDiagnosticsOptions) -> Result<u8, String> {
    let (root, manifest) = load_project_manifest(&options.project)?;
    let application_id = debug_application_id_for(&root, &manifest);
    let android_running = adb_for(options.device.as_deref())
        .args(["shell", "pidof", &application_id])
        .output()
        .is_ok_and(|output| output.status.success() && !output.stdout.is_empty());
    if options.device.is_some() || android_running || !cfg!(target_os = "macos") {
        capture_android_diagnostics(NativeDiagnosticsOptions {
            project: root,
            device: options.device,
        })
    } else {
        capture_ios_diagnostics(root)
    }
}

fn capture_ios_diagnostics(project_path: PathBuf) -> Result<u8, String> {
    const MAX_SNAPSHOT_BYTES: u64 = 64 * 1024;
    // A debug host may still be finishing a cold launch on slower machines.
    // Match Android's robust diagnostics flow instead of failing after only
    // 1.5 seconds while the Simulator is still activating the application.
    const ATTEMPTS: usize = 200;

    let (root, manifest) = load_project_manifest(&project_path)?;
    let simulator = booted_ios_simulator()?;
    let request_id = diagnostic_request_id(&root);
    let scheme = ios_diagnostics_scheme(manifest.ios_application_id());
    let url = format!("{scheme}://diagnostics/{request_id}");
    command_status("xcrun", &["simctl", "openurl", &simulator, &url])?;
    let container = Command::new("xcrun")
        .args([
            "simctl",
            "get_app_container",
            &simulator,
            manifest.ios_application_id(),
            "data",
        ])
        .output()
        .map_err(|error| format!("cannot locate the iOS application container: {error}"))?;
    if !container.status.success() {
        return Err(format!(
            "{} is not installed on the booted simulator; start it with `pam dev` first",
            manifest.ios_application_id()
        ));
    }
    let container = String::from_utf8(container.stdout)
        .map_err(|_| "simctl returned a non-UTF-8 application container path".to_owned())?;
    let container = PathBuf::from(container.trim());
    if !container.is_absolute() || !container.is_dir() {
        return Err("simctl returned an invalid application container path".to_owned());
    }
    let path = container
        .join("Library/Caches")
        .join(format!("pam-diagnostics-{request_id}.json"));
    let mut snapshot = None;
    for _ in 0..ATTEMPTS {
        match fs::symlink_metadata(&path) {
            Ok(metadata)
                if metadata.is_file()
                    && !metadata.file_type().is_symlink()
                    && metadata.len() <= MAX_SNAPSHOT_BYTES =>
            {
                snapshot = Some(
                    fs::read(&path)
                        .map_err(|error| format!("cannot read iOS Native diagnostics: {error}"))?,
                );
                break;
            }
            Ok(metadata) if metadata.len() > MAX_SNAPSHOT_BYTES => {
                let _ = fs::remove_file(&path);
                return Err("Native diagnostic snapshot exceeds 64 KiB".to_owned());
            }
            Ok(_) => return Err("iOS Native diagnostic path is not a regular file".to_owned()),
            Err(error) if error.kind() == std::io::ErrorKind::NotFound => {
                std::thread::sleep(Duration::from_millis(50));
            }
            Err(error) => return Err(format!("cannot inspect iOS Native diagnostics: {error}")),
        }
    }
    let _ = fs::remove_file(&path);
    let snapshot = snapshot.ok_or_else(|| {
        "iOS Native diagnostic snapshot was not published; restart the debug app and retry"
            .to_owned()
    })?;
    let snapshot: serde_json::Value = serde_json::from_slice(&snapshot)
        .map_err(|error| format!("Native diagnostic snapshot is invalid JSON: {error}"))?;
    validate_native_diagnostic_snapshot(&snapshot)?;
    if snapshot
        .get("platformCode")
        .and_then(serde_json::Value::as_u64)
        != Some(2)
    {
        return Err("Native diagnostic snapshot does not identify the iOS platform".to_owned());
    }
    println!(
        "{}",
        serde_json::to_string_pretty(&snapshot)
            .map_err(|error| format!("cannot encode Native diagnostics: {error}"))?
    );
    Ok(0)
}

fn toggle_devtools_ios(project_path: PathBuf) -> Result<u8, String> {
    let (_, manifest) = load_project_manifest(&project_path)?;
    let simulator = booted_ios_simulator()?;
    let scheme = ios_diagnostics_scheme(manifest.ios_application_id());
    command_status(
        "xcrun",
        &[
            "simctl",
            "openurl",
            &simulator,
            &format!("{scheme}://devtools"),
        ],
    )?;
    println!(
        "Toggled Pam Native DevTools in {}",
        manifest.ios_application_id()
    );
    Ok(0)
}

fn diagnostic_request_id(root: &Path) -> String {
    let material = format!(
        "{}:{}:{}",
        std::process::id(),
        SystemTime::now()
            .duration_since(SystemTime::UNIX_EPOCH)
            .unwrap_or_default()
            .as_nanos(),
        root.display(),
    );
    format!("{:x}", Sha256::digest(material.as_bytes()))[..32].to_owned()
}

fn ios_diagnostics_scheme(application_id: &str) -> String {
    let digest = format!("{:x}", Sha256::digest(application_id.as_bytes()));
    format!("pam-native-{}", &digest[..12])
}

fn validate_native_diagnostic_snapshot(snapshot: &serde_json::Value) -> Result<(), String> {
    if snapshot
        .get("schemaVersion")
        .and_then(serde_json::Value::as_u64)
        != Some(1)
        || snapshot
            .get("surfaceCode")
            .and_then(serde_json::Value::as_u64)
            != Some(2)
        || snapshot
            .get("capturedAtUnixMs")
            .and_then(serde_json::Value::as_u64)
            .is_none()
        || snapshot
            .get("timeline")
            .and_then(serde_json::Value::as_array)
            .is_none_or(|items| items.len() > 8)
    {
        return Err(
            "Native diagnostic snapshot violates the DevTools schema 1 envelope".to_owned(),
        );
    }
    Ok(())
}

fn run_android_performance_suite(
    project_path: PathBuf,
    test_class: &str,
    label: &str,
) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    let native_home = native_home()?;
    let runtime = resolve_runtime(&project, &pam_home()?)?;
    let abi = connected_abi()?;
    let workspace = prepare(&project, &native_home, &[abi])?;
    if !runtime_ready_at(&runtime.root, abi) {
        return Err(format!(
            "verified PHP {} Android runtime is missing for {}; expected {}",
            runtime.release.php_version,
            abi.android(),
            runtime.root.join(abi.android()).display()
        ));
    }
    build_engine(&native_home, abi)?;
    let class_argument = format!("-Pandroid.testInstrumentationRunnerArguments.class={test_class}");
    let status = Command::new(workspace.join("gradlew"))
        .arg(":macrobenchmark:connectedBenchmarkAndroidTest")
        .arg(class_argument)
        .args(["--stacktrace", "--no-configuration-cache"])
        .env("GRADLE_USER_HOME", android_gradle_user_home(&project.root))
        .current_dir(&workspace)
        .status()
        .map_err(|error| format!("cannot start the Android benchmark: {error}"))?;
    if !status.success() {
        return Err(format!("{label} collection exited with status {status}"));
    }
    println!(
        "{label} complete. Android Studio and CI results are in {}",
        workspace
            .join("macrobenchmark/build/outputs/connected_android_test_additional_output")
            .display()
    );
    Ok(0)
}

fn generate_screen(options: GeneratorOptions) -> Result<u8, String> {
    let project = load_project(&options.project)?;
    let component_path = project
        .root
        .join("src/Screens")
        .join(format!("{}.pam", options.name));
    ensure_available(&[&component_path])?;
    let component = format!(
        r#"<?php

declare(strict_types=1);

namespace App\Screens;

use Pam\Native\Attributes\Action;
use Pam\Native\Attributes\State;
use Pam\Native\Component;

final class {name} extends Component
{{
    #[State]
    public int $count = 0;

    #[Action]
    public function increment(): void
    {{
        $this->count++;
    }}
}}
?>

<template language="2">
    <Screen>
        <SafeAreaView class="flex-1 surface">
            <Column class="flex-1 p-6 gap-4">
                <Text class="text-primary" height="48" fontSize="28" fontWeight="700">{title}</Text>
                <Text class="text-muted" height="44">Native UI controlled by persistent PHP.</Text>
                <Button class="accent" height="52" @press="increment" accessibilityLabel="{title} counter">
                    Count: {{{{ $count }}}}
                </Button>
            </Column>
        </SafeAreaView>
    </Screen>
</template>
"#,
        name = options.name,
        title = options.name,
    );
    write_new_file(&component_path, component.as_bytes())?;
    println!("Created screen {}", component_path.display());
    println!(
        "After App::components(...): App::make(App\\Screens\\{}::class)",
        options.name
    );
    Ok(0)
}

fn generate_component(options: GeneratorOptions) -> Result<u8, String> {
    let project = load_project(&options.project)?;
    let component_path = project
        .root
        .join("src/Components")
        .join(format!("{}.pam", options.name));
    ensure_available(&[&component_path])?;
    let component = format!(
        r#"<?php

declare(strict_types=1);

namespace App\Components;

use Pam\Native\Component;
use Pam\Native\Attributes\Prop;

final class {name} extends Component
{{
    public function __construct(
        #[Prop(required: true)] public readonly string $title,
        #[Prop] public readonly ?string $subtitle = null,
        #[Prop] public readonly bool $elevated = false,
    ) {{
    }}
}}
?>

<template language="2">
    <Column :class="['card', 'gap-2', 'elevation-2' => $elevated]">
        <Row class="items-center justify-between">
            <Column>
                <Text class="text-primary" height="32" fontSize="18" fontWeight="700">
                    {{{{ $title }}}}
                </Text>
                <Text p-if="$subtitle" class="text-muted" height="28">
                    {{{{ $subtitle }}}}
                </Text>
            </Column>
            <Slot name="action" />
        </Row>
        <Slot>
            <Text class="text-muted" height="32">{name} content</Text>
        </Slot>
    </Column>
</template>
"#,
        name = options.name,
    );
    write_new_file(&component_path, component.as_bytes())?;
    println!("Created component {}", component_path.display());
    println!(
        "Use it as <{name} title=\"...\"> after App::components(__DIR__.'/src').",
        name = options.name,
    );
    Ok(0)
}

fn generate_feature(options: GeneratorOptions) -> Result<u8, String> {
    let project = load_project(&options.project)?;
    let name = &options.name;
    let root = project.root.join("src/Features").join(name);
    let screen = root.join(format!("{name}Screen.pam"));
    let component = root.join(format!("{name}Summary.pam"));
    let service = root.join(format!("{name}Service.php"));
    let routes = root.join(format!("{name}Routes.php"));
    let test = project
        .root
        .join("tests/Features")
        .join(format!("{name}ServiceTest.php"));
    ensure_available(&[&screen, &component, &service, &routes, &test])?;

    let namespace = format!("App\\Features\\{name}");
    let screen_source = format!(
        r#"<?php

declare(strict_types=1);

namespace {namespace};

use Pam\Native\Attributes\Action;
use Pam\Native\Attributes\State;
use Pam\Native\Component;

final class {name}Screen extends Component
{{
    #[State]
    public int $count = 0;

    #[Action]
    public function increment(): void
    {{
        $this->count = (new {name}Service())->increment($this->count);
    }}
}}
?>

<template language="2">
    <Screen>
        <SafeAreaView class="flex-1 surface">
            <Column class="flex-1 p-6 gap-4">
                <{name}Summary :count="$count" />
                <Button @press="increment" accessibilityLabel="Increment {name} counter">
                    Increment
                </Button>
            </Column>
        </SafeAreaView>
    </Screen>
</template>
"#
    );
    let component_source = format!(
        r#"<?php

declare(strict_types=1);

namespace {namespace};

use Pam\Native\Attributes\Prop;
use Pam\Native\Component;

final class {name}Summary extends Component
{{
    public function __construct(
        #[Prop(required: true)] public readonly int $count,
    ) {{}}
}}
?>

<template language="2">
    <Text>{name}: {{{{ $count }}}}</Text>
</template>
"#
    );
    let service_source = format!(
        r#"<?php

declare(strict_types=1);

namespace {namespace};

final class {name}Service
{{
    public function increment(int $current): int
    {{
        return $current + 1;
    }}
}}
"#
    );
    let routes_source = format!(
        r#"<?php

declare(strict_types=1);

namespace {namespace};

use Pam\Native\Routing\Route;
use Pam\Native\Routing\RouteModule;

final class {name}Routes implements RouteModule
{{
    public function register(): void
    {{
        Route::screen('{route}', {name}Screen::class);
    }}
}}
"#,
        route = kebab_case(name)
    );
    let test_source = format!(
        r#"<?php

declare(strict_types=1);

namespace Tests\Features;

use {namespace}\{name}Service;

require dirname(__DIR__, 2).'/vendor/autoload.php';

if ((new {name}Service())->increment(0) !== 1) {{
    throw new \RuntimeException('{name} service must increment a value.');
}}
"#
    );

    for (path, contents) in [
        (&screen, screen_source),
        (&component, component_source),
        (&service, service_source),
        (&routes, routes_source),
        (&test, test_source),
    ] {
        write_new_file(path, contents.as_bytes())?;
        println!("Created {}", path.display());
    }
    println!("Register with Route::module(new {namespace}\\{name}Routes()) inside your stack.");
    Ok(0)
}

fn generate_native_view(options: GeneratorOptions) -> Result<u8, String> {
    let project = load_project(&options.project)?;
    let binding_name = kebab_case(&options.name);
    let package = format!("{}.views", project.manifest.application_id);
    let class_name = format!("{}Factory", options.name);
    let qualified_class = format!("{package}.{class_name}");
    let source_path = project
        .root
        .join("android/src/main/kotlin")
        .join(package.replace('.', "/"))
        .join(format!("{class_name}.kt"));
    ensure_available(&[&source_path])?;

    let manifest_path = project.root.join(MANIFEST_NAME);
    let contents = fs::read_to_string(&manifest_path)
        .map_err(|error| format!("cannot read {}: {error}", manifest_path.display()))?;
    let mut manifest: serde_json::Value = serde_json::from_str(&contents)
        .map_err(|error| format!("invalid {}: {error}", manifest_path.display()))?;
    let views = manifest
        .get_mut("views")
        .and_then(serde_json::Value::as_array_mut)
        .ok_or_else(|| "pam-native.json must contain a views array".to_owned())?;
    if views.iter().any(|view| {
        view.get("name").and_then(serde_json::Value::as_str) == Some(binding_name.as_str())
            || view.get("class").and_then(serde_json::Value::as_str)
                == Some(qualified_class.as_str())
    }) {
        return Err(format!(
            "native view {binding_name:?} or class {qualified_class:?} is already registered"
        ));
    }
    views.push(serde_json::json!({
        "name": binding_name,
        "class": qualified_class,
    }));
    let next_manifest = serde_json::to_string_pretty(&manifest)
        .map_err(|error| format!("cannot serialize the native manifest: {error}"))?
        + "\n";
    let source = format!(
        r#"package {package}

import android.content.Context
import android.graphics.Color
import android.view.View
import android.widget.TextView
import dev.pam.nativeapp.protocol.WireValue
import dev.pam.nativeapp.views.NativeViewFactory

class {class_name}(
    @Suppress("UNUSED_PARAMETER") context: Context,
) : NativeViewFactory {{
    override fun create(
        context: Context,
        emit: (ByteArray) -> Unit,
    ): View = TextView(context).apply {{
        setTextColor(Color.WHITE)
        setBackgroundColor(0xFF1E293B.toInt())
        textSize = 16f
        text = "{name}"
    }}

    override fun update(
        view: View,
        properties: Map<String, WireValue>,
    ) {{
        val label = (properties["label"] as? WireValue.Text)?.value ?: "{name}"
        (view as TextView).text = label
        view.isEnabled = (properties["enabled"] as? WireValue.Flag)?.value ?: true
    }}
}}
"#,
        name = options.name,
    );
    write_new_file(&source_path, source.as_bytes())?;
    if let Err(error) = write_atomic(&manifest_path, next_manifest.as_bytes()) {
        let _ = fs::remove_file(&source_path);
        return Err(error);
    }
    println!("Created {}", source_path.display());
    println!(
        "Registered <Native name=\"{}\" :properties=\"$props\" /> in {}",
        kebab_case(&options.name),
        manifest_path.display()
    );
    Ok(0)
}

fn ensure_available(paths: &[&Path]) -> Result<(), String> {
    if let Some(path) = paths.iter().find(|path| path.exists()) {
        return Err(format!(
            "refusing to overwrite existing generated file {}",
            path.display()
        ));
    }
    Ok(())
}

fn write_new_file(path: &Path, contents: &[u8]) -> Result<(), String> {
    let parent = path
        .parent()
        .ok_or_else(|| format!("{} has no parent directory", path.display()))?;
    fs::create_dir_all(parent)
        .map_err(|error| format!("cannot create {}: {error}", parent.display()))?;
    let mut output = fs::OpenOptions::new()
        .write(true)
        .create_new(true)
        .open(path)
        .map_err(|error| format!("cannot create {}: {error}", path.display()))?;
    output
        .write_all(contents)
        .and_then(|()| output.sync_all())
        .map_err(|error| format!("cannot write {}: {error}", path.display()))
}

fn build_engine(native_home: &Path, abi: AndroidAbi) -> Result<(), String> {
    // Packaged SDKs ship an immutable prebuilt archive and do not require a
    // Rust toolchain. A source checkout is different: the archive may exist
    // from an earlier build while layout/protocol sources have changed. Let
    // Cargo perform its inexpensive freshness check in that case so Android
    // builds can never silently link stale native behavior.
    if engine_ready_at(native_home, abi) && !is_source_checkout(native_home) {
        return Ok(());
    }
    let mismatch =
        native_engine_path(native_home, abi).is_file() && !engine_ready_at(native_home, abi);
    let installed = installed_rust_targets().map_err(|error| {
        if mismatch {
            format!(
                "{}; building it from source needs Rust: {error}",
                engine_mismatch_detail(native_home)
            )
        } else {
            error
        }
    })?;
    if !installed.contains(abi.rust_target()) {
        let reason = if mismatch {
            format!(
                "{}, so it must be built from source, but ",
                engine_mismatch_detail(native_home)
            )
        } else {
            String::new()
        };
        return Err(format!(
            "{reason}Rust target {} is missing; run `rustup target add {}`",
            abi.rust_target(),
            abi.rust_target()
        ));
    }
    let sdk = android_sdk()?;
    let prebuilt = sdk
        .join("ndk/27.1.12297006/toolchains/llvm/prebuilt")
        .join(host_tag());
    let linker = prebuilt.join("bin").join(abi.clang());
    if !linker.is_file() {
        return Err(format!(
            "Android NDK linker is missing: {}",
            linker.display()
        ));
    }
    let linker_key = format!(
        "CARGO_TARGET_{}_LINKER",
        abi.rust_target().replace('-', "_").to_ascii_uppercase()
    );
    let status = Command::new("cargo")
        .args([
            "build",
            "--locked",
            "--release",
            "--manifest-path",
            "Cargo.toml",
            "-p",
            "pam-native-engine",
            "--target",
            abi.rust_target(),
        ])
        .env(linker_key, linker)
        .current_dir(native_home)
        .status()
        .map_err(|error| format!("cannot build Pam Native engine: {error}"))?;
    if status.success() {
        if let Some(protocol) = protocol_fingerprint(native_home) {
            write_atomic(
                &native_home.join(ENGINE_MARKER),
                engine_marker_for(native_home, env!("CARGO_PKG_VERSION"), &protocol).as_bytes(),
            )?;
        }
        Ok(())
    } else {
        Err(format!(
            "Pam Native engine build failed for {} with {status}",
            abi.android()
        ))
    }
}

fn native_engine_path(native_home: &Path, abi: AndroidAbi) -> PathBuf {
    native_home
        .join("target")
        .join(abi.rust_target())
        .join("release/libpam_native_engine.a")
}

/// A source checkout has a `.git` directory, or a `.git` file when it is a
/// linked worktree (`git worktree add`); both must build the engine locally.
fn is_source_checkout(native_home: &Path) -> bool {
    native_home.join(".git").exists()
}

fn engine_ready_at(native_home: &Path, abi: AndroidAbi) -> bool {
    if !native_engine_path(native_home, abi).is_file() {
        return false;
    }
    is_source_checkout(native_home)
        || fs::read_to_string(native_home.join(ENGINE_MARKER))
            .is_ok_and(|marker| engine_marker_matches(&marker, native_home, false))
}

/// Marker next to a prebuilt engine: the SDK version and the wire protocol
/// the archive was compiled from.
const ENGINE_MARKER: &str = "target/pam-native-engine-version";
const PROTOCOL_SOURCE: &str = "crates/pam-native-protocol/src/lib.rs";

/// Fingerprint of a protocol definition (its source bytes). Two engines with
/// the same SDK version but different property or event tables differ here.
fn protocol_fingerprint_of(source: &[u8]) -> String {
    format!("{:x}", Sha256::digest(source))[..16].to_owned()
}

/// Protocol fingerprint of the sources at `native_home`, when they ship them.
fn protocol_fingerprint(native_home: &Path) -> Option<String> {
    fs::read(native_home.join(PROTOCOL_SOURCE))
        .ok()
        .map(|source| protocol_fingerprint_of(&source))
}

fn engine_marker(version: &str, protocol: &str) -> String {
    format!("{version}\nprotocol={protocol}\n")
}

/// Every source the engine archive is compiled from. The protocol fingerprint
/// alone lets an engine fix without a protocol change slip through (a stale
/// layout or text engine reused under the same marker).
const ENGINE_SOURCES: [&str; 4] = [
    "crates/pam-native-engine/Cargo.toml",
    "crates/pam-native-engine/src",
    "crates/pam-native-protocol/Cargo.toml",
    "crates/pam-native-protocol/src",
];

/// Fingerprint of the engine sources at `native_home`, the same value as
/// `find <ENGINE_SOURCES> -type f | LC_ALL=C sort | xargs sha256sum |
/// sha256sum | cut -c1-16` run from that directory. `None` when the engine
/// sources are not shipped (prebuilt-only packages).
fn engine_source_fingerprint(native_home: &Path) -> Option<String> {
    if !native_home.join("crates/pam-native-engine/src").is_dir() {
        return None;
    }
    let mut files = Vec::new();
    for source in ENGINE_SOURCES {
        let path = native_home.join(source);
        if path.is_dir() {
            files.extend(files_in(&path).ok()?);
        } else if path.is_file() {
            files.push(path);
        }
    }
    let mut relative = files
        .into_iter()
        .map(|file| {
            let name = file
                .strip_prefix(native_home)
                .ok()?
                .to_string_lossy()
                .replace('\\', "/");
            Some((name, file))
        })
        .collect::<Option<Vec<_>>>()?;
    relative.sort_by(|left, right| left.0.as_bytes().cmp(right.0.as_bytes()));
    let mut listing = Sha256::new();
    for (name, file) in relative {
        let digest = Sha256::digest(fs::read(&file).ok()?);
        listing.update(format!("{digest:x}  {name}\n").as_bytes());
    }
    Some(format!("{:x}", listing.finalize())[..16].to_owned())
}

/// The `engine=` fingerprint a marker records, when it has one.
fn recorded_engine_fingerprint(marker: &str) -> Option<String> {
    marker
        .lines()
        .find_map(|line| line.trim().strip_prefix("engine="))
        .filter(|engine| !engine.is_empty())
        .map(str::to_owned)
}

/// The marker recorded next to an engine compiled from `native_home`:
/// SDK version, protocol and, when the sources are there, their fingerprint.
fn engine_marker_for(native_home: &Path, version: &str, protocol: &str) -> String {
    let mut marker = engine_marker(version, protocol);
    if let Some(engine) = engine_source_fingerprint(native_home) {
        marker.push_str(&format!("engine={engine}\n"));
    }
    marker
}

/// A prebuilt engine is reusable only for this exact SDK version and, when the
/// sources are present, for exactly their protocol. A version-only marker
/// (older archives) or another protocol never matches: the engine is then
/// compiled from these sources or the build stops with a clear error.
///
/// An `engine=` line must match the engine sources when they are present.
/// `require_source` (the iOS xcframework, recorded by hand) also rejects a
/// marker without that line, so an engine built before an engine-only fix is
/// never reused.
fn engine_marker_matches(marker: &str, native_home: &Path, require_source: bool) -> bool {
    let lines = marker.lines().map(str::trim).collect::<Vec<_>>();
    if lines.first().copied() != Some(env!("CARGO_PKG_VERSION")) {
        return false;
    }
    if let Some(expected) = protocol_fingerprint(native_home)
        && !lines
            .iter()
            .any(|line| *line == format!("protocol={expected}"))
    {
        return false;
    }
    let Some(expected) = engine_source_fingerprint(native_home) else {
        return true;
    };
    match lines.iter().find_map(|line| line.strip_prefix("engine=")) {
        Some(recorded) => recorded == expected,
        None => !require_source,
    }
}

fn engine_mismatch_detail(native_home: &Path) -> String {
    let found = fs::read_to_string(native_home.join(ENGINE_MARKER))
        .map(|marker| marker.split_whitespace().collect::<Vec<_>>().join(" "))
        .unwrap_or_else(|_| "no marker".to_owned());
    format!(
        "the prebuilt Pam Native engine ({found}) does not match SDK {} with protocol {}",
        env!("CARGO_PKG_VERSION"),
        protocol_fingerprint(native_home).unwrap_or_else(|| "unknown".to_owned()),
    )
}

fn installed_rust_targets() -> Result<HashSet<String>, String> {
    let output = Command::new("rustup")
        .args(["target", "list", "--installed"])
        .output()
        .map_err(|error| format!("cannot inspect Rust targets: {error}"))?;
    if !output.status.success() {
        return Err("`rustup target list --installed` failed".to_owned());
    }
    Ok(String::from_utf8_lossy(&output.stdout)
        .lines()
        .map(str::to_owned)
        .collect())
}

fn runtime_ready_at(runtime_root: &Path, abi: AndroidAbi) -> bool {
    let root = runtime_root.join(abi.android());
    root.join("lib/libphp.a").is_file()
        && root.join("include/php/main/php.h").is_file()
        && root.join("include/php/sapi/embed/php_embed.h").is_file()
}

fn android_sdk() -> Result<PathBuf, String> {
    for name in ["ANDROID_HOME", "ANDROID_SDK_ROOT"] {
        if let Some(path) = std::env::var_os(name) {
            let path = PathBuf::from(path);
            if path.is_dir() {
                return fs::canonicalize(&path)
                    .map_err(|error| format!("cannot resolve {}: {error}", path.display()));
            }
        }
    }
    if let Some(home) = std::env::var_os("HOME") {
        let candidate = PathBuf::from(home).join("Android/Sdk");
        if candidate.is_dir() {
            return fs::canonicalize(candidate)
                .map_err(|error| format!("cannot resolve Android SDK: {error}"));
        }
    }
    Err("Android SDK not found; set ANDROID_HOME".to_owned())
}

fn host_tag() -> &'static str {
    if cfg!(target_os = "macos") {
        "darwin-x86_64"
    } else {
        "linux-x86_64"
    }
}

fn connected_abi() -> Result<AndroidAbi, String> {
    let output = Command::new("adb")
        .args(["shell", "getprop", "ro.product.cpu.abi"])
        .output()
        .map_err(|error| format!("cannot query Android device: {error}"))?;
    if !output.status.success() {
        return Err("no authorized Android device is available through adb".to_owned());
    }
    let abi = String::from_utf8_lossy(&output.stdout).trim().to_owned();
    AndroidAbi::parse(&abi)
}

fn install_and_launch(project: &Project, apk: &Path, mode: BuildMode) -> Result<(), String> {
    install_apk(apk)?;
    let application_id = match mode {
        BuildMode::Debug => debug_application_id(project),
        BuildMode::Release => benchmark_application_id(project),
    };
    launch_android_activity(&application_id)?;
    println!("Started {application_id}");
    Ok(())
}

fn launch_android_activity(application_id: &str) -> Result<(), String> {
    let component = format!("{application_id}/dev.pam.nativeapp.PamActivity");
    let mut last_diagnostic = String::new();
    for attempt in 1..=ADB_LAUNCH_ATTEMPTS {
        let output = Command::new("adb")
            .args(["shell", "am", "start", "-W", "-n", &component])
            .output()
            .map_err(|error| format!("cannot start adb activity launch: {error}"))?;
        std::io::stdout()
            .write_all(&output.stdout)
            .map_err(|error| format!("cannot write adb output: {error}"))?;
        std::io::stderr()
            .write_all(&output.stderr)
            .map_err(|error| format!("cannot write adb error output: {error}"))?;
        if output.status.success() {
            return Ok(());
        }

        last_diagnostic = format!(
            "{}\n{}",
            String::from_utf8_lossy(&output.stdout),
            String::from_utf8_lossy(&output.stderr)
        );
        if attempt == ADB_LAUNCH_ATTEMPTS || !transient_adb_launch_failure(&last_diagnostic) {
            return Err(format!(
                "adb activity launch failed with status {}: {}",
                output.status,
                last_diagnostic.trim()
            ));
        }
        eprintln!(
            "pam-native: Android accepted the install but has not registered the activity yet; waiting before launch ({}/{})",
            attempt + 1,
            ADB_LAUNCH_ATTEMPTS
        );
        std::thread::sleep(ADB_LAUNCH_RETRY_INTERVAL);
    }
    Err(format!(
        "Android activity did not become visible: {}",
        last_diagnostic.trim()
    ))
}

fn install_apk(apk: &Path) -> Result<(), String> {
    let apk = apk.to_string_lossy();
    wait_for_android_install_services()?;
    for attempt in 1..=ADB_INSTALL_ATTEMPTS {
        let mut command = Command::new("adb");
        command.arg("install");
        if attempt > 1 {
            // A booting PackageInstaller may expose its binder before its storage
            // collaborators exist. The non-streaming transport avoids that broken
            // write-session path while Android finishes bringing services online.
            command.arg("--no-streaming");
        }
        let output = command
            .args(["-r", apk.as_ref()])
            .output()
            .map_err(|error| format!("cannot start adb install: {error}"))?;
        std::io::stdout()
            .write_all(&output.stdout)
            .map_err(|error| format!("cannot write adb output: {error}"))?;
        std::io::stderr()
            .write_all(&output.stderr)
            .map_err(|error| format!("cannot write adb error output: {error}"))?;
        if output.status.success() {
            return Ok(());
        }

        let diagnostic = format!(
            "{}\n{}",
            String::from_utf8_lossy(&output.stdout),
            String::from_utf8_lossy(&output.stderr)
        );
        if attempt == ADB_INSTALL_ATTEMPTS || !transient_adb_install_failure(&diagnostic) {
            return Err(format!(
                "adb install failed with status {}: {}",
                output.status,
                diagnostic.trim()
            ));
        }

        eprintln!(
            "pam-native: transient adb install-service failure; waiting for Android to recover before non-streaming retry ({}/{})",
            attempt + 1,
            ADB_INSTALL_ATTEMPTS
        );
        wait_for_android_install_services()?;
        std::thread::sleep(ADB_INSTALL_RECOVERY_INTERVAL);
    }
    unreachable!("bounded adb install loop always returns")
}

fn wait_for_android_install_services() -> Result<(), String> {
    let mut last_diagnostic = String::new();
    for poll in 1..=ADB_INSTALL_SERVICE_POLLS {
        match Command::new("adb")
            .args(["shell", "service", "check", "package"])
            .output()
        {
            Ok(output) => {
                let stdout = String::from_utf8_lossy(&output.stdout);
                let stderr = String::from_utf8_lossy(&output.stderr);
                if adb_package_service_ready(output.status.success(), &stdout, &stderr) {
                    match Command::new("adb")
                        .args(["shell", "settings", "get", "global", "device_provisioned"])
                        .output()
                    {
                        Ok(settings) => {
                            let settings_stdout = String::from_utf8_lossy(&settings.stdout);
                            let settings_stderr = String::from_utf8_lossy(&settings.stderr);
                            if adb_settings_provider_ready(
                                settings.status.success(),
                                &settings_stdout,
                                &settings_stderr,
                            ) {
                                match Command::new("adb")
                                    .args(["shell", "sm", "list-volumes", "all"])
                                    .output()
                                {
                                    Ok(storage) => {
                                        let storage_stdout =
                                            String::from_utf8_lossy(&storage.stdout);
                                        let storage_stderr =
                                            String::from_utf8_lossy(&storage.stderr);
                                        if adb_storage_manager_ready(
                                            storage.status.success(),
                                            &storage_stdout,
                                            &storage_stderr,
                                        ) {
                                            return Ok(());
                                        }
                                        last_diagnostic = format!(
                                            "package and settings ready; storage manager response: {}\n{}",
                                            storage_stdout.trim(),
                                            storage_stderr.trim()
                                        );
                                    }
                                    Err(error) => {
                                        last_diagnostic = format!(
                                            "package and settings ready; cannot query storage manager: {error}"
                                        );
                                    }
                                }
                            } else {
                                last_diagnostic = format!(
                                    "package service ready; settings provider response: {}\n{}",
                                    settings_stdout.trim(),
                                    settings_stderr.trim()
                                );
                            }
                        }
                        Err(error) => {
                            last_diagnostic = format!(
                                "package service ready; cannot query settings provider: {error}"
                            );
                        }
                    }
                } else {
                    last_diagnostic = format!("{}\n{}", stdout.trim(), stderr.trim());
                }
            }
            Err(error) => last_diagnostic = error.to_string(),
        }

        if poll < ADB_INSTALL_SERVICE_POLLS {
            std::thread::sleep(ADB_INSTALL_SERVICE_POLL_INTERVAL);
        }
    }

    Err(format!(
        "Android package, settings and storage services did not become ready within {} seconds; last adb response: {}",
        ADB_INSTALL_SERVICE_POLLS * ADB_INSTALL_SERVICE_POLL_INTERVAL.as_secs() as usize,
        last_diagnostic.trim()
    ))
}

fn adb_package_service_ready(status_success: bool, stdout: &str, stderr: &str) -> bool {
    if !status_success {
        return false;
    }
    format!("{stdout}\n{stderr}")
        .to_ascii_lowercase()
        .contains("service package: found")
}

fn adb_settings_provider_ready(status_success: bool, stdout: &str, stderr: &str) -> bool {
    if !status_success || !stderr.trim().is_empty() {
        return false;
    }
    matches!(stdout.trim(), "0" | "1")
}

fn adb_storage_manager_ready(status_success: bool, stdout: &str, stderr: &str) -> bool {
    status_success && stderr.trim().is_empty() && !stdout.trim().is_empty()
}

fn transient_adb_install_failure(diagnostic: &str) -> bool {
    let diagnostic = diagnostic.to_ascii_lowercase();
    let known_service_failure = [
        "broken pipe",
        "connection reset",
        "device offline",
        "protocol fault",
        "failure calling service package",
        "can't find service: package",
        "cannot access system provider",
        "before system providers are installed",
        "cannot connect to daemon",
        // Android can leave a PackageInstaller session visible to `pm` but
        // detached from the shell caller while system services settle after
        // boot. A fresh install attempt creates a new session successfully.
        "caller has no access to session",
    ]
    .iter()
    .any(|message| diagnostic.contains(message));
    let storage_startup_failure = diagnostic.contains("installlocationutils")
        && diagnostic.contains("storagemanager.getvolumes()")
        && diagnostic.contains("null object reference");
    let package_storage_startup_failure = diagnostic.contains("packagemanagerinternal.freestorage")
        && diagnostic.contains("null object reference");
    known_service_failure || storage_startup_failure || package_storage_startup_failure
}

fn transient_adb_launch_failure(diagnostic: &str) -> bool {
    let diagnostic = diagnostic.to_ascii_lowercase();
    let package_manager_startup_failure = diagnostic.contains("packagemanagerinternal.issameapp")
        && diagnostic.contains("null object reference");
    (diagnostic.contains("error type 3")
        && diagnostic.contains("activity class")
        && diagnostic.contains("does not exist"))
        || diagnostic.contains("unable to resolve intent")
        || diagnostic.contains("failure calling service activity")
        || diagnostic.contains("can't find service: activity")
        || diagnostic.contains("device offline")
        || diagnostic.contains("broken pipe")
        || diagnostic.contains("too early to start activity")
        || package_manager_startup_failure
}

/// Package of the installable release-optimized (`benchmark`) variant.
fn benchmark_application_id(project: &Project) -> String {
    format!(
        "{}{}",
        project.manifest.application_id,
        project
            .manifest
            .android
            .benchmark_application_id_suffix
            .as_deref()
            .unwrap_or("")
    )
}

fn debug_application_id(project: &Project) -> String {
    debug_application_id_for(&project.root, &project.manifest)
}

fn ensure_isolated_debug_application_id(project: &Project) -> Result<String, String> {
    let debug_id = debug_application_id(project);
    if debug_id == project.manifest.application_id {
        return Err(format!(
            "debug application ID {debug_id} matches the production ID; set android.debugApplicationIdSuffix in pam-native.json (for example .pamqa) and add the matching Android client to google-services.json before building a debug app"
        ));
    }
    Ok(debug_id)
}

fn debug_application_id_for(root: &Path, manifest: &NativeManifest) -> String {
    if let Some(suffix) = &manifest.android.debug_application_id_suffix {
        return format!("{}{}", manifest.application_id, suffix);
    }
    let firebase_enabled = manifest.android.debug_firebase
        && [
            root.join(".pam/google-services.json"),
            root.join("google-services.json"),
        ]
        .into_iter()
        .any(|path| path.is_file());

    if firebase_enabled {
        manifest.application_id.clone()
    } else {
        format!("{}.debug", manifest.application_id)
    }
}

fn command_status(command: &str, arguments: &[&str]) -> Result<(), String> {
    let status = Command::new(command)
        .args(arguments)
        .status()
        .map_err(|error| format!("cannot start {command}: {error}"))?;
    if status.success() {
        Ok(())
    } else {
        Err(format!("{command} exited with status {status}"))
    }
}

fn dev(options: MobileOptions) -> Result<u8, String> {
    let project_root = options.project.clone();
    with_android_build_cleanup(&project_root, || dev_intermediate(options))
}

fn dev_intermediate(options: MobileOptions) -> Result<u8, String> {
    let apk = build_intermediate(options, true)?;
    let package = debug_application_id(&apk.project);
    let device_port = android_dev_port::device_port(&package);
    let host_port = android_dev_port::resolve(device_port)?;
    let serial = android_dev_adb::resolve_serial()?;
    crate::dev_event::emit(
        crate::dev_event::EventCode::SessionStarting,
        crate::dev_event::SurfaceCode::Android,
        &apk.project.root,
        serde_json::json!({}),
    );
    // The mapping and its teardown exist before the app starts, so the dev
    // client never connects to a port this session will not clean up.
    let mut transport = AdbReverse::new(Some(serial), package, device_port, host_port);
    transport.establish()?;
    install_and_launch(&apk.project, &apk.path, BuildMode::Debug)?;
    hot_reload_server(&apk.project, device_port, host_port, Some(transport))
}

fn hot_reload_server(
    project: &Project,
    device_port: u16,
    host_port: u16,
    mut transport: Option<AdbReverse>,
) -> Result<u8, String> {
    let listener = TcpListener::bind(("127.0.0.1", host_port)).map_err(|error| {
        format!(
            "cannot bind hot reload server on 127.0.0.1:{host_port}: {error} (another `pam dev`? \
             set PAM_NATIVE_ANDROID_DEV_PORT to a free port)"
        )
    })?;
    println!(
        "Pam Native hot reload listening on 127.0.0.1:{host_port} (device port {device_port} for {}). Press Ctrl+C to stop.",
        debug_application_id(project)
    );
    run_dev_sync(
        project,
        listener,
        DevSurface::Android,
        serde_json::json!({"port": host_port}),
        |server| {
            if let Some(transport) = transport.as_mut() {
                transport.keep_alive(server.idle_for());
            }
        },
    )
}

/// `pam dev:serve`: the hot reload server alone, for a debug app that is
/// already installed (no Gradle build, no reinstall). It maps the device port
/// with `adb reverse` unless `PAM_NATIVE_DEV_NO_ADB=1`.
fn dev_serve(project_path: PathBuf) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    let package = debug_application_id(&project);
    let device_port = android_dev_port::device_port(&package);
    let host_port = android_dev_port::resolve(device_port)?;
    let adb = std::env::var_os("PAM_NATIVE_DEV_NO_ADB").is_none_or(|value| value != "1");
    let transport = if adb {
        let mut transport = AdbReverse::new(
            android_dev_adb::resolve_serial().ok(),
            package,
            device_port,
            host_port,
        );
        if let Err(error) = transport.establish() {
            println!("Android sync: {error}; adb reverse is retried every 3 s");
        }
        Some(transport)
    } else {
        None
    };
    hot_reload_server(&project, device_port, host_port, transport)
}

#[derive(Clone, Copy)]
enum DevSurface {
    Android,
    Ios,
}

impl DevSurface {
    fn label(self) -> &'static str {
        match self {
            Self::Android => "Android",
            Self::Ios => "iOS",
        }
    }

    fn event(self) -> crate::dev_event::SurfaceCode {
        match self {
            Self::Android => crate::dev_event::SurfaceCode::Android,
            Self::Ios => crate::dev_event::SurfaceCode::Ios,
        }
    }
}

/// Indexes the project, serves it to devices and republishes on every save.
/// Devices fetch only the files whose digest they do not hold.
fn run_dev_sync(
    project: &Project,
    listener: TcpListener,
    surface: DevSurface,
    ready: serde_json::Value,
    mut keep_alive: impl FnMut(&dev_sync::DevServer),
) -> Result<u8, String> {
    let label = surface.label();
    let started = Instant::now();
    let mut scanner = DevScanner::default();
    let initial = scanner.manifest(project)?;
    let total = initial.entries.iter().map(|entry| entry.size).sum::<u64>();
    println!(
        "{label} sync: indexed {} files ({}) in {} ms; the device fetches only files it does not hold",
        initial.entries.len(),
        dev_sync::format_bytes(total),
        started.elapsed().as_millis()
    );
    let mut ready = ready;
    ready["bundleVersion"] = serde_json::Value::String(initial.version.clone());
    let server = dev_sync::DevServer::start(listener, initial, label);
    crate::dev_event::emit(
        crate::dev_event::EventCode::SessionReady,
        surface.event(),
        &project.root,
        ready,
    );
    let mut fingerprint = dev_fingerprint(&project.root)?;
    loop {
        std::thread::sleep(Duration::from_millis(100));
        keep_alive(&server);
        let next = dev_fingerprint(&project.root)?;
        if next == fingerprint {
            continue;
        }
        fingerprint = next;
        let detected = Instant::now();
        crate::dev_event::emit(
            crate::dev_event::EventCode::ChangeDetected,
            surface.event(),
            &project.root,
            serde_json::json!({}),
        );
        let manifest = match scanner.manifest(project) {
            Ok(manifest) => manifest,
            Err(error) => {
                crate::dev_event::emit(
                    crate::dev_event::EventCode::ReloadFailed,
                    surface.event(),
                    &project.root,
                    serde_json::json!({"message": error}),
                );
                eprintln!("pam mobile dev: {error}");
                continue;
            }
        };
        let version = manifest.version.clone();
        let short = manifest.short_version().to_owned();
        let Some(changes) = server.publish(manifest, detected) else {
            continue;
        };
        crate::dev_event::emit(
            crate::dev_event::EventCode::ReloadStarted,
            surface.event(),
            &project.root,
            serde_json::json!({"bundleVersion": version, "changedFiles": changes.changed.len() + changes.removed.len()}),
        );
        println!(
            "{label} change {short}: {}, {} to send, indexed in {} ms",
            changes.summary(),
            dev_sync::format_bytes(changes.bytes),
            detected.elapsed().as_millis()
        );
        if changes.changed.iter().chain(&changes.removed).any(|path| {
            matches!(
                path.as_str(),
                "pam-native.json" | "composer.json" | "composer.lock"
            )
        }) {
            println!(
                "{label} note: native configuration changed; PHP reloads now, but restart `pam dev` after adding plugins, permissions or native modules"
            );
        }
        crate::dev_event::emit(
            crate::dev_event::EventCode::ReloadSucceeded,
            surface.event(),
            &project.root,
            serde_json::json!({"bundleVersion": version}),
        );
    }
}

/// Change detector polled every 100 ms: application sources (vendor
/// excluded, see [`project_fingerprint`]) plus Composer's installed list, so a
/// `composer update` republishes the vendor files it changed.
fn dev_fingerprint(root: &Path) -> Result<(u64, u128, u128), String> {
    let (count, latest) = project_fingerprint(root)?;
    let vendor = fs::metadata(root.join("vendor/composer/installed.json"))
        .and_then(|metadata| metadata.modified())
        .ok()
        .and_then(|modified| modified.duration_since(SystemTime::UNIX_EPOCH).ok())
        .map_or(0, |modified| modified.as_nanos());
    Ok((count, latest, vendor))
}

/// Keeps this session's `adb reverse` alive while the device is silent: a USB
/// replug, an `adb` server restart or a Wi-Fi reconnect drops reverse
/// mappings, and the device client keeps retrying until the mapping is back.
/// Every call names the device (`-s`), a mapping is only ever added (never
/// rebound), and the [`android_dev_adb::Teardown`] armed with the first
/// mapping stops the app before removing it when `pam dev` ends.
struct AdbReverse {
    serial: Option<String>,
    package: String,
    device_port: u16,
    host_port: u16,
    last_check: Instant,
    unreachable: bool,
    foreign: bool,
    teardown: Option<android_dev_adb::Teardown>,
}

impl AdbReverse {
    const CHECK_INTERVAL: Duration = Duration::from_secs(3);

    fn new(serial: Option<String>, package: String, device_port: u16, host_port: u16) -> Self {
        Self {
            serial,
            package,
            device_port,
            host_port,
            last_check: Instant::now(),
            unreachable: false,
            foreign: false,
            teardown: None,
        }
    }

    fn mapping(&self) -> String {
        format!("tcp:{} tcp:{}", self.device_port, self.host_port)
    }

    /// Adds the mapping (unless it is already there) and arms the teardown.
    fn establish(&mut self) -> Result<(), String> {
        if self.serial.is_none() {
            self.serial = Some(android_dev_adb::resolve_serial()?);
        }
        let serial = self.serial.clone().unwrap_or_default();
        android_dev_adb::ensure_reverse(&serial, self.device_port, self.host_port)?;
        if self.teardown.is_none() {
            self.teardown = Some(android_dev_adb::Teardown::arm(
                &serial,
                &self.package,
                self.device_port,
                self.host_port,
            ));
        }
        Ok(())
    }

    fn keep_alive(&mut self, idle: Duration) {
        // A connected device long-polls at least every 20 s; a recent
        // request proves the mapping works.
        if idle < Self::CHECK_INTERVAL || self.last_check.elapsed() < Self::CHECK_INTERVAL {
            return;
        }
        self.last_check = Instant::now();
        match self.establish() {
            Ok(()) => {
                if self.unreachable || self.foreign {
                    println!("Android sync: adb reverse {} is in place", self.mapping());
                }
                self.unreachable = false;
                self.foreign = false;
            }
            Err(error) if error.contains("another session") => {
                if !self.foreign {
                    println!("Android sync: {error}");
                    self.foreign = true;
                }
            }
            Err(_) => {
                if !self.unreachable {
                    println!("Android sync: device not reachable through adb; retrying every 3 s");
                    self.unreachable = true;
                }
            }
        }
    }
}

/// Development index of the files `stage_project_at` would stage (same
/// exclusions and limits), without copying them. Unchanged files (same size
/// and modification time) are not read again.
#[derive(Default)]
struct DevScanner {
    hashes: HashMap<PathBuf, (u64, SystemTime, [u8; 32])>,
}

impl DevScanner {
    fn manifest(&mut self, project: &Project) -> Result<dev_sync::Manifest, String> {
        self.manifest_at(&project.root, &project.manifest.entry)
    }

    fn manifest_at(&mut self, root: &Path, entry: &Path) -> Result<dev_sync::Manifest, String> {
        let exclusions = read_bundle_exclusions(root)?;
        let mut entries = Vec::new();
        let mut budget = CopyBudget::default();
        let mut seen = HashSet::new();
        self.visit(
            root,
            root,
            &exclusions,
            &mut budget,
            &mut entries,
            &mut seen,
        )?;
        self.hashes.retain(|path, _| seen.contains(path));
        if entry != Path::new("index.php") {
            let entry = entry.to_string_lossy().replace('\\', "/");
            if entry.contains('\'') {
                return Err("mobile entry cannot contain a single quote".to_owned());
            }
            entries.retain(|candidate: &dev_sync::Entry| candidate.path != "index.php");
            entries.push(dev_sync::Entry::memory(
                "index.php",
                format!("<?php\n\ndeclare(strict_types=1);\n\nrequire __DIR__.'/{entry}';\n")
                    .into_bytes(),
            ));
        }
        dev_sync::Manifest::new(entries)
    }

    fn visit(
        &mut self,
        root: &Path,
        current: &Path,
        exclusions: &[PathBuf],
        budget: &mut CopyBudget,
        entries: &mut Vec<dev_sync::Entry>,
        seen: &mut HashSet<PathBuf>,
    ) -> Result<(), String> {
        let mut children = fs::read_dir(current)
            .map_err(|error| format!("cannot read {}: {error}", current.display()))?
            .collect::<Result<Vec<_>, _>>()
            .map_err(|error| error.to_string())?;
        children.sort_by_key(fs::DirEntry::file_name);
        for child in children {
            let path = child.path();
            let relative = path
                .strip_prefix(root)
                .map_err(|error| error.to_string())?
                .to_path_buf();
            if ignored_project_path(&relative)
                || exclusions
                    .iter()
                    .any(|excluded| relative.starts_with(excluded))
            {
                continue;
            }
            let file_type = child
                .file_type()
                .map_err(|error| format!("cannot inspect {}: {error}", path.display()))?;
            if file_type.is_symlink() {
                return Err(format!(
                    "mobile application bundles cannot contain symlinks: {}",
                    relative.display()
                ));
            }
            if file_type.is_dir() {
                self.visit(root, &path, exclusions, budget, entries, seen)?;
                continue;
            }
            if !file_type.is_file() {
                continue;
            }
            let metadata = child
                .metadata()
                .map_err(|error| format!("cannot inspect {}: {error}", path.display()))?;
            let size = metadata.len();
            budget.files += 1;
            budget.bytes = budget.bytes.saturating_add(size);
            if size > MAX_FILE_BYTES {
                return Err(format!(
                    "hot reload file exceeds 8 MiB: {}",
                    relative.display()
                ));
            }
            if budget.files > MAX_PROJECT_FILES || budget.bytes > MAX_PROJECT_BYTES {
                return Err(
                    "mobile application exceeds the safe bundle file or size limits".to_owned(),
                );
            }
            let bundle_path = dev_bundle_path(&relative)?;
            let modified = metadata.modified().unwrap_or(SystemTime::UNIX_EPOCH);
            let sha256 = match self.hashes.get(&relative) {
                Some((cached_size, cached_modified, digest))
                    if *cached_size == size && *cached_modified == modified =>
                {
                    *digest
                }
                _ => {
                    let bytes = fs::read(&path)
                        .map_err(|error| format!("cannot read {}: {error}", path.display()))?;
                    if bytes.len() as u64 != size {
                        // Written while scanning: the next poll sees the final file.
                        return Err(format!(
                            "{} changed while it was indexed",
                            relative.display()
                        ));
                    }
                    let digest: [u8; 32] = Sha256::digest(&bytes).into();
                    self.hashes
                        .insert(relative.clone(), (size, modified, digest));
                    digest
                }
            };
            seen.insert(relative);
            entries.push(dev_sync::Entry {
                path: bundle_path,
                sha256,
                size,
                source: dev_sync::Source::File(path),
            });
        }
        Ok(())
    }
}

fn encode_bundle(root: &Path, maximum_bytes: usize, purpose: &str) -> Result<Vec<u8>, String> {
    let files = files_in(root)?;
    if files.is_empty() || files.len() > MAX_PROJECT_FILES {
        return Err(format!(
            "{purpose} bundle must contain between 1 and 10,000 files"
        ));
    }
    if !root.join("index.php").is_file() {
        return Err(format!("{purpose} bundle must contain index.php"));
    }
    let count = u32::try_from(files.len()).map_err(|_| "too many hot reload files".to_owned())?;
    let mut bytes = Vec::new();
    bytes.extend_from_slice(b"PNA1");
    bytes.extend_from_slice(&count.to_le_bytes());
    for file in files {
        let relative = file.strip_prefix(root).map_err(|error| error.to_string())?;
        let relative = dev_bundle_path(relative)?;
        let path = relative.as_bytes();
        let metadata = fs::symlink_metadata(&file)
            .map_err(|error| format!("cannot inspect {}: {error}", file.display()))?;
        if !metadata.file_type().is_file() {
            return Err(format!(
                "hot reload input must be a regular file: {}",
                file.display()
            ));
        }
        if metadata.len() > MAX_FILE_BYTES {
            return Err(format!("hot reload file exceeds 8 MiB: {}", file.display()));
        }
        let contents =
            fs::read(&file).map_err(|error| format!("cannot read {}: {error}", file.display()))?;
        let path_length =
            u16::try_from(path.len()).map_err(|_| "hot reload path is too long".to_owned())?;
        let content_length =
            u32::try_from(contents.len()).map_err(|_| "hot reload file is too large".to_owned())?;
        bytes.extend_from_slice(&path_length.to_le_bytes());
        bytes.extend_from_slice(path);
        bytes.extend_from_slice(&content_length.to_le_bytes());
        bytes.extend_from_slice(&contents);
        if bytes.len() > maximum_bytes {
            return Err(format!("{purpose} bundle exceeds {maximum_bytes} bytes"));
        }
    }
    Ok(bytes)
}

fn build_update_bundle((project_path, output): (PathBuf, PathBuf)) -> Result<u8, String> {
    let project = load_project(&project_path)?;
    let staging = std::env::temp_dir().join(format!(
        "pam-native-update-{}-{}",
        std::process::id(),
        SystemTime::now()
            .duration_since(SystemTime::UNIX_EPOCH)
            .unwrap_or_default()
            .as_nanos()
    ));
    // Update bundles reach installed (release) apps, which run strict.
    set_release_staging(true);
    let result = (|| {
        stage_project_at(&project, &staging, true)?;
        let bundle = encode_bundle(&staging, MAX_UPDATE_BUNDLE_BYTES, "update")?;
        let destination = if output.is_absolute() {
            output
        } else {
            project.root.join(output)
        };
        write_atomic(&destination, &bundle)?;
        println!(
            "PAM Native update bundle\nPath   {}\nSHA256 {:x}\nBytes  {}",
            destination.display(),
            Sha256::digest(&bundle),
            bundle.len()
        );
        Ok(0)
    })();
    if staging.is_dir() {
        fs::remove_dir_all(&staging).map_err(|error| {
            format!("cannot clean update staging {}: {error}", staging.display())
        })?;
    }
    result
}

fn dev_bundle_path(path: &Path) -> Result<String, String> {
    validate_relative_path(path)?;
    let mut parts = Vec::new();
    for component in path.components() {
        let Component::Normal(value) = component else {
            return Err(format!("unsafe hot reload path {}", path.display()));
        };
        let value = value
            .to_str()
            .ok_or_else(|| format!("hot reload path is not UTF-8: {}", path.display()))?;
        if value.is_empty()
            || value.len() > 255
            || !value
                .bytes()
                .all(|byte| byte.is_ascii_alphanumeric() || b"._-".contains(&byte))
        {
            return Err(format!("unsafe hot reload path {}", path.display()));
        }
        parts.push(value);
    }
    let relative = parts.join("/");
    if relative.len() > u16::MAX as usize {
        return Err("hot reload path is too long".to_owned());
    }
    Ok(relative)
}

fn project_fingerprint(root: &Path) -> Result<(u64, u128), String> {
    fn visit(
        project_root: &Path,
        directory: &Path,
        count: &mut u64,
        latest: &mut u128,
    ) -> Result<(), String> {
        for entry in fs::read_dir(directory).map_err(|error| error.to_string())? {
            let entry = entry.map_err(|error| error.to_string())?;
            let path = entry.path();
            let relative = path.strip_prefix(project_root).unwrap_or(&path);
            if ignored_project_path(relative)
                || relative
                    .components()
                    .any(|component| component.as_os_str() == "vendor")
                || path.extension() == Some(OsStr::new("log"))
            {
                continue;
            }
            let metadata = entry.metadata().map_err(|error| error.to_string())?;
            if metadata.is_dir() {
                visit(project_root, &path, count, latest)?;
            } else if metadata.is_file() {
                *count = count.saturating_add(metadata.len()).saturating_add(1);
                let changed = metadata
                    .modified()
                    .unwrap_or(SystemTime::UNIX_EPOCH)
                    .duration_since(SystemTime::UNIX_EPOCH)
                    .unwrap_or_default()
                    .as_nanos();
                *latest = (*latest).max(changed);
            }
        }
        Ok(())
    }
    let mut count = 0;
    let mut latest = 0;
    visit(root, root, &mut count, &mut latest)?;
    // Composer path repositories symlink a local package into vendor/: a
    // component library or plugin being developed next to the app. Watch
    // those sources too, so editing them hot-reloads like app code.
    for package in linked_vendor_packages(root) {
        visit(&package, &package, &mut count, &mut latest)?;
    }
    Ok((count, latest))
}

/// `vendor/<vendor>/<package>` entries that are symlinks (Composer path
/// repositories), resolved to their source directories.
fn linked_vendor_packages(root: &Path) -> Vec<PathBuf> {
    let Ok(vendors) = fs::read_dir(root.join("vendor")) else {
        return Vec::new();
    };
    let mut packages = Vec::new();
    for vendor in vendors.flatten() {
        if !vendor.file_type().is_ok_and(|kind| kind.is_dir()) {
            continue;
        }
        for package in fs::read_dir(vendor.path()).into_iter().flatten().flatten() {
            if package.file_type().is_ok_and(|kind| kind.is_symlink())
                && let Ok(target) = fs::canonicalize(package.path())
                && target.is_dir()
            {
                packages.push(target);
            }
        }
    }
    packages.sort();
    packages
}

fn display_abis(abis: &[AndroidAbi]) -> String {
    abis.iter()
        .map(|abi| abi.android())
        .collect::<Vec<_>>()
        .join(",")
}

fn write_atomic(path: &Path, contents: &[u8]) -> Result<(), String> {
    // Generated Android and iOS source files participate in Gradle/Xcode's
    // incremental build graph. Replacing an identical file needlessly rebuilds
    // the host and every target that imports it.
    if fs::metadata(path)
        .is_ok_and(|metadata| metadata.is_file() && metadata.len() == contents.len() as u64)
        && fs::read(path).is_ok_and(|previous| previous == contents)
    {
        return Ok(());
    }
    let parent = path
        .parent()
        .ok_or_else(|| format!("{} has no parent directory", path.display()))?;
    fs::create_dir_all(parent)
        .map_err(|error| format!("cannot create {}: {error}", parent.display()))?;
    let temporary = parent.join(format!(
        ".{}.pam-tmp-{}",
        path.file_name().unwrap_or_default().to_string_lossy(),
        std::process::id()
    ));
    fs::write(&temporary, contents)
        .map_err(|error| format!("cannot write {}: {error}", temporary.display()))?;
    fs::rename(&temporary, path)
        .map_err(|error| format!("cannot activate {}: {error}", path.display()))
}

fn print_usage() {
    eprintln!(
        "PAM Native commands:\n  doctor, audit, dev, dev:serve, build, run, package, release, production:certify, sign\n  devices, logs, screenshot, devtools, diagnostics\n  prepare, codegen, benchmark, profile, safe-area-lint <frame>... [--insets l,t,r,b] [--viewport WxH] [--json] [--explicit-only]\n  plugin:list, plugin:doctor\n  update:bundle [project] [output]\n  runtime:list, runtime:info, runtime:use, runtime:install, runtime:update\n  make:screen, make:component, make:feature, make:native-view\n  ios:prepare, ios:doctor, ios:dev, ios:build, ios:run, ios:package, ios:sign, ios:devices, ios:logs, ios:screenshot, ios:devtools, ios:diagnostics\n  tvos:prepare, tvos:build, tvos:run\n  tizen:build, tizen:package, tizen:run, webos:build, webos:package, webos:run, web:build"
    );
}

#[cfg(test)]
mod tests {
    use super::*;

    #[cfg(unix)]
    #[test]
    fn gradle_runs_stream_and_return_a_build_failure_at_once() {
        let mut runs = 0;
        let started = std::time::Instant::now();
        let status = gradle_status_with_retry(|| {
            runs += 1;
            let mut command = Command::new("sh");
            command.args(["-c", "echo compiling; echo 'BUILD FAILED' >&2; exit 1"]);
            command
        })
        .unwrap();
        assert!(!status.success());
        assert_eq!(runs, 1, "a build failure is not retried");
        assert!(started.elapsed() < std::time::Duration::from_secs(5));
        let ok = gradle_status_with_retry(|| {
            let mut command = Command::new("sh");
            command.args(["-c", "echo done"]);
            command
        })
        .unwrap();
        assert!(ok.success());
    }

    #[test]
    fn only_repository_hiccups_retry_gradle() {
        assert!(transient_repository_error(
            "Could not GET 'https://repo.maven.apache.org/x.pom'. Received status code 429 from server: Too Many Requests"
        ));
        assert!(transient_repository_error(
            "Received status code 502 from server: Bad Gateway"
        ));
        assert!(transient_repository_error(
            "java.net.SocketTimeoutException: Read timed out"
        ));
        assert!(!transient_repository_error(
            "Received status code 404 from server: Not Found"
        ));
        assert!(!transient_repository_error(
            "e: Unresolved reference: foo\nBUILD FAILED"
        ));
    }

    #[test]
    fn ios_runtime_comes_from_the_pinned_manifest_or_its_immutable_release() {
        let home =
            std::env::temp_dir().join(format!("pam-ios-runtime-source-{}", std::process::id()));
        let _ = fs::remove_dir_all(&home);
        fs::create_dir_all(home.join("runtime")).unwrap();
        let (url, pinned) = ios_runtime_source(&home, "8.5.12-r1");
        assert!(
            url.ends_with("/runtime-ios-8.5.12-r1/pam-ios-runtime-8.5.12-r1.tar.gz"),
            "{url}"
        );
        assert_eq!(
            pinned, None,
            "without a manifest the release's .sha256 is used"
        );
        let sha = "A".repeat(64);
        fs::write(
            home.join("runtime/ios-runtimes.json"),
            format!(r#"{{"schemaVersion":1,"runtimes":{{"8.5.12-r1":{{"url":"https://example.test/x.tar.gz","sha256":"{sha}"}}}}}}"#),
        )
        .unwrap();
        let (url, pinned) = ios_runtime_source(&home, "8.5.12-r1");
        assert_eq!(url, "https://example.test/x.tar.gz");
        assert_eq!(pinned.as_deref(), Some("a".repeat(64).as_str()));
        // Another runtime id still falls back to its own release.
        assert!(
            ios_runtime_source(&home, "8.4.27-r1")
                .0
                .contains("runtime-ios-8.4.27-r1")
        );
        let _ = fs::remove_dir_all(&home);
    }

    #[test]
    fn host_php_gets_its_own_ini_scan_dir_back() {
        let removed = |command: &Command| {
            command
                .get_envs()
                .any(|(key, value)| key == "PHP_INI_SCAN_DIR" && value.is_none())
        };
        // PAM blanks it for package executables: a distribution PHP then
        // loads no conf.d extension (no tokenizer for the component prebuild).
        assert!(removed(&php_command_with_scan_dir("php", Some("".into()))));
        assert!(!removed(&php_command_with_scan_dir(
            "php",
            Some("/etc/php/conf.d".into())
        )));
        assert!(!removed(&php_command_with_scan_dir("php", None)));
    }

    #[test]
    fn every_play_abi_builds_natively_by_default() {
        assert_eq!(
            display_abis(&default_abis()),
            "arm64-v8a,armeabi-v7a,x86,x86_64"
        );
        for (name, abi, target, clang) in [
            (
                "armeabi-v7a",
                AndroidAbi::ArmV7,
                "armv7-linux-androideabi",
                "armv7a-linux-androideabi24-clang",
            ),
            (
                "x86",
                AndroidAbi::X86,
                "i686-linux-android",
                "i686-linux-android24-clang",
            ),
        ] {
            let parsed = AndroidAbi::parse(name).expect("32-bit ABI");
            assert_eq!(parsed, abi);
            assert!(parsed.is_32_bit());
            assert_eq!(parsed.android(), name);
            assert_eq!(parsed.rust_target(), target);
            assert_eq!(parsed.clang(), clang);
        }
        assert!(!AndroidAbi::Arm64.is_32_bit() && !AndroidAbi::X86_64.is_32_bit());
        assert_eq!(AndroidAbi::parse("i686"), Ok(AndroidAbi::X86));
        assert!(AndroidAbi::parse("mips").is_err());
    }

    #[test]
    fn device_builds_need_only_their_abi_runtime_and_store_builds_need_all_four() {
        let root = std::env::temp_dir().join(format!(
            "pam-native-runtime-abis-{}-{}",
            std::process::id(),
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        // A PAM runtime from before the 32-bit slices: arm64-v8a and x86_64.
        for abi in [AndroidAbi::Arm64, AndroidAbi::X86_64] {
            let slice = root.join(abi.android());
            for file in [
                "lib/libphp.a",
                "include/php/main/php.h",
                "include/php/sapi/embed/php_embed.h",
            ] {
                let path = slice.join(file);
                fs::create_dir_all(path.parent().expect("parent")).expect("runtime dir");
                fs::write(&path, b"x").expect("runtime file");
            }
        }
        // `pam dev` / `pam run` on an x86_64 emulator or an arm64 phone.
        assert!(missing_runtime_abis(&root, &[AndroidAbi::X86_64]).is_empty());
        assert!(missing_runtime_abis(&root, &[AndroidAbi::Arm64]).is_empty());
        // `pam build` / `pam release` for the stores.
        assert_eq!(
            missing_runtime_abis(&root, &default_abis()),
            vec![AndroidAbi::ArmV7, AndroidAbi::X86]
        );
        fs::remove_dir_all(&root).expect("cleanup");

        let store = missing_runtime_message("8.5.12", AndroidAbi::ArmV7, "");
        assert!(store.contains("missing for armeabi-v7a"), "{store}");
        assert!(store.contains("pam self-update"), "{store}");
        assert!(store.contains("--abi arm64-v8a --abi x86_64"), "{store}");
        let device = missing_runtime_message("8.5.12", AndroidAbi::X86_64, " (expected /r)");
        assert!(
            device.ends_with("missing for x86_64 (expected /r)"),
            "{device}"
        );
    }

    #[test]
    fn branch_installs_use_the_cli_release_for_plugin_checks() {
        let cli = parse_release_version(env!("CARGO_PKG_VERSION")).expect("cli version");
        assert_eq!(
            installed_release_version("dev-feat/ios-build").unwrap(),
            cli
        );
        assert_eq!(installed_release_version("1.x-dev").unwrap(), cli);
        assert_eq!(installed_release_version("v1.43.2").unwrap(), (1, 43, 2));
        assert!(installed_release_version("banana").is_err());
    }

    #[test]
    fn ios_launch_screen_assets_follow_the_splash_appearance() {
        let colors = ios_color_set(0xF7F6F2, 0x111511);
        assert!(colors.contains("\"red\" : \"0xF7\""));
        assert!(colors.contains("\"blue\" : \"0x11\""));
        assert!(colors.contains("\"value\" : \"dark\""));
        serde_json::from_str::<serde_json::Value>(&colors).expect("valid colour set");
        let mut png = b"\x89PNG\r\n\x1a\n\0\0\0\rIHDR".to_vec();
        png.extend_from_slice(&360u32.to_be_bytes());
        png.extend_from_slice(&360u32.to_be_bytes());
        assert_eq!(ios_splash_scale(&png, 120), 3);
        assert_eq!(ios_splash_scale(&png, 240), 2);
        assert_eq!(ios_splash_scale(&png, 24), 3);
        assert_eq!(ios_splash_scale(b"not a png", 96), 3);
        let images = format!(
            "{{\"images\":[{},{}]}}",
            ios_image_entry("logo@3x.png", 3, false),
            ios_image_entry("logo-dark@3x.png", 3, true)
        );
        let parsed: serde_json::Value = serde_json::from_str(&images).expect("valid image set");
        assert_eq!(parsed["images"][1]["appearances"][0]["value"], "dark");
        let template = fs::read_to_string(Path::new(env!("CARGO_MANIFEST_DIR")).join(
            "../../ios-host/App/PamLaunch.xcassets/PamSplashBackground.colorset/Contents.json",
        ))
        .expect("bundled launch colour set");
        assert_eq!(template, ios_color_set(0xFFFFFF, 0x121212));
    }

    #[test]
    fn dev_error_overlay_accepts_flags_and_always() {
        let parse = |value: &str| {
            serde_json::from_str::<NativeManifest>(&format!(
                r#"{{"version":1,"applicationId":"dev.pam.errors","name":"Errors","entry":"index.php","devErrorOverlay":{value}}}"#
            ))
            .map(|manifest| manifest.dev_error_overlay)
        };
        assert_eq!(parse("true").expect("true"), DevErrorOverlay::Debug);
        assert_eq!(parse("false").expect("false"), DevErrorOverlay::Off);
        assert_eq!(
            parse("\"always\"").expect("always"),
            DevErrorOverlay::Always
        );
        assert!(parse("\"sometimes\"").is_err());
        let default: NativeManifest = serde_json::from_str(
            r#"{"version":1,"applicationId":"dev.pam.errors","name":"Errors","entry":"index.php"}"#,
        )
        .expect("default manifest");
        assert_eq!(default.dev_error_overlay, DevErrorOverlay::Debug);
        assert!(
            error_overlay_resources(DevErrorOverlay::Always)
                .contains("<integer name=\"pam_dev_error_overlay\">2</integer>")
        );
        assert_eq!(
            error_overlay_resources(DevErrorOverlay::Debug),
            fs::read_to_string(
                Path::new(env!("CARGO_MANIFEST_DIR"))
                    .join("../../android/app/src/main/res/values/pam_error_overlay.xml")
            )
            .expect("bundled overlay resource"),
        );
    }

    #[test]
    fn worktree_native_homes_are_source_checkouts() {
        let root = std::env::temp_dir().join(format!(
            "pam-native-worktree-home-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        fs::create_dir_all(&root).expect("native home");
        assert!(!is_source_checkout(&root));
        fs::write(
            root.join(".git"),
            b"gitdir: /elsewhere/.git/worktrees/home\n",
        )
        .expect("worktree marker");
        assert!(is_source_checkout(&root));
        let engine = native_engine_path(&root, AndroidAbi::Arm64);
        fs::create_dir_all(engine.parent().expect("engine parent")).expect("engine dir");
        fs::write(&engine, b"engine").expect("engine");
        assert!(engine_ready_at(&root, AndroidAbi::Arm64));
        fs::remove_file(root.join(".git")).expect("remove marker");
        fs::create_dir(root.join(".git")).expect("checkout marker");
        assert!(is_source_checkout(&root));
        fs::remove_dir_all(&root).expect("cleanup");
    }

    #[test]
    fn runtime_extension_audit_runs_the_sdk_audit_class() {
        assert!(
            RUNTIME_EXTENSION_AUDIT.contains("'Pam\\\\Native\\\\Tooling\\\\MobileRuntimeAudit'")
        );
        assert!(RUNTIME_EXTENSION_AUDIT.contains("PAM_NATIVE_RUNTIME_EXTENSIONS"));
        assert!(
            Path::new(env!("CARGO_MANIFEST_DIR"))
                .join("../../packages/native/src/Tooling/MobileRuntimeAudit.php")
                .is_file()
        );
    }

    #[test]
    fn hot_reload_watches_sources_without_reloading_for_logs_or_vendor() {
        let root = std::env::temp_dir().join(format!(
            "pam-hot-reload-watch-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        fs::create_dir_all(root.join("src")).expect("source directory");
        fs::create_dir_all(root.join("vendor/package")).expect("vendor directory");
        fs::write(root.join("index.php"), b"<?php").expect("entry");

        let original = project_fingerprint(&root).expect("initial fingerprint");
        fs::write(root.join("community-dev.log"), b"Reload ready\n").expect("development log");
        fs::write(root.join("vendor/package/Library.php"), b"<?php").expect("dependency");
        assert_eq!(
            project_fingerprint(&root).expect("ignored changes"),
            original
        );

        fs::write(root.join("src/App.php"), b"<?php class App {}").expect("source change");
        assert_ne!(
            project_fingerprint(&root).expect("source fingerprint"),
            original
        );
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[cfg(unix)]
    #[test]
    fn hot_reload_watches_composer_path_packages_linked_into_vendor() {
        let base = std::env::temp_dir().join(format!(
            "pam-hot-reload-linked-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let root = base.join("app");
        let library = base.join("ui/components");
        fs::create_dir_all(root.join("vendor/acme")).expect("vendor directory");
        fs::create_dir_all(&library).expect("library");
        fs::write(library.join("Button.pam"), b"<?php").expect("component");
        std::os::unix::fs::symlink(base.join("ui"), root.join("vendor/acme/ui"))
            .expect("path repository link");

        let original = project_fingerprint(&root).expect("initial fingerprint");
        fs::write(library.join("Button.pam"), b"<?php // edited").expect("library edit");
        assert_ne!(
            project_fingerprint(&root).expect("library fingerprint"),
            original
        );
        fs::remove_dir_all(base).expect("cleanup");
    }

    #[test]
    fn release_run_uses_the_minified_locally_installable_variant() {
        assert_eq!(BuildMode::Release.gradle_task(true), "assembleBenchmark");
        assert_eq!(BuildMode::Release.directory(true), "benchmark");
        assert_eq!(BuildMode::Release.artifact_label(false), "release");
        assert_eq!(BuildMode::Release.artifact_label(true), "benchmark");
        assert_eq!(BuildMode::Release.gradle_task(false), "assembleRelease");
        assert_eq!(BuildMode::Release.directory(false), "release");
    }

    #[test]
    fn hot_reload_manifest_indexes_the_staged_tree_without_a_bundle_size_limit() {
        let root = std::env::temp_dir().join(format!(
            "pam-hot-reload-manifest-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        fs::create_dir_all(root.join("src")).expect("bundle source");
        fs::create_dir_all(root.join("vendor/acme/large")).expect("vendor");
        fs::create_dir_all(root.join(".pam-native/android")).expect("host workspace");
        fs::write(root.join("index.php"), b"<?php").expect("entry");
        fs::write(root.join("src/App.php"), b"<?php class App {}").expect("component");
        fs::write(root.join(".pam-native/android/ignored.php"), b"<?php").expect("ignored");
        // 24 MiB of vendor files: larger than the former 16 MiB bundle cap.
        for index in 0..4 {
            fs::write(
                root.join(format!("vendor/acme/large/Part{index}.php")),
                vec![b'a' + index as u8; 6 * 1024 * 1024],
            )
            .expect("large vendor file");
        }

        let mut scanner = DevScanner::default();
        let first = scanner
            .manifest_at(&root, Path::new("index.php"))
            .expect("first manifest");
        assert_eq!(
            first
                .entries
                .iter()
                .map(|entry| entry.path.as_str())
                .collect::<Vec<_>>(),
            [
                "index.php",
                "src/App.php",
                "vendor/acme/large/Part0.php",
                "vendor/acme/large/Part1.php",
                "vendor/acme/large/Part2.php",
                "vendor/acme/large/Part3.php",
            ]
        );
        assert!(first.entries.iter().map(|entry| entry.size).sum::<u64>() > 16 * 1024 * 1024);
        let second = scanner
            .manifest_at(&root, Path::new("index.php"))
            .expect("cached manifest");
        assert_eq!(first.version, second.version);

        std::thread::sleep(Duration::from_millis(20));
        fs::write(root.join("src/App.php"), b"<?php class App { }").expect("edit");
        let edited = scanner
            .manifest_at(&root, Path::new("index.php"))
            .expect("edited manifest");
        let changes = edited.changes_from(Some(&first));
        assert_eq!(changes.changed, ["src/App.php"]);
        assert!(changes.removed.is_empty());

        let shimmed = DevScanner::default()
            .manifest_at(&root, Path::new("src/App.php"))
            .expect("entry shim");
        let shim = shimmed
            .entries
            .iter()
            .find(|entry| entry.path == "index.php")
            .expect("generated index");
        let dev_sync::Source::Memory(bytes) = &shim.source else {
            panic!("generated entry must be served from memory");
        };
        assert!(String::from_utf8_lossy(bytes).contains("require __DIR__.'/src/App.php';"));

        fs::write(root.join("inválido.php"), b"<?php").expect("unsafe path fixture");
        assert!(
            DevScanner::default()
                .manifest_at(&root, Path::new("index.php"))
                .unwrap_err()
                .contains("unsafe hot reload path")
        );
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn android_bundle_pack_moves_php_code_into_one_indexed_asset() {
        let assets = std::env::temp_dir().join(format!(
            "pam-bundle-pack-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let root = assets.join("pam");
        fs::create_dir_all(root.join("src/Screens")).expect("source");
        fs::create_dir_all(root.join("pam-prebuilt/components")).expect("prebuilt");
        fs::create_dir_all(root.join("assets")).expect("assets");
        fs::write(root.join("index.php"), b"<?php require 'src/App.php';").expect("entry");
        fs::write(root.join("src/Screens/Inbox.pam"), b"<template />").expect("component");
        fs::write(root.join("pam-prebuilt/components/a.json"), b"{}").expect("cache");
        fs::write(root.join("assets/logo.svg"), b"<svg/>").expect("asset");
        fs::write(root.join("manifest.sha256"), b"abc\n").expect("manifest");

        write_bundle_pack(&root, &assets.join(ANDROID_BUNDLE_PACK)).expect("pack");

        let pack = fs::read(assets.join(ANDROID_BUNDLE_PACK)).expect("pack bytes");
        assert!(pack.starts_with(b"PNB1"));
        let index_length = u32::from_le_bytes(pack[4..8].try_into().expect("length")) as usize;
        let index = std::str::from_utf8(&pack[8..8 + index_length]).expect("utf-8 index");
        let lines = index.lines().collect::<Vec<_>>();
        assert_eq!(
            lines
                .iter()
                .map(|line| {
                    let parts = line.splitn(4, ' ').collect::<Vec<_>>();
                    if parts[0] == "c" {
                        "c".to_owned()
                    } else {
                        format!("{} {}", parts[2], parts[3])
                    }
                })
                .collect::<Vec<_>>(),
            [
                "a assets/logo.svg",
                "a manifest.sha256",
                "c",
                "p index.php",
                "p pam-prebuilt/components/a.json",
                "p src/Screens/Inbox.pam",
            ]
        );
        let chunk = lines[2].split(' ').collect::<Vec<_>>();
        let compressed = chunk[1].parse::<usize>().expect("compressed");
        let data = &pack[8 + index_length..];
        assert_eq!(data.len(), compressed);
        let inflated = miniz_oxide::inflate::decompress_to_vec(data).expect("raw deflate chunk");
        assert_eq!(
            inflated.len(),
            chunk[2].parse::<usize>().expect("uncompressed")
        );
        assert_eq!(
            inflated,
            b"<?php require 'src/App.php';{}<template />".as_slice()
        );
        assert!(index.starts_with(&format!(
            "{:x} 6 a assets/logo.svg\n",
            Sha256::digest(b"<svg/>")
        )));
        // Packed files leave the plain asset tree; APK-read assets stay.
        assert!(root.join("assets/logo.svg").is_file());
        assert!(root.join("manifest.sha256").is_file());
        assert!(!root.join("index.php").exists());
        assert!(!root.join("src").exists());
        assert!(!root.join("pam-prebuilt").exists());
        fs::remove_dir_all(assets).expect("cleanup");
    }

    #[test]
    fn hot_reload_manifest_rejects_oversized_files_and_symlinks() {
        let root = std::env::temp_dir().join(format!(
            "pam-hot-reload-limits-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        fs::create_dir_all(&root).expect("bundle source");
        fs::write(root.join("index.php"), b"<?php").expect("entry");
        let oversized = fs::File::create(root.join("large.bin")).expect("large fixture");
        oversized
            .set_len(MAX_FILE_BYTES + 1)
            .expect("sparse large fixture");
        assert!(
            DevScanner::default()
                .manifest_at(&root, Path::new("index.php"))
                .unwrap_err()
                .contains("exceeds 8 MiB")
        );
        fs::remove_file(root.join("large.bin")).expect("remove large fixture");

        #[cfg(unix)]
        {
            std::os::unix::fs::symlink(root.join("index.php"), root.join("linked.php"))
                .expect("symlink fixture");
            assert!(
                DevScanner::default()
                    .manifest_at(&root, Path::new("index.php"))
                    .unwrap_err()
                    .contains("cannot contain symlinks")
            );
        }
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn mobile_audit_uses_stable_integer_contracts() {
        assert_eq!(MobileAuditSeverity::Info as u8, 1);
        assert_eq!(MobileAuditSeverity::Warning as u8, 2);
        assert_eq!(MobileAuditSeverity::High as u8, 3);
        assert_eq!(MobileAuditSeverity::Critical as u8, 4);
        let findings = vec![MobileAuditFinding::new(
            MobileAuditSeverity::High,
            "android.sensitive-permission",
            "application:android.permission.CAMERA",
            "Sensitive authority.",
            "Remove it.",
        )];
        let report = MobileAuditReport {
            schema_version: 1,
            surface_code: 2,
            result_code: 2,
            deny_severity_code: MobileAuditSeverity::High as u8,
            application_identifier: "app.pam.audit",
            counts: mobile_audit_counts(&findings),
            findings: &findings,
        };
        let value = serde_json::to_value(report).expect("audit JSON");
        assert_eq!(value["schemaVersion"], 1);
        assert_eq!(value["surfaceCode"], 2);
        assert_eq!(value["resultCode"], 2);
        assert_eq!(value["denySeverityCode"], 3);
        assert_eq!(value["counts"]["high"], 1);
        assert_eq!(value["findings"][0]["severityCode"], 3);
        assert!(value["findings"][0].get("severity").is_none());
    }

    #[test]
    fn plugin_capabilities_are_bounded_and_independent() {
        assert!(
            validate_plugin_capabilities(
                "community/camera",
                "required",
                &["runtime.modules.v1".to_owned(), "wire.binary.v1".to_owned()],
            )
            .is_ok()
        );
        assert!(
            validate_plugin_capabilities(
                "community/camera",
                "required",
                &[
                    "runtime.modules.v1".to_owned(),
                    "runtime.modules.v1".to_owned()
                ],
            )
            .is_err()
        );
        assert!(
            validate_plugin_capabilities(
                "community/camera",
                "required",
                &["pushinbr/pam-native-image".to_owned()],
            )
            .is_err()
        );
    }

    #[test]
    fn validates_bounded_native_devtools_envelopes() {
        let snapshot = serde_json::json!({
            "schemaVersion": 1,
            "surfaceCode": 2,
            "capturedAtUnixMs": 1,
            "timeline": [{"kindCode": 3, "durationMicros": 0, "failed": true}],
        });
        assert!(validate_native_diagnostic_snapshot(&snapshot).is_ok());

        let oversized = serde_json::json!({
            "schemaVersion": 1,
            "surfaceCode": 2,
            "capturedAtUnixMs": 1,
            "timeline": vec![serde_json::json!({}); 9],
        });
        assert!(validate_native_diagnostic_snapshot(&oversized).is_err());
        assert!(
            validate_native_diagnostic_snapshot(&serde_json::json!({
                "schemaVersion": 1,
                "surfaceCode": 3,
                "capturedAtUnixMs": 1,
                "timeline": [],
            }))
            .is_err()
        );
    }

    #[test]
    fn ios_diagnostics_schemes_are_stable_and_application_scoped() {
        let first = ios_diagnostics_scheme("app.pam.first");
        assert_eq!(first, ios_diagnostics_scheme("app.pam.first"));
        assert_ne!(first, ios_diagnostics_scheme("app.pam.second"));
        assert!(first.starts_with("pam-native-"));
        assert_eq!(first.len(), 23);
        assert!(
            first[11..]
                .bytes()
                .all(|byte| byte.is_ascii_hexdigit() && !byte.is_ascii_uppercase())
        );
    }

    #[test]
    fn parses_and_scopes_android_physical_device_diagnostics() {
        let options = parse_native_diagnostics_options(
            [
                OsString::from("fixture"),
                OsString::from("--device"),
                OsString::from("adb-R58M1234._adb-tls-connect._tcp"),
            ]
            .into_iter(),
        )
        .unwrap();
        assert_eq!(options.project, PathBuf::from("fixture"));
        assert_eq!(
            options.device.as_deref(),
            Some("adb-R58M1234._adb-tls-connect._tcp")
        );
        let command = adb_for(options.device.as_deref());
        assert_eq!(
            command.get_args().collect::<Vec<_>>(),
            [
                OsStr::new("-s"),
                OsStr::new("adb-R58M1234._adb-tls-connect._tcp")
            ]
        );

        assert!(
            parse_native_diagnostics_options([OsString::from("--device")].into_iter()).is_err()
        );
        assert!(
            parse_native_diagnostics_options(
                [OsString::from("--device"), OsString::from("serial/escape")].into_iter()
            )
            .is_err()
        );
        assert!(!valid_android_device_serial(""));
        assert!(!valid_android_device_serial(&"a".repeat(129)));
    }

    #[test]
    fn mobile_audit_classifies_sensitive_native_authority() {
        let mut findings = Vec::new();
        audit_android_permission(
            "application",
            "android.permission.MANAGE_EXTERNAL_STORAGE",
            &mut findings,
        );
        audit_android_permission(
            "community/camera",
            "android.permission.CAMERA",
            &mut findings,
        );
        audit_android_permission("application", "android.permission.INTERNET", &mut findings);
        assert_eq!(findings[0].severity(), MobileAuditSeverity::Critical);
        assert_eq!(findings[1].severity(), MobileAuditSeverity::High);
        assert_eq!(findings[2].severity(), MobileAuditSeverity::Info);
        assert_eq!(
            ios_usage_severity("NSUserTrackingUsageDescription"),
            MobileAuditSeverity::Critical
        );
        assert_eq!(
            ios_usage_severity("NSFaceIDUsageDescription"),
            MobileAuditSeverity::High
        );
    }

    #[test]
    fn parses_mobile_audit_ci_policy() {
        let options = parse_mobile_audit_options(
            [
                OsString::from("fixture"),
                OsString::from("--json"),
                OsString::from("--deny-high"),
            ]
            .into_iter(),
        )
        .expect("audit options");
        assert_eq!(options.project, Path::new("fixture"));
        assert!(options.json);
        assert_eq!(options.deny, MobileAuditSeverity::High);
        assert!(parse_mobile_audit_options([OsString::from("--unknown")].into_iter()).is_err());
    }

    #[test]
    fn detects_supported_java_major_versions() {
        assert_eq!(java_major_version("openjdk version \"17.0.12\""), Some(17));
        assert_eq!(java_major_version("java version \"1.8.0_402\""), Some(8));
        assert_eq!(java_major_version("openjdk version \"21\""), Some(21));
        assert_eq!(java_major_version("not java"), None);
    }

    #[test]
    fn generator_names_are_safe_and_human_readable() {
        assert!(valid_pascal_name("Checkout"));
        assert!(valid_pascal_name("HTTPClient2"));
        assert!(!valid_pascal_name("checkout"));
        assert!(!valid_pascal_name("../Checkout"));
        assert_eq!(kebab_case("CheckoutForm"), "checkout-form");
        assert_eq!(kebab_case("HTTPClient"), "http-client");
        assert!(valid_mime_type("image/*"));
        assert!(valid_mime_type("application/vnd.example+json"));
        assert!(!valid_mime_type("image"));
        assert!(!valid_mime_type("image/<script>"));
    }

    #[test]
    fn screenshot_paths_are_scoped_and_pngs_are_validated() {
        let options = parse_screenshot_options(
            [
                OsString::from("project"),
                OsString::from("--output"),
                OsString::from("artifacts/home.png"),
                OsString::from("--force"),
            ]
            .into_iter(),
            "android.png",
        )
        .expect("screenshot options");
        assert_eq!(options.project, PathBuf::from("project"));
        assert_eq!(options.output, PathBuf::from("artifacts/home.png"));
        assert!(options.force);
        assert!(
            parse_screenshot_options(
                [OsString::from("--output"), OsString::from("../escape.png")].into_iter(),
                "android.png",
            )
            .is_err()
        );

        let root = std::env::temp_dir().join(format!(
            "pam-screenshot-test-{}-{}",
            std::process::id(),
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        fs::create_dir_all(&root).expect("test project");
        // macOS temp dirs live behind the /var -> /private/var link.
        let root = root.canonicalize().expect("canonical test project");
        let mut png = b"\x89PNG\r\n\x1a\n".to_vec();
        png.extend_from_slice(&[0, 0, 0, 13]);
        png.extend_from_slice(b"IHDR");
        png.extend_from_slice(&[0; 8]);
        let output = Path::new("artifacts/screen.png");
        let written = write_screenshot(&root, output, &png, false).expect("valid PNG");
        assert_eq!(fs::read(&written).expect("screenshot"), png);
        assert!(write_screenshot(&root, output, &png, false).is_err());
        write_screenshot(&root, output, &png, true).expect("forced replacement");
        assert!(write_screenshot(&root, Path::new("bad.png"), b"not png", false).is_err());
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn ios_property_lists_merge_capabilities_without_losing_values() {
        let mut target = serde_json::json!({
            "com.apple.security.application-groups": ["group.app.pam.demo.pam-native"],
            "existing": true
        });
        merge_plist_value(
            &mut target,
            serde_json::json!({
                "com.apple.security.application-groups": [
                    "group.app.pam.demo.pam-native",
                    "group.app.pam.demo.shared"
                ],
                "com.apple.developer.healthkit": true
            }),
            "test plugin",
        )
        .expect("compatible capabilities");
        assert_eq!(
            target["com.apple.security.application-groups"],
            serde_json::json!(["group.app.pam.demo.pam-native", "group.app.pam.demo.shared"])
        );
        assert_eq!(target["com.apple.developer.healthkit"], true);
        assert!(
            merge_plist_value(
                &mut target,
                serde_json::json!({"existing": false}),
                "conflicting plugin"
            )
            .is_err()
        );

        let replaced = replace_plist_application_id(
            serde_json::json!({
                "groups": ["group.$(PAM_NATIVE_APPLICATION_ID).pam-native"]
            }),
            "app.pam.demo",
        );
        assert_eq!(replaced["groups"][0], "group.app.pam.demo.pam-native");
    }

    #[test]
    fn app_intents_use_extensionkit_metadata() {
        let mut plist = serde_json::json!({
            "NSExtension": {
                "NSExtensionPointIdentifier": "com.apple.intents-service"
            }
        });
        normalize_ios_extension_plist(&mut plist, IosExtensionKind::Intents)
            .expect("App Intents plist");
        assert!(plist.get("NSExtension").is_none());
        assert_eq!(
            plist["EXAppExtensionAttributes"]["EXExtensionPointIdentifier"],
            "com.apple.appintents-extension"
        );
    }

    #[test]
    fn android_bundle_ignores_hidden_paths_at_every_depth() {
        assert!(ignored_project_path(Path::new(".env")));
        assert!(ignored_project_path(Path::new(".pam-native/android")));
        assert!(ignored_project_path(Path::new(
            "vendor/package/.build/cache.php"
        )));
        assert!(ignored_project_path(Path::new(
            "vendor/package/resources/.generated/value.php"
        )));
        assert!(ignored_project_path(Path::new(
            "node_modules/package/index.js"
        )));
        assert!(ignored_project_path(Path::new("target/release/pam")));
        assert!(ignored_project_path(Path::new(
            "vendor/package/android/build/intermediates/classes.jar"
        )));
        assert!(ignored_project_path(Path::new(
            "vendor/package/examples/demo/vendor/autoload.php"
        )));
        assert!(ignored_project_path(Path::new(
            "tools/__pycache__/audit.cpython-313.pyc"
        )));
        assert!(ignored_project_path(Path::new("tools/audit.pyc")));
        assert!(ignored_project_path(Path::new("tools/audit.pyo")));
        assert!(!ignored_project_path(Path::new(
            "vendor/package/src/View.php"
        )));
        assert!(!ignored_project_path(Path::new(
            "vendor/composer/autoload.php"
        )));
        assert!(!ignored_project_path(Path::new(
            "resources/icons/pam-ui.svg"
        )));
    }

    #[test]
    fn generated_sources_keep_identity_when_contents_are_unchanged() {
        let root = std::env::temp_dir().join(format!(
            "pam-generated-source-{}-{}",
            std::process::id(),
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let path = root.join("Generated.swift");
        write_atomic(&path, b"first").expect("initial source");
        let first = fs::metadata(&path).expect("initial metadata");
        write_atomic(&path, b"first").expect("unchanged source");
        let second = fs::metadata(&path).expect("unchanged metadata");
        assert_eq!(
            first.modified().expect("mtime"),
            second.modified().expect("mtime")
        );
        #[cfg(unix)]
        {
            use std::os::unix::fs::MetadataExt;
            assert_eq!(first.ino(), second.ino());
        }
        write_atomic(&path, b"second").expect("changed source");
        assert_eq!(fs::read(&path).expect("updated source"), b"second");
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn generators_emit_templates_that_mount_with_the_default_theme() {
        let root = std::env::temp_dir().join(format!(
            "pam-mobile-generator-theme-{}-{}",
            std::process::id(),
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        fs::create_dir_all(root.join("vendor")).expect("vendor");
        fs::write(root.join("vendor/autoload.php"), "<?php\n").expect("autoload");
        fs::write(root.join("index.php"), "<?php\n").expect("entry");
        fs::write(
            root.join(MANIFEST_NAME),
            r#"{"version": 1, "applicationId": "app.pam.generated", "name": "Generated",
                "entry": "index.php", "modules": [], "views": []}"#,
        )
        .expect("manifest");
        for (generator, name) in [
            (
                generate_screen as fn(GeneratorOptions) -> Result<u8, String>,
                "Orders",
            ),
            (generate_component, "MetricCard"),
            (generate_feature, "Checkout"),
        ] {
            generator(GeneratorOptions {
                name: name.to_owned(),
                project: root.clone(),
            })
            .expect("generator");
        }

        // Every class in the generated templates must exist in the default
        // pamLab theme (or be a utility), and every generated component must
        // mount under it; an unknown class only fails at mount time.
        let script = Path::new(env!("CARGO_MANIFEST_DIR"))
            .join("../../packages/native/tests/generated_templates.php");
        let output = host_php_command()
            .arg(&script)
            .arg(&root)
            .output()
            .expect("run the host PHP (PAM_NATIVE_PHP, PAM_PHP, pam or php)");
        fs::remove_dir_all(&root).expect("cleanup");
        assert!(
            output.status.success(),
            "generated templates must mount with the pamLab theme:\n{}{}",
            String::from_utf8_lossy(&output.stdout),
            String::from_utf8_lossy(&output.stderr)
        );
    }

    #[test]
    fn generators_create_complete_files_and_refuse_overwrites() {
        let root = std::env::temp_dir().join(format!(
            "pam-mobile-generators-{}-{}",
            std::process::id(),
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        fs::create_dir_all(root.join("vendor")).expect("vendor");
        fs::write(root.join("vendor/autoload.php"), "<?php\n").expect("autoload");
        fs::write(root.join("index.php"), "<?php\n").expect("entry");
        fs::write(
            root.join(MANIFEST_NAME),
            r#"{
                "$schema": "vendor/pam/native/resources/pam-native.schema.json",
                "version": 1,
                "applicationId": "app.pam.generated",
                "name": "Generated",
                "entry": "index.php",
                "modules": [],
                "views": []
            }"#,
        )
        .expect("manifest");

        generate_screen(GeneratorOptions {
            name: "Orders".to_owned(),
            project: root.clone(),
        })
        .expect("screen");
        assert!(root.join("src/Screens/Orders.pam").is_file());
        assert!(
            generate_screen(GeneratorOptions {
                name: "Orders".to_owned(),
                project: root.clone(),
            })
            .is_err()
        );

        generate_component(GeneratorOptions {
            name: "MetricCard".to_owned(),
            project: root.clone(),
        })
        .expect("component");
        assert!(root.join("src/Components/MetricCard.pam").is_file());

        generate_feature(GeneratorOptions {
            name: "Checkout".to_owned(),
            project: root.clone(),
        })
        .expect("feature");
        let feature_root = root.join("src/Features/Checkout");
        for file in [
            "CheckoutScreen.pam",
            "CheckoutSummary.pam",
            "CheckoutService.php",
            "CheckoutRoutes.php",
        ] {
            assert!(feature_root.join(file).is_file());
        }
        assert!(
            root.join("tests/Features/CheckoutServiceTest.php")
                .is_file()
        );
        assert!(
            fs::read_to_string(feature_root.join("CheckoutScreen.pam"))
                .expect("feature screen")
                .contains("<template language=\"2\">")
        );
        assert!(
            generate_feature(GeneratorOptions {
                name: "Checkout".to_owned(),
                project: root.clone(),
            })
            .is_err()
        );

        generate_native_view(GeneratorOptions {
            name: "CameraPreview".to_owned(),
            project: root.clone(),
        })
        .expect("native view");
        let manifest: serde_json::Value =
            serde_json::from_slice(&fs::read(root.join(MANIFEST_NAME)).expect("read manifest"))
                .expect("json");
        assert_eq!(
            manifest["views"][0]["class"],
            "app.pam.generated.views.CameraPreviewFactory"
        );
        assert!(
            root.join("android/src/main/kotlin/app/pam/generated/views/CameraPreviewFactory.kt")
                .is_file()
        );

        let project = load_project(&root).expect("project");
        assert_eq!(debug_application_id(&project), "app.pam.generated.debug");
        fs::create_dir_all(root.join(".pam")).expect("pam state");
        fs::write(root.join(".pam/google-services.json"), "{}").expect("firebase config");
        assert_eq!(debug_application_id(&project), "app.pam.generated");
        assert!(ensure_isolated_debug_application_id(&project).is_err());

        let mut manifest: serde_json::Value =
            serde_json::from_slice(&fs::read(root.join(MANIFEST_NAME)).expect("read manifest"))
                .expect("json");
        manifest["android"] = serde_json::json!({ "debugApplicationIdSuffix": ".qa" });
        fs::write(
            root.join(MANIFEST_NAME),
            serde_json::to_vec(&manifest).expect("json"),
        )
        .expect("manifest");
        let project = load_project(&root).expect("project with debug suffix");
        assert_eq!(debug_application_id(&project), "app.pam.generated.qa");
        assert_eq!(
            ensure_isolated_debug_application_id(&project).expect("isolated debug ID"),
            "app.pam.generated.qa",
        );
        assert!(validate_manifest(&root, &project.manifest).is_ok());

        manifest["android"] = serde_json::json!({ "debugFirebase": false });
        fs::write(
            root.join(MANIFEST_NAME),
            serde_json::to_vec(&manifest).expect("json"),
        )
        .expect("manifest");
        let project = load_project(&root).expect("project without debug Firebase");
        assert!(!project.manifest.android.debug_firebase);
        assert_eq!(debug_application_id(&project), "app.pam.generated.debug");
        assert!(ensure_isolated_debug_application_id(&project).is_ok());
        manifest["android"] = serde_json::json!({ "debugApplicationIdSuffix": ".qa" });

        manifest["android"]["debugApplicationIdSuffix"] = serde_json::json!(".bad-suffix");
        fs::write(
            root.join(MANIFEST_NAME),
            serde_json::to_vec(&manifest).expect("json"),
        )
        .expect("manifest");
        let invalid = load_project_manifest(&root)
            .expect("parse invalid suffix")
            .1;
        assert!(validate_manifest(&root, &invalid).is_err());

        // Android 7.0 (API 24) is the floor; the default stays API 26.
        assert_eq!(project.manifest.android.min_sdk, 26);
        for (min_sdk, valid) in [(24, true), (25, true), (23, false)] {
            manifest["android"] =
                serde_json::json!({ "debugApplicationIdSuffix": ".qa", "minSdk": min_sdk });
            fs::write(
                root.join(MANIFEST_NAME),
                serde_json::to_vec(&manifest).expect("json"),
            )
            .expect("manifest");
            let parsed = load_project_manifest(&root).expect("parse minSdk").1;
            assert_eq!(
                validate_manifest(&root, &parsed).is_ok(),
                valid,
                "minSdk {min_sdk}"
            );
        }

        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn host_lint_ignores_obsolete_sdk_checks_only_above_the_floor() {
        let build = include_str!("../../../android/app/build.gradle.kts");
        assert!(build.contains(&format!("val pamMinSdkFloor = {ANDROID_MIN_SDK_FLOOR}\n")));
        assert!(build.contains(
            "if (pamMinSdk > pamMinSdkFloor) {\n            disable += \"ObsoleteSdkInt\"\n        }"
        ));
        // The framework lints its own host at the floor, so the checks stay
        // enforced there.
        let properties = include_str!("../../../android/pam-native.properties");
        assert!(
            properties
                .lines()
                .any(|line| line == format!("minSdk={ANDROID_MIN_SDK_FLOOR}"))
        );
    }

    #[test]
    fn plugins_default_to_the_android_min_sdk_floor() {
        assert_eq!(PluginAndroid::default().min_sdk, ANDROID_MIN_SDK_FLOOR);
        let declared: PluginAndroid =
            serde_json::from_str(r#"{"namespace":"community.example.plugin"}"#).expect("android");
        assert_eq!(declared.min_sdk, 24);
        assert_eq!(default_min_sdk(), 26);
    }

    #[test]
    fn composer_plugins_are_discovered_locked_and_autolinked() {
        let root = std::env::temp_dir().join(format!(
            "pam-mobile-plugins-{}-{}",
            std::process::id(),
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let package = root.join("vendor/community/example");
        let composer = root.join("vendor/composer");
        let source = package.join("android/src/main/kotlin");
        let ios_source = package.join("ios/Sources");
        let ios_resources = package.join("ios/Resources");
        let ios_extension = package.join("ios/ShareExtension");
        fs::create_dir_all(&source).expect("plugin source");
        fs::create_dir_all(&ios_source).expect("iOS plugin source");
        fs::create_dir_all(&ios_resources).expect("iOS plugin resources");
        fs::create_dir_all(&ios_extension).expect("iOS extension source");
        fs::write(
            package.join("ios/App.entitlements"),
            "<?xml version=\"1.0\"?><plist/>",
        )
        .expect("iOS entitlements");
        fs::write(
            package.join("ios/ShareInfo.plist"),
            "<?xml version=\"1.0\"?><plist/>",
        )
        .expect("extension Info.plist");
        fs::write(
            package.join("pam-native.idl.json"),
            r#"{"version":1,"namespace":"Community.Example"}"#,
        )
        .expect("plugin IDL");
        fs::create_dir_all(&composer).expect("composer");
        fs::write(root.join("vendor/autoload.php"), "<?php\n").expect("autoload");
        fs::write(root.join("index.php"), "<?php\n").expect("entry");
        fs::write(
            root.join(MANIFEST_NAME),
            r#"{
                "version": 1,
                "applicationId": "app.pam.plugins",
                "name": "Plugins",
                "entry": "index.php",
                "android": {"minSdk": 26, "targetSdk": 36},
                "ios": {"minimumVersion": "18.0"},
                "modules": [],
                "views": []
            }"#,
        )
        .expect("app manifest");
        fs::write(
            composer.join("installed.json"),
            r#"{
                "packages": [{
                    "name": "pushinbr/pam-native",
                    "version": "v0.6.0"
                }, {
                    "name": "community/example",
                    "version": "1.2.3",
                    "install-path": "../community/example",
                    "extra": {
                        "pam-native": {"plugin": "pam-native.plugin.json"}
                    }
                }]
            }"#,
        )
        .expect("installed");
        fs::write(
            root.join("composer.lock"),
            r#"{
                "packages": [{"name": "community/example", "version": "1.2.3"}],
                "packages-dev": []
            }"#,
        )
        .expect("composer lock");
        fs::write(
            package.join("pam-native.plugin.json"),
            r#"{
                "version": 1,
                "protocol": 1,
                "pamNative": {
                    "minimum": "0.6.0",
                    "maximumExclusive": "0.9.0"
                },
                "php": {"provider": "Community\\Example\\PluginProvider"},
                "android": {
                    "namespace": "community.example.plugin",
                    "minSdk": 26,
                    "sourceDirs": ["android/src/main/kotlin"],
                    "permissions": ["android.permission.CAMERA"],
                    "dependencies": ["androidx.core:core-ktx:1.17.0"]
                },
                "ios": {
                    "minimumVersion": "15.0",
                    "sourceDirs": ["ios/Sources"],
                    "resourceDirs": ["ios/Resources"],
                    "swiftPackages": [{
                        "url": "https://github.com/apple/swift-collections.git",
                        "requirement": {"kind": 1, "value": "1.1.0"},
                        "products": ["Collections"]
                    }],
                    "frameworks": ["AuthenticationServices"],
                    "usageDescriptions": {
                        "NSFaceIDUsageDescription": "Authenticate your account."
                    },
                    "entitlements": "ios/App.entitlements",
                    "extensions": [{
                        "kind": 1,
                        "name": "CommunityShare",
                        "bundleSuffix": "share",
                        "sourceDirs": ["ios/ShareExtension"],
                        "infoPlist": "ios/ShareInfo.plist"
                    }]
                },
                "idl": "pam-native.idl.json",
                "modules": [{
                    "name": "community.echo",
                    "class": "community.example.EchoModule",
                    "iosClass": "CommunityExample.EchoModule"
                }],
                "views": [{
                    "name": "community.badge",
                    "class": "community.example.BadgeFactory",
                    "iosClass": "CommunityExample.BadgeFactory"
                }]
            }"#,
        )
        .expect("plugin descriptor");

        let project = load_project(&root).expect("discover plugin");
        assert_eq!(project.plugins.len(), 1);
        assert_eq!(project.plugins[0].package, "community/example");
        assert!(
            plugin_lock_errors(&project)
                .expect("certify lock")
                .is_empty()
        );
        fs::write(
            root.join("composer.lock"),
            r#"{"packages":[{"name":"community/example","version":"1.2.4"}]}"#,
        )
        .expect("mismatched lock");
        assert_eq!(plugin_lock_errors(&project).expect("reject lock").len(), 1);
        fs::write(
            root.join("composer.lock"),
            r#"{"packages":[{"name":"community/example","version":"1.2.3"}]}"#,
        )
        .expect("restore lock");
        let audit = collect_mobile_audit_findings(&project);
        assert!(audit.iter().any(|finding| {
            finding.rule == "android.sensitive-permission"
                && finding.resource == "community/example:android.permission.CAMERA"
                && finding.severity() == MobileAuditSeverity::High
        }));
        assert!(audit.iter().any(|finding| {
            finding.rule == "ios.protected-resource"
                && finding.resource == "community/example:NSFaceIDUsageDescription"
                && finding.severity() == MobileAuditSeverity::High
        }));
        assert!(audit.iter().any(|finding| {
            finding.rule == "ios.application-entitlements"
                && finding.severity() == MobileAuditSeverity::High
        }));

        let workspace = root.join(".pam-native/android");
        fs::create_dir_all(workspace.join("app/src/main/java/dev/pam/nativeapp/modules"))
            .expect("module destination");
        fs::create_dir_all(workspace.join("app/src/main/java/dev/pam/nativeapp/views"))
            .expect("view destination");
        generate_plugin_projects(&project, &workspace).expect("autolink");
        generate_modules(&project, &workspace).expect("module codegen");
        generate_views(&project, &workspace).expect("view codegen");
        write_plugin_lock(&project).expect("plugin lock");
        write_ios_plugin_plan(&project).expect("iOS plugin plan");
        let native_home = root.join("pam-native-home");
        fs::create_dir_all(native_home.join("ios")).expect("native iOS package");
        fs::write(native_home.join("ios/Package.swift"), "// fixture\n")
            .expect("native Package.swift");
        write_ios_plugin_package(&project, &native_home).expect("generated Swift package");

        let build = fs::read_to_string(workspace.join("pam-plugins/plugin-0/build.gradle.kts"))
            .expect("generated Gradle");
        assert!(build.contains("api(project(\":plugin-api\"))"));
        assert!(build.contains("androidx.core:core-ktx:1.17.0"));
        let modules = fs::read_to_string(
            workspace.join("app/src/main/java/dev/pam/nativeapp/modules/GeneratedPamModules.kt"),
        )
        .expect("generated modules");
        assert!(modules.contains("community.example.EchoModule(context)"));
        let lock =
            fs::read_to_string(root.join(".pam-native/plugins.lock.json")).expect("generated lock");
        assert!(lock.contains("\"package\": \"community/example\""));
        assert!(lock.contains("\"protocol\": 1"));
        assert!(lock.contains("\"iosMinimumVersion\": \"15.0\""));
        assert!(lock.contains("\"iosSourceDirectories\": ["));
        assert!(lock.contains("\"ios/Resources\""));
        assert!(lock.contains("\"idlSha256\":"));
        assert!(lock.contains("https://github.com/apple/swift-collections.git"));
        assert!(lock.contains("AuthenticationServices"));
        let ios_plan = fs::read_to_string(root.join(".pam-native/ios/plugins.json"))
            .expect("generated iOS plugin plan");
        assert!(ios_plan.contains("CommunityShare"));
        assert!(ios_plan.contains("NSFaceIDUsageDescription"));
        assert!(ios_plan.contains("swift-collections.git"));
        let swift_package =
            fs::read_to_string(root.join(".pam-native/ios/PamNativePlugins/Package.swift"))
                .expect("generated Swift Package.swift");
        assert!(swift_package.contains("platforms: [.iOS(\"18.0\"), .tvOS(\"15.0\")]"));
        assert!(swift_package.contains(".linkedFramework(\"AuthenticationServices\")"));
        assert!(swift_package.contains(
            ".package(url: \"https://github.com/apple/swift-collections.git\", exact: \"1.1.0\")"
        ));
        assert!(
            swift_package
                .contains(".product(name: \"Collections\", package: \"swift-collections\")")
        );
        let swift_registry = fs::read_to_string(root.join(
            ".pam-native/ios/PamNativePlugins/Sources/PamNativePlugins/PamNativePlugins.swift",
        ))
        .expect("generated Swift plugin registry");
        assert!(swift_registry.contains("\"community.echo\": EchoModule()"));
        assert!(swift_registry.contains("\"community.badge\": BadgeFactory()"));

        fs::write(
            root.join(MANIFEST_NAME),
            r#"{
                "version": 1,
                "applicationId": "app.pam.plugins",
                "name": "Plugins",
                "entry": "index.php",
                "android": {"minSdk": 26, "targetSdk": 36},
                "modules": [{
                    "name": "community.echo",
                    "class": "app.pam.plugins.EchoModule"
                }],
                "views": []
            }"#,
        )
        .expect("conflicting app manifest");
        let conflict = load_project(&root)
            .err()
            .expect("duplicate plugin binding must fail");
        assert!(conflict.contains("duplicate native module name"));

        fs::write(
            composer.join("installed.json"),
            r#"{
                "packages": [{
                    "name": "community/example",
                    "version": "1.2.3",
                    "install-path": "../community/example",
                    "extra": {
                        "pam-native": {"plugin": "../../outside.json"}
                    }
                }]
            }"#,
        )
        .expect("unsafe installed metadata");
        let traversal = load_project(&root)
            .err()
            .expect("descriptor traversal must fail");
        assert!(traversal.contains("unsafe project-relative path"));

        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn ios_plugin_metadata_rejects_unsafe_versions_and_class_names() {
        assert!(valid_ios_version("15.0"));
        assert!(valid_ios_version("26.1"));
        assert!(!valid_ios_version("15"));
        assert!(!valid_ios_version("15.0.1"));
        assert!(!valid_ios_version("v15.0"));

        assert!(valid_swift_class_name("PamFirebase.FirebaseModule"));
        assert!(valid_swift_class_name("FirebaseModule"));
        assert!(!valid_swift_class_name("PamFirebase/FirebaseModule"));
        assert!(!valid_swift_class_name("PamFirebase..FirebaseModule"));
        assert!(!valid_swift_class_name("1FirebaseModule"));
    }

    #[test]
    fn android_runtime_archives_are_confined_to_verified_install_roots() {
        assert!(safe_android_runtime_archive_path(Path::new(
            "runtime/catalog.json"
        )));
        assert!(safe_android_runtime_archive_path(Path::new(
            "runtime/android/8.5.12-r1/x86_64/lib/libphp.a"
        )));
        assert!(safe_android_runtime_archive_path(Path::new(
            "native/target/x86_64-linux-android/release/libpam_native_engine.a"
        )));
        assert!(!safe_android_runtime_archive_path(Path::new(
            "../runtime/android/libphp.a"
        )));
        assert!(!safe_android_runtime_archive_path(Path::new(
            "/runtime/android/libphp.a"
        )));
        assert!(!safe_android_runtime_archive_path(Path::new(
            "native/Cargo.toml"
        )));
    }

    #[test]
    fn android_runtime_download_uses_the_pam_release_channel_not_the_sdk_version() {
        assert_eq!(
            android_runtime_release_base(None),
            "https://github.com/push-in/pam/releases/latest/download"
        );
        assert_eq!(
            android_runtime_release_base(Some("https://mirror.example/pam/v2.0.10/")),
            "https://mirror.example/pam/v2.0.10"
        );
        assert!(!android_runtime_release_base(None).contains(env!("CARGO_PKG_VERSION")));
    }

    #[test]
    fn native_renderer_archive_is_confined_to_its_exact_release_root() {
        let root = format!("pam-native-android-renderer-{}", env!("CARGO_PKG_VERSION"));
        assert!(safe_android_renderer_archive_path(
            Path::new(&format!(
                "{root}/target/aarch64-linux-android/release/libpam_native_engine.a"
            )),
            &root,
        ));
        assert!(!safe_android_renderer_archive_path(
            Path::new(&format!("{root}/../outside")),
            &root,
        ));
        assert!(!safe_android_renderer_archive_path(
            Path::new("pam-native-android-renderer-old/target/libpam_native_engine.a"),
            &root,
        ));
    }

    #[test]
    fn packaged_native_engine_requires_matching_version_marker() {
        let root = std::env::temp_dir().join(format!(
            "pam-native-engine-version-{}-{}",
            std::process::id(),
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let engine = native_engine_path(&root, AndroidAbi::Arm64);
        fs::create_dir_all(engine.parent().expect("engine parent")).expect("directory");
        fs::write(&engine, b"engine").expect("engine");
        assert!(!engine_ready_at(&root, AndroidAbi::Arm64));
        fs::write(root.join("target/pam-native-engine-version"), b"0.0.0\n").expect("wrong marker");
        assert!(!engine_ready_at(&root, AndroidAbi::Arm64));
        fs::write(
            root.join("target/pam-native-engine-version"),
            format!("{}\n", env!("CARGO_PKG_VERSION")),
        )
        .expect("matching marker");
        assert!(engine_ready_at(&root, AndroidAbi::Arm64));
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn packaged_engine_is_reused_only_for_the_same_protocol() {
        let root = std::env::temp_dir().join(format!(
            "pam-native-engine-protocol-{}-{}",
            std::process::id(),
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let engine = native_engine_path(&root, AndroidAbi::Arm64);
        fs::create_dir_all(engine.parent().expect("engine parent")).expect("directory");
        fs::write(&engine, b"engine").expect("engine");
        let protocol = root.join(PROTOCOL_SOURCE);
        fs::create_dir_all(protocol.parent().expect("protocol parent")).expect("protocol dir");
        fs::write(&protocol, b"ListWindowed = 542,").expect("protocol");
        let version = env!("CARGO_PKG_VERSION");
        let marker = root.join(ENGINE_MARKER);

        // A version-only marker (the published archive of this version) is not
        // proof that the engine knows these sources' properties.
        fs::write(&marker, format!("{version}\n")).expect("legacy marker");
        assert!(!engine_ready_at(&root, AndroidAbi::Arm64));

        let current = protocol_fingerprint(&root).expect("fingerprint");
        fs::write(&marker, engine_marker(version, &current)).expect("matching marker");
        assert!(engine_ready_at(&root, AndroidAbi::Arm64));

        // Same SDK version, one more property: the engine must be rebuilt.
        fs::write(&protocol, b"ListWindowed = 542,\nNext = 543,").expect("changed protocol");
        assert!(!engine_ready_at(&root, AndroidAbi::Arm64));
        assert!(engine_mismatch_detail(&root).contains(&current));

        fs::write(
            &marker,
            engine_marker("0.0.0", &protocol_fingerprint(&root).expect("fp")),
        )
        .expect("old version");
        assert!(!engine_ready_at(&root, AndroidAbi::Arm64));

        // iOS: the same rule for the engine xcframework, with a clear error.
        let ios_root = root.join("ios-runtime");
        fs::create_dir_all(ios_root.join("PamNativeEngine.xcframework")).expect("xcframework");
        let error = ios_engine_matches(&ios_root, &root).expect_err("no marker");
        assert!(
            error.contains("was not built from these sources"),
            "{error}"
        );
        fs::write(
            ios_root.join("PamNativeEngine.xcframework/pam-native-engine-version"),
            engine_marker(version, &protocol_fingerprint(&root).expect("fp")),
        )
        .expect("ios marker");
        assert!(ios_engine_matches(&ios_root, &root).is_ok());
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn a_release_marker_hands_its_engine_fingerprint_to_the_installer() {
        assert_eq!(
            recorded_engine_fingerprint(
                "1.45.0\nprotocol=0123456789abcdef\nengine=fedcba9876543210\n"
            ),
            Some("fedcba9876543210".to_owned())
        );
        assert_eq!(
            recorded_engine_fingerprint("1.44.0\nprotocol=0123456789abcdef\n"),
            None
        );
        assert_eq!(recorded_engine_fingerprint("1.45.0\nengine=\n"), None);
    }

    #[test]
    fn an_engine_fix_without_a_protocol_change_invalidates_the_marker() {
        let root = std::env::temp_dir().join(format!(
            "pam-native-engine-source-{}-{}",
            std::process::id(),
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let protocol = root.join(PROTOCOL_SOURCE);
        fs::create_dir_all(protocol.parent().expect("protocol parent")).expect("protocol dir");
        fs::write(&protocol, b"ListWindowed = 542,").expect("protocol");
        let layout = root.join("crates/pam-native-engine/src/layout.rs");
        fs::create_dir_all(layout.parent().expect("engine src")).expect("engine dir");
        fs::write(&layout, b"fn cross_margin() -> f32 { 0.0 }").expect("engine source");
        fs::write(
            root.join("crates/pam-native-engine/Cargo.toml"),
            b"[package]",
        )
        .expect("manifest");
        let version = env!("CARGO_PKG_VERSION");
        let fp = protocol_fingerprint(&root).expect("fp");

        let ios_root = root.join("ios-runtime");
        let marker = ios_root.join("PamNativeEngine.xcframework/pam-native-engine-version");
        fs::create_dir_all(marker.parent().expect("xcframework")).expect("xcframework");

        // A protocol-only marker is no proof on iOS once the sources ship.
        fs::write(&marker, engine_marker(version, &fp)).expect("protocol marker");
        assert!(ios_engine_matches(&ios_root, &root).is_err());

        let recorded = engine_marker_for(&root, version, &fp);
        assert!(recorded.contains("\nengine="), "{recorded}");
        fs::write(&marker, &recorded).expect("source marker");
        assert!(ios_engine_matches(&ios_root, &root).is_ok());

        // Engine-only fix: same protocol, different layout source.
        fs::write(&layout, b"fn cross_margin() -> f32 { -16.0 }").expect("engine fix");
        let error = ios_engine_matches(&ios_root, &root).expect_err("stale engine");
        assert!(
            error.contains(&engine_source_fingerprint(&root).expect("engine fp")),
            "{error}"
        );

        // Android prebuilt archives: a recorded engine line must match too;
        // an archive marker without one keeps the protocol rule.
        assert!(!engine_marker_matches(&recorded, &root, false));
        assert!(engine_marker_matches(
            &engine_marker(version, &fp),
            &root,
            false
        ));
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn engine_source_fingerprint_matches_the_shell_recipe() {
        let root = std::env::temp_dir().join(format!(
            "pam-native-engine-shell-{}-{}",
            std::process::id(),
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let files = [
            ("crates/pam-native-engine/Cargo.toml", "a"),
            ("crates/pam-native-engine/src/lib.rs", "b"),
            ("crates/pam-native-protocol/src/lib.rs", "c"),
        ];
        for (path, text) in files {
            let file = root.join(path);
            fs::create_dir_all(file.parent().expect("parent")).expect("dir");
            fs::write(file, text).expect("file");
        }
        let mut listing = String::new();
        for (path, text) in files {
            listing.push_str(&format!("{:x}  {path}\n", Sha256::digest(text.as_bytes())));
        }
        let expected = format!("{:x}", Sha256::digest(listing.as_bytes()))[..16].to_owned();
        assert_eq!(engine_source_fingerprint(&root), Some(expected));
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn retries_only_transient_adb_package_service_failures() {
        assert!(transient_adb_install_failure(
            "cmd: Failure calling service package: Broken pipe (32)"
        ));
        assert!(transient_adb_install_failure("error: device offline"));
        assert!(transient_adb_install_failure(
            "adb: failed to install app.apk: can't find service: package"
        ));
        assert!(transient_adb_install_failure(
            "java.lang.IllegalStateException: Cannot access system provider: 'settings' before system providers are installed!"
        ));
        assert!(transient_adb_install_failure(
            "java.lang.NullPointerException: StorageManager.getVolumes() on a null object reference at InstallLocationUtils.resolveInstallVolume"
        ));
        assert!(transient_adb_install_failure(
            "java.lang.NullPointerException: PackageManagerInternal.freeStorage(java.lang.String, long, int) on a null object reference"
        ));
        assert!(transient_adb_install_failure(
            "java.lang.SecurityException: Caller has no access to session 1733352945"
        ));
        assert!(!transient_adb_install_failure(
            "java.lang.NullPointerException: unrelated application exception"
        ));
        assert!(!transient_adb_install_failure(
            "Failure [INSTALL_FAILED_UPDATE_INCOMPATIBLE]"
        ));
        assert!(!transient_adb_install_failure(
            "Failure [INSTALL_FAILED_INSUFFICIENT_STORAGE]"
        ));
    }

    #[test]
    fn macrobenchmark_instrumentation_runs_outside_the_target_process() {
        let build = include_str!("../../../android/macrobenchmark/build.gradle.kts");
        assert!(build.contains(
            "experimentalProperties[\"android.experimental.self-instrumenting\"] = true"
        ));
    }

    #[test]
    fn retries_only_transient_adb_activity_registration_failures() {
        assert!(transient_adb_launch_failure(
            "Error type 3: Activity class {dev.pam.app/dev.pam.nativeapp.PamActivity} does not exist."
        ));
        assert!(transient_adb_launch_failure(
            "Error: Activity not started, unable to resolve Intent"
        ));
        assert!(transient_adb_launch_failure(
            "cmd: Failure calling service activity: Broken pipe (32)"
        ));
        assert!(transient_adb_launch_failure(
            "java.lang.NullPointerException: PackageManagerInternal.isSameApp(java.lang.String, int, int) on a null object reference"
        ));
        assert!(transient_adb_launch_failure(
            "java.lang.IllegalStateException: Too early to start activity."
        ));
        assert!(!transient_adb_launch_failure(
            "java.lang.SecurityException: Permission Denial"
        ));
    }

    #[test]
    fn waits_for_the_android_package_service_instead_of_boot_completed_only() {
        assert!(adb_package_service_ready(
            true,
            "Service package: found\n",
            ""
        ));
        assert!(!adb_package_service_ready(
            true,
            "Service package: not found\n",
            ""
        ));
        assert!(!adb_package_service_ready(
            false,
            "Service package: found\n",
            "error: device offline"
        ));
        assert!(adb_settings_provider_ready(true, "1\n", ""));
        assert!(adb_settings_provider_ready(true, "0\n", ""));
        assert!(!adb_settings_provider_ready(
            false,
            "",
            "java.lang.IllegalStateException: Cannot access system provider: settings"
        ));
        assert!(!adb_settings_provider_ready(true, "null\n", ""));
        assert!(adb_storage_manager_ready(
            true,
            "private mounted null\nemulated;0 mounted null\n",
            ""
        ));
        assert!(!adb_storage_manager_ready(true, "", ""));
        assert!(!adb_storage_manager_ready(
            false,
            "",
            "java.lang.NullPointerException"
        ));
    }

    #[test]
    fn development_cleanup_is_scoped_to_generated_artifacts() {
        let root = std::env::temp_dir().join(format!(
            "pam-dev-clean-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let generated = root.join(".pam-native/android/app/build");
        let source = root.join("index.php");
        fs::create_dir_all(&generated).expect("generated build");
        fs::write(generated.join("artifact.bin"), [0_u8; 32]).expect("artifact");
        fs::write(&source, "<?php\n").expect("source");

        clean_dev_paths(&root, &[root.join(".pam-native/android")]).expect("clean artifacts");

        assert!(!root.join(".pam-native/android").exists());
        assert!(source.is_file());
        assert!(clean_dev_paths(&root, &[root.join("vendor")]).is_err());
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn plugin_capabilities_are_ones_the_php_runtime_accepts() {
        // The PHP PluginManager rejects a required capability missing from
        // Protocol::CAPABILITIES at startup, so prepare must not accept more.
        let protocol = include_str!("../../../packages/native/src/Protocol.php");
        for capability in PLUGIN_CAPABILITIES {
            assert!(
                protocol.contains(&format!("'{capability}'")),
                "{capability} is not in Protocol::CAPABILITIES"
            );
        }
    }

    fn share_plugin(package: &str, config_key: &str) -> NativePlugin {
        NativePlugin {
            package: package.to_owned(),
            package_version: "1.0.0".to_owned(),
            root: PathBuf::from("/nonexistent"),
            descriptor: PathBuf::from("/nonexistent/pam-native.plugin.json"),
            descriptor_digest: String::new(),
            idl_digest: None,
            manifest: serde_json::from_value(serde_json::json!({
                "version": 1,
                "protocol": 1,
                "pamNative": {"minimum": "1.15.0", "maximumExclusive": "2.0.0"},
                "share": {"configKey": config_key}
            }))
            .expect("plugin manifest"),
        }
    }

    #[test]
    fn route_paths_become_android_and_ios_links() {
        let mut manifest: NativeManifest = serde_json::from_value(serde_json::json!({
            "version": 1,
            "applicationId": "app.pam.routes",
            "name": "Routes",
            "entry": "index.php",
            "android": {"deepLinks": [{"scheme": "routes"}]},
            "ios": {"urlSchemes": ["ROUTES"]},
            "links": {"schemes": ["routes"], "hosts": ["app.example.com"]}
        }))
        .expect("app manifest");
        let routes: crate::routes::RouteManifest = serde_json::from_value(serde_json::json!({
            "version": 1,
            "routes": [
                {"name": "chat", "path": "/chat/{id}", "linkable": true},
                {"name": "settings", "path": "/settings", "linkable": true},
                {"name": "tabs", "path": null, "linkable": false}
            ]
        }))
        .expect("route manifest");
        merge_route_links(&mut manifest, &routes);
        let links: Vec<_> = manifest
            .android
            .deep_links
            .iter()
            .map(|link| {
                (
                    link.scheme.as_str(),
                    link.host.as_deref(),
                    link.path_prefix.as_deref(),
                    link.auto_verify,
                )
            })
            .collect();
        assert_eq!(
            links,
            vec![
                ("routes", None, None, false),
                ("https", Some("app.example.com"), Some("/chat/"), true),
                ("https", Some("app.example.com"), Some("/settings"), true),
            ]
        );
        assert_eq!(manifest.ios.url_schemes, vec!["ROUTES"]);
        assert_eq!(
            manifest.ios.associated_domains,
            vec!["applinks:app.example.com"]
        );
        validate_ios_links(&manifest.ios).expect("valid iOS links");
        merge_route_links(&mut manifest, &routes);
        assert_eq!(
            manifest.android.deep_links.len(),
            3,
            "merging twice adds nothing"
        );
    }

    fn share_app(plugins: serde_json::Value) -> NativeManifest {
        serde_json::from_value(serde_json::json!({
            "version": 1,
            "applicationId": "app.pam.share",
            "name": "Share",
            "entry": "index.php",
            "android": {"shareTargets": ["image/*"]},
            "plugins": plugins
        }))
        .expect("app manifest")
    }

    #[test]
    fn plugin_share_types_come_from_the_application_config() {
        let plugin = share_plugin("vendor/share", "shareExtension");
        let default = share_app(serde_json::json!({}));
        validate_plugin_config(&default, std::slice::from_ref(&plugin)).expect("default");
        let default_types = plugin_share_types(&default, &plugin)
            .expect("types")
            .expect("share");
        assert_eq!(default_types.len(), 1);
        assert_eq!(default_types[0].mime, "*/*");
        assert!(default_types[0].multiple);

        let configured = share_app(serde_json::json!({
            "shareExtension": {
                "accept": ["text/plain", "image/*", "video/*"],
                "multiple": ["image/*", "video/*"]
            }
        }));
        validate_plugin_config(&configured, std::slice::from_ref(&plugin)).expect("configured");
        let project = Project {
            root: PathBuf::from("/nonexistent"),
            manifest: configured,
            plugins: vec![plugin],
        };
        let android = android_share_types(&project).expect("android types");
        assert_eq!(
            android
                .iter()
                .map(|item| (item.mime.as_str(), item.multiple))
                .collect::<Vec<_>>(),
            [("image/*", true), ("text/plain", false), ("video/*", true)]
        );

        let mut info = serde_json::json!({
            "NSExtension": {
                "NSExtensionPointIdentifier": "com.apple.share-services",
                "NSExtensionAttributes": {"NSExtensionActivationRule": {
                    "NSExtensionActivationSupportsFileWithMaxCount": 32
                }}
            }
        });
        let types = plugin_share_types(&project.manifest, &project.plugins[0])
            .expect("types")
            .expect("share");
        set_ios_share_activation_rule(&mut info, &types).expect("rule");
        assert_eq!(
            info["NSExtension"]["NSExtensionAttributes"]["NSExtensionActivationRule"],
            serde_json::json!({
                "NSExtensionActivationSupportsText": true,
                "NSExtensionActivationSupportsWebURLWithMaxCount": 1,
                "NSExtensionActivationSupportsImageWithMaxCount": 32,
                "NSExtensionActivationSupportsMovieWithMaxCount": 8
            })
        );
        assert_eq!(
            info["NSExtension"]["NSExtensionPointIdentifier"],
            "com.apple.share-services"
        );
    }

    #[test]
    fn plugin_share_config_rejects_unknown_keys_and_collisions() {
        let plugin = share_plugin("vendor/share", "shareExtension");
        let unknown = share_app(serde_json::json!({"share": {"accept": ["image/*"]}}));
        assert!(validate_plugin_config(&unknown, std::slice::from_ref(&plugin)).is_err());
        assert!(validate_plugin_config(&unknown, &[]).is_err());
        let invalid = share_app(serde_json::json!({"shareExtension": {"accept": ["image"]}}));
        assert!(validate_plugin_config(&invalid, std::slice::from_ref(&plugin)).is_err());
        let empty = share_app(serde_json::json!({}));
        assert!(
            validate_plugin_config(
                &empty,
                &[plugin, share_plugin("vendor/other", "shareExtension")]
            )
            .is_err()
        );
        assert!(
            validate_plugin_config(&empty, &[share_plugin("vendor/bad", "Share-Ext")]).is_err()
        );
    }

    /// `android:configChanges` of the PamActivity element in [manifest].
    fn pam_activity_config_changes(manifest: &str) -> BTreeSet<String> {
        let activity = manifest
            .find("<activity\n            android:name=\".PamActivity\"")
            .expect("PamActivity element");
        let element =
            &manifest[activity..activity + manifest[activity..].find('>').expect("open tag")];
        let value = element
            .split("android:configChanges=\"")
            .nth(1)
            .and_then(|rest| rest.split('"').next())
            .expect("configChanges");
        value.split('|').map(str::to_owned).collect()
    }

    #[test]
    fn pam_activity_handles_configuration_changes_in_place() {
        // A recreated Activity retires the module registry: plugins that are
        // not SurfaceRetirableModule lose their state. Everything PamActivity
        // applies in place is declared (docs/android-activity-lifecycle.md).
        let template = include_str!("../../../android/app/src/main/AndroidManifest.xml");
        let expected = [
            "density",
            "fontScale",
            "keyboard",
            "keyboardHidden",
            "layoutDirection",
            "locale",
            "mcc",
            "mnc",
            "navigation",
            "orientation",
            "screenLayout",
            "screenSize",
            "smallestScreenSize",
            "uiMode",
        ]
        .into_iter()
        .map(str::to_owned)
        .collect::<BTreeSet<_>>();
        assert_eq!(pam_activity_config_changes(template), expected);

        // Generated workspaces keep it after every manifest patch.
        let root = std::env::temp_dir().join(format!(
            "pam-config-changes-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let manifest = root.join("AndroidManifest.xml");
        fs::create_dir_all(&root).expect("manifest directory");
        fs::write(&manifest, template).expect("manifest");
        sync_permissions(&manifest, &["android.permission.CAMERA".to_owned()])
            .expect("permissions");
        add_deep_links(
            &manifest,
            &[AndroidDeepLink {
                scheme: "https".to_owned(),
                host: Some("example.com".to_owned()),
                path_prefix: None,
                auto_verify: true,
            }],
        )
        .expect("deep links");
        add_share_targets(
            &manifest,
            &[plugin_share::ShareType {
                mime: "image/*".to_owned(),
                multiple: true,
            }],
        )
        .expect("share targets");
        let generated = fs::read_to_string(&manifest).expect("generated manifest");
        assert_eq!(pam_activity_config_changes(&generated), expected);
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn tv_markers_add_and_remove_the_leanback_launcher() {
        let root = std::env::temp_dir().join(format!(
            "pam-tv-manifest-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let manifest = root.join("AndroidManifest.xml");
        fs::create_dir_all(&root).expect("manifest directory");
        let template = include_str!("../../../android/app/src/main/AndroidManifest.xml");
        fs::write(&manifest, template).expect("manifest");
        let start = "            <!-- pam-native:tv-launcher:start -->";
        let end = "            <!-- pam-native:tv-launcher:end -->";
        let filter = "            <intent-filter>\n                <category android:name=\"android.intent.category.LEANBACK_LAUNCHER\" />\n            </intent-filter>\n";
        replace_between_markers(&manifest, start, end, filter).expect("tv launcher");
        replace_between_markers(&manifest, start, end, filter).expect("idempotent tv launcher");
        let contents = fs::read_to_string(&manifest).expect("manifest");
        assert_eq!(contents.matches("LEANBACK_LAUNCHER").count(), 1);
        assert!(contents.contains("android:banner=\"@drawable/pam_tv_banner\""));
        replace_between_markers(&manifest, start, end, "").expect("phone only");
        assert_eq!(fs::read_to_string(&manifest).expect("manifest"), template);
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn android_orientations_lock_the_pam_activity() {
        use IosOrientation::*;
        assert_eq!(android_screen_orientation(&[]), None);
        assert_eq!(android_screen_orientation(&[Portrait]), Some("portrait"));
        assert_eq!(
            android_screen_orientation(&[PortraitUpsideDown, Portrait]),
            Some("sensorPortrait")
        );
        assert_eq!(
            android_screen_orientation(&[LandscapeRight]),
            Some("landscape")
        );
        assert_eq!(
            android_screen_orientation(&[LandscapeLeft]),
            Some("reverseLandscape")
        );
        assert_eq!(
            android_screen_orientation(&[LandscapeLeft, LandscapeRight]),
            Some("sensorLandscape")
        );
        assert_eq!(android_screen_orientation(&[Portrait, LandscapeLeft]), None);

        let root = std::env::temp_dir().join(format!(
            "pam-orientation-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let manifest = root.join("AndroidManifest.xml");
        fs::create_dir_all(&root).expect("manifest directory");
        let template = include_str!("../../../android/app/src/main/AndroidManifest.xml");
        assert!(!template.contains("screenOrientation"));
        fs::write(&manifest, template).expect("manifest");
        set_screen_orientation(&manifest, Some("portrait")).expect("portrait");
        set_screen_orientation(&manifest, Some("sensorPortrait")).expect("relock");
        let generated = fs::read_to_string(&manifest).expect("manifest");
        assert_eq!(generated.matches("android:screenOrientation=").count(), 1);
        assert_eq!(
            generated
                .matches("android.hardware.screen.portrait\" android:required=\"false\"")
                .count(),
            1
        );
        assert!(
            generated.contains("android.hardware.screen.landscape\" android:required=\"false\"")
        );
        let activity = generated
            .find("android:name=\".PamActivity\"")
            .expect("activity");
        let open = activity + generated[activity..].find('>').expect("open tag");
        assert!(generated[activity..open].contains("android:screenOrientation=\"sensorPortrait\""));
        assert!(!generated.contains("PamWebActivity\"\n            android:screenOrientation"));
        assert_eq!(pam_activity_config_changes(&generated).len(), 14);
        set_pam_activity_attribute(&manifest, "supportsPictureInPicture", Some("true"))
            .expect("picture in picture");
        let generated = fs::read_to_string(&manifest).expect("manifest");
        assert!(generated.contains(
            "android:name=\".PamActivity\"\n            android:supportsPictureInPicture=\"true\"\n            android:screenOrientation=\"sensorPortrait\"\n"
        ));
        set_screen_orientation(&manifest, None).expect("unlock");
        set_pam_activity_attribute(&manifest, "supportsPictureInPicture", None).expect("no pip");
        assert_eq!(fs::read_to_string(&manifest).expect("manifest"), template);
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn host_data_extraction_rules_exclude_every_domain() {
        // allowBackup="false" does not stop Android 12+ device transfer;
        // "root" alone leaves files/, databases/ and shared_prefs/ in it.
        let rules = include_str!("../../../android/app/src/main/res/xml/data_extraction_rules.xml");
        for section in ["cloud-backup", "device-transfer"] {
            let start = rules.find(&format!("<{section}")).expect(section);
            let end = rules.find(&format!("</{section}>")).expect(section);
            for domain in [
                "root",
                "file",
                "database",
                "sharedpref",
                "external",
                "device_root",
                "device_file",
                "device_database",
                "device_sharedpref",
            ] {
                assert!(
                    rules[start..end]
                        .contains(&format!("<exclude domain=\"{domain}\" path=\".\" />")),
                    "{section} keeps {domain}"
                );
            }
        }
    }

    #[test]
    fn android_queries_come_from_the_app_not_the_host_manifest() {
        let template = include_str!("../../../android/app/src/main/AndroidManifest.xml");
        for app_specific in ["com.instagram.android", "com.whatsapp", "smsto"] {
            assert!(
                !template.contains(app_specific),
                "host declares {app_specific}"
            );
        }
        let manifest: NativeManifest = serde_json::from_str(
            r#"{
                "version": 1,
                "applicationId": "app.pam.queries",
                "name": "Queries",
                "entry": "index.php",
                "android": {
                    "orientations": ["portrait"],
                    "pictureInPicture": true,
                    "queries": {
                        "packages": ["com.whatsapp", "com.instagram.android"],
                        "intents": [
                            { "action": "android.intent.action.SENDTO", "scheme": "smsto" },
                            { "action": "android.intent.action.SEND", "mimeType": "image/*" }
                        ]
                    }
                }
            }"#,
        )
        .expect("manifest");
        validate_android_queries(&manifest.android.queries).expect("valid queries");
        for invalid in [
            r#"{ "packages": ["whatsapp"] }"#,
            r#"{ "packages": ["com.x\" />"] }"#,
            r#"{ "intents": [{ "action": "SENDTO" }] }"#,
            r#"{ "intents": [{ "action": "a.B", "scheme": "1x" }] }"#,
            r#"{ "intents": [{ "action": "a.B", "mimeType": "image" }] }"#,
        ] {
            let queries: AndroidQueries = serde_json::from_str(invalid).expect("shape");
            assert!(validate_android_queries(&queries).is_err(), "{invalid}");
        }

        let root = std::env::temp_dir().join(format!(
            "pam-queries-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let path = root.join("AndroidManifest.xml");
        fs::create_dir_all(&root).expect("manifest directory");
        fs::write(&path, template).expect("manifest");
        add_queries(&path, &manifest.android.queries).expect("queries");
        add_queries(&path, &manifest.android.queries).expect("idempotent queries");
        let generated = fs::read_to_string(&path).expect("manifest");
        let start = generated.find("<queries>").expect("queries start");
        let end = generated.find("</queries>").expect("queries end");
        let queries = &generated[start..end];
        assert_eq!(
            queries
                .matches("<package android:name=\"com.whatsapp\" />")
                .count(),
            1
        );
        assert!(queries.contains("<package android:name=\"com.instagram.android\" />"));
        assert!(queries.contains(
            "<action android:name=\"android.intent.action.SENDTO\" />\n            <data android:scheme=\"smsto\" />"
        ));
        assert!(queries.contains("<data android:mimeType=\"image/*\" />"));
        add_queries(&path, &AndroidQueries::default()).expect("no queries");
        assert_eq!(fs::read_to_string(&path).expect("manifest"), template);
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn share_targets_render_send_multiple_only_where_allowed() {
        let root = std::env::temp_dir().join(format!(
            "pam-share-targets-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let manifest = root.join("AndroidManifest.xml");
        fs::create_dir_all(&root).expect("manifest directory");
        fs::write(
            &manifest,
            include_str!("../../../android/app/src/main/AndroidManifest.xml"),
        )
        .expect("manifest");
        let types = [
            plugin_share::ShareType {
                mime: "text/plain".to_owned(),
                multiple: false,
            },
            plugin_share::ShareType {
                mime: "image/*".to_owned(),
                multiple: true,
            },
        ];
        add_share_targets(&manifest, &types).expect("share targets");
        add_share_targets(&manifest, &types).expect("idempotent share targets");
        let generated = fs::read_to_string(&manifest).expect("generated manifest");
        assert_eq!(generated.matches("android.intent.action.SEND\"").count(), 2);
        assert_eq!(
            generated
                .matches("android.intent.action.SEND_MULTIPLE")
                .count(),
            1
        );
        let text = generated.find("text/plain").expect("text filter");
        let multiple = generated.find("SEND_MULTIPLE").expect("multiple filter");
        assert!(multiple > text);
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn generated_android_manifest_keeps_only_selected_optional_permissions() {
        let root = std::env::temp_dir().join(format!(
            "pam-permissions-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let manifest = root.join("AndroidManifest.xml");
        fs::create_dir_all(&root).expect("manifest directory");
        fs::write(
            &manifest,
            include_str!("../../../android/app/src/main/AndroidManifest.xml"),
        )
        .expect("manifest");

        sync_permissions(
            &manifest,
            &[
                "android.permission.CAMERA".to_owned(),
                "android.permission.POST_NOTIFICATIONS".to_owned(),
            ],
        )
        .expect("synchronize permissions");

        let generated = fs::read_to_string(&manifest).expect("generated manifest");
        assert!(generated.contains("android.permission.INTERNET"));
        assert!(generated.contains("android.permission.CAMERA"));
        assert!(generated.contains("android.permission.POST_NOTIFICATIONS"));
        for permission in OPTIONAL_ANDROID_PERMISSIONS {
            if matches!(
                *permission,
                "android.permission.CAMERA" | "android.permission.POST_NOTIFICATIONS"
            ) {
                continue;
            }
            assert!(!generated.contains(permission), "retained {permission}");
        }
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn generated_android_manifest_declares_communication_permissions() {
        let root = std::env::temp_dir().join(format!(
            "pam-communication-permissions-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let manifest = root.join("AndroidManifest.xml");
        fs::create_dir_all(&root).expect("manifest directory");
        fs::write(
            &manifest,
            include_str!("../../../android/app/src/main/AndroidManifest.xml"),
        )
        .expect("manifest");

        sync_permissions(
            &manifest,
            &[
                "android.permission.BLUETOOTH_CONNECT".to_owned(),
                "android.permission.READ_PHONE_STATE".to_owned(),
                "android.permission.USE_FULL_SCREEN_INTENT".to_owned(),
                "android.permission.WRITE_EXTERNAL_STORAGE".to_owned(),
            ],
        )
        .expect("synchronize permissions");

        let generated = fs::read_to_string(&manifest).expect("generated manifest");
        for permission in [
            "android.permission.BLUETOOTH_CONNECT",
            "android.permission.READ_PHONE_STATE",
            "android.permission.USE_FULL_SCREEN_INTENT",
        ] {
            assert!(
                generated.contains(&format!(
                    "<uses-permission android:name=\"{permission}\" />"
                )),
                "missing {permission}"
            );
        }
        assert!(generated.contains(
            "android:name=\"android.permission.WRITE_EXTERNAL_STORAGE\"\n        android:maxSdkVersion=\"28\""
        ));
        assert!(!generated.contains("android.permission.CAMERA"));
        let mut findings = Vec::new();
        audit_android_permission("app", "android.permission.READ_PHONE_STATE", &mut findings);
        assert_eq!(findings[0].rule, "android.sensitive-permission");
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn android_development_cleanup_preserves_the_generated_host() {
        let root = std::env::temp_dir().join(format!(
            "pam-android-dev-clean-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let application_build = root.join(".pam-native/android/app/build/outputs");
        let root_build = root.join(".pam-native/android/build");
        let gradle_cache = root.join(".pam-native/gradle-home/caches/modules");
        let gradle_daemon = root.join(".pam-native/gradle-home/daemon/8.0");
        let source = root.join(".pam-native/android/app/src/main/AndroidManifest.xml");
        fs::create_dir_all(&application_build).expect("application build");
        fs::create_dir_all(&root_build).expect("root build");
        fs::create_dir_all(&gradle_cache).expect("Gradle cache");
        fs::create_dir_all(&gradle_daemon).expect("Gradle daemon");
        fs::create_dir_all(source.parent().expect("source parent")).expect("sources");
        fs::write(application_build.join("app.apk"), [0_u8; 32]).expect("APK");
        fs::write(root_build.join("artifact.bin"), [0_u8; 32]).expect("build output");
        fs::write(gradle_cache.join("module.bin"), [0_u8; 32]).expect("cache");
        fs::write(gradle_daemon.join("daemon.bin"), [0_u8; 32]).expect("daemon");
        fs::write(&source, "<manifest />\n").expect("manifest");
        fs::write(
            root.join("pam-native.json"),
            r#"{"version":1,"applicationId":"dev.pam.cleanup","name":"Cleanup","entry":"index.php"}"#,
        )
        .expect("manifest");
        fs::write(root.join("index.php"), "<?php\n").expect("entry");
        fs::create_dir_all(root.join("vendor")).expect("vendor");
        fs::write(root.join("vendor/autoload.php"), "<?php\n").expect("autoload");

        clean_android_dev_artifacts(&root).expect("clean Android artifacts");

        assert!(!root.join(".pam-native/android/app/build").exists());
        assert!(!root.join(".pam-native/android/build").exists());
        assert!(!root.join(".pam-native/gradle-home/caches").exists());
        assert!(!root.join(".pam-native/gradle-home/daemon").exists());
        assert!(source.is_file());
        assert!(root.join(".pam-native/android/app/src").is_dir());
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn android_build_cleanup_preserves_only_the_dist_artifact() {
        let root = std::env::temp_dir().join(format!(
            "pam-android-build-clean-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let intermediate =
            root.join(".pam-native/android/app/build/outputs/apk/debug/app-debug.apk");
        fs::create_dir_all(intermediate.parent().expect("APK parent")).expect("APK output");
        fs::write(&intermediate, b"apk").expect("APK");
        fs::write(
            root.join("pam-native.json"),
            r#"{"version":1,"applicationId":"dev.pam.cleanup","name":"Cleanup App","entry":"index.php","versionName":"1.2.3"}"#,
        )
        .expect("manifest");
        fs::write(root.join("index.php"), "<?php\n").expect("entry");
        fs::create_dir_all(root.join("vendor")).expect("vendor");
        fs::write(root.join("vendor/autoload.php"), "<?php\n").expect("autoload");
        let project = load_project(&root).expect("project");

        let built = with_android_build_cleanup(&root, || {
            persist_built_apk(BuiltApk {
                project,
                path: intermediate,
                mode: BuildMode::Debug,
                installable: false,
            })
        })
        .expect("persist and clean");

        // macOS temp dirs live behind the /var -> /private/var link.
        assert_eq!(
            built.path.canonicalize().expect("built APK"),
            root.canonicalize()
                .expect("canonical test project")
                .join("dist/cleanup-app-1.2.3-android-debug.apk")
        );
        assert!(built.path.is_file());
        assert!(built.path.with_extension("apk.sha256").is_file());
        assert!(!root.join(".pam-native/android/app/build").exists());
        assert!(root.join("index.php").is_file());
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn ios_development_cleanup_removes_build_and_hot_reload_artifacts_only() {
        let root = std::env::temp_dir().join(format!(
            "pam-ios-dev-clean-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let derived_data = root.join(".pam-native/ios/App/DerivedData/Build/Products");
        let package_build = root.join(".pam-native/ios/App/build/export/App.ipa");
        let source = root.join(".pam-native/ios/App/Sources/AppDelegate.swift");
        let hot_reload = root.join(".pam-native/ios/HotReloadBundle/index.php");
        let neighboring_artifact = root.join("artifacts/release-evidence.json");
        fs::create_dir_all(&derived_data).expect("derived data");
        fs::create_dir_all(package_build.parent().expect("package build parent"))
            .expect("package build");
        fs::create_dir_all(source.parent().expect("source parent")).expect("sources");
        fs::create_dir_all(hot_reload.parent().expect("hot reload parent"))
            .expect("hot reload bundle");
        fs::create_dir_all(neighboring_artifact.parent().expect("artifact parent"))
            .expect("artifacts");
        fs::write(derived_data.join("application.bin"), [0_u8; 32]).expect("build output");
        fs::write(&package_build, [0_u8; 32]).expect("package output");
        fs::write(&source, "// generated host source\n").expect("source");
        fs::write(&hot_reload, "<?php\n").expect("hot reload entry");
        fs::write(&neighboring_artifact, "{}\n").expect("evidence");

        clean_ios_dev_artifacts(&root).expect("clean iOS artifacts");

        assert!(!root.join(".pam-native/ios/App/DerivedData").exists());
        assert!(!root.join(".pam-native/ios/App/build").exists());
        assert!(!root.join(".pam-native/ios/HotReloadBundle").exists());
        assert!(source.is_file());
        assert!(neighboring_artifact.is_file());
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn release_options_are_explicit_and_platform_safe() {
        let options = parse_release_options(
            ["application", "--platform", "android"]
                .into_iter()
                .map(OsString::from),
        )
        .expect("release options");
        assert_eq!(options.project, PathBuf::from("application"));
        assert_eq!(options.platform, ReleasePlatform::Android);
        assert!(
            parse_release_options(["--platform", "web"].into_iter().map(OsString::from)).is_err()
        );
    }

    #[test]
    fn doctor_fix_is_order_independent_and_defaults_to_current_project() {
        let (project, fix) =
            parse_doctor_options(["--fix"].into_iter().map(OsString::from)).expect("doctor");
        assert_eq!(project, PathBuf::from("."));
        assert!(fix);

        let (project, fix) =
            parse_doctor_options(["application", "--fix"].into_iter().map(OsString::from))
                .expect("doctor project");
        assert_eq!(project, PathBuf::from("application"));
        assert!(fix);
    }

    #[test]
    fn sdkmanager_is_discovered_from_versioned_command_line_tools() {
        let root = std::env::temp_dir().join(format!(
            "pam-sdkmanager-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let executable = if cfg!(windows) {
            root.join("cmdline-tools/12.0/bin/sdkmanager.bat")
        } else {
            root.join("cmdline-tools/12.0/bin/sdkmanager")
        };
        fs::create_dir_all(executable.parent().expect("parent")).expect("tools");
        fs::write(&executable, "").expect("sdkmanager");
        assert_eq!(sdkmanager(&root), Some(executable));
        fs::remove_dir_all(root).expect("cleanup");
    }
}

#[cfg(test)]
mod bundle_exclusion_tests {
    use super::*;

    #[test]
    fn community_bundle_keeps_php_resources_and_omits_sdk_host_material() {
        let root = std::env::temp_dir().join(format!("pam-sdk-bundle-{}", std::process::id()));
        let source = root.join("source");
        let output = root.join("output");
        let retained = [
            "index.php",
            "src/android/Screen.php",
            "vendor/autoload.php",
            "vendor/composer/autoload_real.php",
            "vendor/phpunit/phpunit/src/Framework/TestCase.php",
            "vendor/other/plugin/android/template.json",
            "vendor/pushinbr/pam-native/composer.json",
            "vendor/pushinbr/pam-native/packages/native/src/Component.php",
            "vendor/pushinbr/pam-native/packages/native/resources/icons.svg",
        ];
        for path in retained {
            let path = source.join(path);
            fs::create_dir_all(path.parent().unwrap()).unwrap();
            fs::write(path, "<?php // retained runtime file").unwrap();
        }
        let sdk = source.join("vendor/pushinbr/pam-native");
        // A clean Composer distribution can contain more than the hot-reload
        // limit in host sources. Their bytes must never reach the device bundle.
        for directory in ["android", "crates", "ios", "docs", "runtime", "scripts"] {
            fs::create_dir_all(sdk.join(directory)).unwrap();
            fs::write(
                sdk.join(directory).join("host-source"),
                vec![0; 3 * 1024 * 1024],
            )
            .unwrap();
        }
        fs::create_dir_all(&output).unwrap();
        let mut budget = CopyBudget::default();
        copy_project_files(&source, &source, &output, &mut budget, &[]).unwrap();
        for path in retained {
            assert!(output.join(path).is_file(), "runtime file missing: {path}");
        }
        assert_eq!(budget.files, retained.len());
        assert!(
            encode_bundle(&output, MAX_UPDATE_BUNDLE_BYTES, "update")
                .unwrap()
                .len()
                < 4096
        );
        fs::remove_dir_all(root).unwrap();
    }

    #[test]
    fn staging_omits_exclusions_and_preserves_application_files() {
        let root = std::env::temp_dir().join(format!("pam-exclusions-{}", std::process::id()));
        let source = root.join("source");
        let output = root.join("output");
        fs::create_dir_all(source.join("BASE LAYOUT/Fintech App")).unwrap();
        fs::create_dir_all(source.join("src")).unwrap();
        fs::create_dir_all(&output).unwrap();
        fs::write(source.join("BASE LAYOUT/Fintech App/design.json"), "{}").unwrap();
        fs::write(source.join("src/Page.pam"), "<?php ?>").unwrap();
        fs::write(source.join("phpunit.xml"), "tests").unwrap();
        fs::write(source.join("phpunit.xml.bak"), "keep").unwrap();
        fs::write(source.join(".pamignore"), "BASE LAYOUT/\nphpunit.xml\n").unwrap();
        let exclusions = read_bundle_exclusions(&source).unwrap();
        let mut budget = CopyBudget { files: 0, bytes: 0 };
        copy_project_files(&source, &source, &output, &mut budget, &exclusions).unwrap();
        assert!(!output.join("BASE LAYOUT").exists());
        assert!(!output.join("phpunit.xml").exists());
        assert!(!output.join(".pamignore").exists());
        assert_eq!(
            fs::read_to_string(output.join("src/Page.pam")).unwrap(),
            "<?php ?>"
        );
        assert!(output.join("phpunit.xml.bak").is_file());
        assert_eq!(budget.files, 2);
        fs::remove_dir_all(root).unwrap();
    }

    #[test]
    fn excludes_reference_directories_with_spaces_and_exact_files() {
        let rules =
            parse_bundle_exclusions("# references\nBASE LAYOUT/\nconfig/local.php\n").unwrap();
        assert!(
            rules
                .iter()
                .any(|rule| Path::new("BASE LAYOUT/Fintech App/manifest.json").starts_with(rule))
        );
        assert!(
            rules
                .iter()
                .any(|rule| Path::new("config/local.php").starts_with(rule))
        );
        assert!(
            !rules
                .iter()
                .any(|rule| Path::new("config/local.php.bak").starts_with(rule))
        );
        assert!(
            !rules
                .iter()
                .any(|rule| Path::new("src/Welcome.pam").starts_with(rule))
        );
    }

    #[test]
    fn rejects_escape_paths_and_unsupported_patterns() {
        for input in [
            "../secret",
            "/etc",
            "*",
            "!src",
            "C:/files",
            "./",
            "foo/../bar",
        ] {
            assert!(parse_bundle_exclusions(input).is_err(), "{input}");
        }
    }
    #[test]
    fn staged_bundles_drop_the_sdk_build_tooling() {
        let root = std::env::temp_dir().join(format!(
            "pam-prune-tooling-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let sdk = root.join("vendor/pushinbr/pam-native/packages/native/src");
        fs::create_dir_all(sdk.join("Tooling")).expect("tooling");
        fs::write(sdk.join("Tooling/TvAudit.php"), "<?php").expect("audit");
        fs::write(sdk.join("App.php"), "<?php").expect("app");
        prune_build_tooling(&root).expect("prune");
        prune_build_tooling(&root).expect("prune again");
        assert!(!sdk.join("Tooling").exists());
        assert!(sdk.join("App.php").is_file());
        fs::remove_dir_all(root).expect("cleanup");
    }

    #[test]
    fn linking_open_schemes_reach_queries_resources_and_info_plist() {
        let linking: LinkingOptions =
            serde_json::from_value(serde_json::json!({"openSchemes": ["otpauth", "whatsapp"]}))
                .unwrap();
        linking.validate().unwrap();
        for bad in [
            serde_json::json!({"openSchemes": ["file"]}),
            serde_json::json!({"openSchemes": ["intent"]}),
            serde_json::json!({"openSchemes": ["javascript"]}),
            serde_json::json!({"openSchemes": ["OTPAUTH"]}),
            serde_json::json!({"openSchemes": ["https"]}),
            serde_json::json!({"openSchemes": ["otpauth", "otpauth"]}),
            serde_json::json!({"openSchemes": ["bad scheme"]}),
        ] {
            let options: LinkingOptions = serde_json::from_value(bad.clone()).unwrap();
            assert!(options.validate().is_err(), "{bad}");
        }
        assert!(
            serde_json::from_value::<LinkingOptions>(serde_json::json!({"schemes": []})).is_err()
        );

        let root = std::env::temp_dir().join(format!(
            "pam-open-schemes-{}",
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        let manifest = root.join("AndroidManifest.xml");
        fs::create_dir_all(&root).expect("manifest directory");
        let template = include_str!("../../../android/app/src/main/AndroidManifest.xml");
        fs::write(&manifest, template).expect("manifest");
        add_open_scheme_queries(&manifest, &linking.open_schemes).expect("queries");
        add_open_scheme_queries(&manifest, &linking.open_schemes).expect("queries again");
        let generated = fs::read_to_string(&manifest).expect("generated");
        let queries =
            &generated[generated.find("<queries>").unwrap()..generated.find("</queries>").unwrap()];
        assert_eq!(
            queries.matches("android:scheme=\"otpauth\"").count(),
            1,
            "idempotent"
        );
        assert_eq!(queries.matches("android:scheme=\"whatsapp\"").count(), 1);
        add_open_scheme_queries(&manifest, &[]).expect("queries removed");
        assert_eq!(fs::read_to_string(&manifest).expect("manifest"), template);
        fs::remove_dir_all(root).expect("cleanup");

        let resources = linking_resources(&linking.open_schemes);
        assert!(resources.contains("<string-array name=\"pam_open_url_schemes\""));
        assert!(
            resources.contains("<item>otpauth</item>")
                && resources.contains("<item>whatsapp</item>")
        );
        assert_eq!(
            linking_resources(&[]),
            include_str!("../../../android/app/src/main/res/values/pam_linking.xml"),
            "the checked-in default is the generated empty list"
        );

        let mut info = serde_json::json!({"LSApplicationQueriesSchemes": ["instagram", "otpauth"]});
        merge_ios_open_schemes(&linking, &mut info).unwrap();
        merge_ios_open_schemes(&linking, &mut info).unwrap();
        assert_eq!(
            info["LSApplicationQueriesSchemes"],
            serde_json::json!(["instagram", "otpauth", "whatsapp"])
        );
        assert_eq!(
            info["PamOpenURLSchemes"],
            serde_json::json!(["otpauth", "whatsapp"])
        );
        let mut empty = serde_json::json!({});
        merge_ios_open_schemes(&LinkingOptions::default(), &mut empty).unwrap();
        assert_eq!(empty, serde_json::json!({"PamOpenURLSchemes": []}));
    }

    #[test]
    fn ios_links_merge_preserves_plugin_entitlements_and_diagnostics() {
        let ios: IosOptions = serde_json::from_value(serde_json::json!({
            "urlSchemes": ["zechat"], "associatedDomains": ["applinks:zechat.com.br", "applinks:*.example.com"]
        })).unwrap();
        let mut info = serde_json::json!({"CFBundleURLTypes": [
            {"CFBundleURLName":"Diagnostics", "CFBundleURLSchemes":["pam-native-aabbcc"]},
            {"CFBundleURLName":"Plugin", "CFBundleURLSchemes":["plugin-login"]}
        ], "NSCameraUsageDescription":"Camera"});
        let mut entitlements = serde_json::json!({"com.apple.security.application-groups":["group.example"],
            "aps-environment":"development", "com.apple.developer.associated-domains":["applinks:plugin.example"]});
        assert!(merge_ios_links(&ios, &mut info, &mut entitlements).unwrap());
        assert_eq!(info["CFBundleURLTypes"].as_array().unwrap().len(), 3);
        assert_eq!(
            info["CFBundleURLTypes"][0]["CFBundleURLSchemes"][0],
            "pam-native-aabbcc"
        );
        assert_eq!(
            info["CFBundleURLTypes"][2]["CFBundleURLSchemes"][0],
            "zechat"
        );
        assert_eq!(info["NSCameraUsageDescription"], "Camera");
        assert_eq!(
            entitlements["com.apple.security.application-groups"][0],
            "group.example"
        );
        assert_eq!(entitlements["aps-environment"], "development");
        assert_eq!(
            entitlements["com.apple.developer.associated-domains"]
                .as_array()
                .unwrap()
                .len(),
            3
        );
        merge_ios_links(&ios, &mut info, &mut entitlements).unwrap();
        assert_eq!(
            info["CFBundleURLTypes"].as_array().unwrap().len(),
            3,
            "repeated preparation is idempotent"
        );
    }

    #[test]
    fn ios_app_options_merge_privacy_strings_orientations_and_bundle_id() {
        let ios: IosOptions = serde_json::from_value(serde_json::json!({
            "bundleIdentifier": "com.example.legacy-app",
            "usageDescriptions": {"NSPhotoLibraryUsageDescription": "Choose photos."},
            "orientations": ["portrait"]
        }))
        .unwrap();
        validate_ios_app_options(&ios).unwrap();
        let mut info = serde_json::json!({
            "NSPhotoLibraryUsageDescription": "Plugin default",
            "UISupportedInterfaceOrientations": ["UIInterfaceOrientationLandscapeLeft"]
        });
        merge_ios_app_info(&ios, &mut info).unwrap();
        assert_eq!(info["NSPhotoLibraryUsageDescription"], "Choose photos.");
        assert_eq!(
            info["UISupportedInterfaceOrientations"],
            serde_json::json!(["UIInterfaceOrientationPortrait"])
        );
        assert_eq!(
            info["UISupportedInterfaceOrientations~ipad"],
            serde_json::json!(["UIInterfaceOrientationPortrait"])
        );
        assert_eq!(
            info["UIRequiresFullScreen"],
            serde_json::json!(true),
            "a locked iPad app must opt out of multitasking to pass App Store validation"
        );

        for bundle in ["single", "com.bad_underscore", "com..empty", ""] {
            let ios = IosOptions {
                bundle_identifier: Some(bundle.to_owned()),
                ..IosOptions::default()
            };
            assert!(
                validate_ios_app_options(&ios).is_err(),
                "accepted {bundle:?}"
            );
        }
        let mut ios = IosOptions::default();
        ios.usage_descriptions
            .insert("CameraPermission".to_owned(), "x".to_owned());
        assert!(validate_ios_app_options(&ios).is_err());
        let ios = IosOptions {
            orientations: vec![IosOrientation::Portrait, IosOrientation::Portrait],
            ..IosOptions::default()
        };
        assert!(validate_ios_app_options(&ios).is_err());
    }

    #[test]
    fn ios_all_or_no_orientations_keep_ipad_multitasking() {
        let all: IosOptions = serde_json::from_value(serde_json::json!({
            "orientations": ["portrait", "portraitUpsideDown", "landscapeLeft", "landscapeRight"]
        }))
        .unwrap();
        let mut info = serde_json::json!({});
        merge_ios_app_info(&all, &mut info).unwrap();
        assert_eq!(
            info["UISupportedInterfaceOrientations~ipad"]
                .as_array()
                .unwrap()
                .len(),
            4
        );
        assert!(info.get("UIRequiresFullScreen").is_none());

        let mut untouched = serde_json::json!({});
        merge_ios_app_info(&IosOptions::default(), &mut untouched).unwrap();
        assert!(untouched.get("UIRequiresFullScreen").is_none());
        assert!(untouched.get("UISupportedInterfaceOrientations").is_none());

        let landscape: IosOptions = serde_json::from_value(serde_json::json!({
            "orientations": ["landscapeLeft", "landscapeRight"]
        }))
        .unwrap();
        let mut info = serde_json::json!({});
        merge_ios_app_info(&landscape, &mut info).unwrap();
        assert_eq!(info["UIRequiresFullScreen"], serde_json::json!(true));
    }

    #[test]
    fn ios_product_name_is_ascii_and_keeps_ascii_names() {
        for name in ["PAM Native", "My App 2", "Buck's Shop!", "a_b-c"] {
            assert_eq!(ios_product_name(name, "com.example.app"), name);
        }
        assert_eq!(ios_product_name("Zé Chat", "app.pam.zechat"), "Ze Chat");
        // The same name decomposed (NFD), as APFS stores it.
        assert_eq!(
            ios_product_name("Ze\u{301} Chat", "app.pam.zechat"),
            "Ze Chat"
        );
        assert_eq!(
            ios_product_name("Ação Çedilha ãõ", "com.example.app"),
            "Acao Cedilha ao"
        );
        assert_eq!(
            ios_product_name("Straße Œuvre Łódź Ærø", "com.example.app"),
            "Strasse OEuvre Lodz AEro"
        );
        assert_eq!(
            ios_product_name("Café ☕ & Co", "com.example.app"),
            "Cafe Co"
        );
        assert_eq!(ios_product_name("日本語", "com.example.my-shop"), "my-shop");
        assert_eq!(ios_product_name("☕", "☕"), "PamNativeApp");
        for name in ["Zé Chat", "Ñandú", "øæå ÀÿŽž", "日本語"] {
            let product = ios_product_name(name, "com.example.app");
            assert!(!product.is_empty());
            assert!(
                product
                    .bytes()
                    .all(|byte| byte.is_ascii_alphanumeric() || b" -_".contains(&byte)),
                "{product:?}"
            );
        }
    }

    #[test]
    fn ios_info_plist_shows_the_manifest_name_with_accents() {
        let template: serde_json::Value = serde_json::json!({
            "CFBundleDisplayName": "$(PRODUCT_NAME)",
            "CFBundleExecutable": "$(EXECUTABLE_NAME)",
            "CFBundleName": "$(PRODUCT_NAME)"
        });
        let mut info = template.clone();
        merge_ios_app_names("Zé Chat", &mut info).unwrap();
        assert_eq!(info["CFBundleDisplayName"], "Zé Chat");
        assert_eq!(info["CFBundleName"], "Zé Chat");
        assert_eq!(info["CFBundleExecutable"], "$(EXECUTABLE_NAME)");

        let host = include_str!("../../../ios-host/App/Info.plist");
        assert!(host.contains("<string>$(EXECUTABLE_NAME)</string>"));
        let pbx = include_str!("../../../ios-host/PamNativeApp.xcodeproj/project.pbxproj");
        assert_eq!(
            pbx.matches("PRODUCT_NAME = \"__PAM_APPLICATION_NAME__\";")
                .count(),
            2,
            "the app target's PRODUCT_NAME is the substituted ASCII product name"
        );
    }

    #[test]
    fn ios_host_bundles_a_privacy_manifest_for_the_runtime_apis() {
        // App Store Connect rejects uploads whose binaries call required-reason
        // APIs without a privacy manifest. The runtime reads UserDefaults, file
        // timestamps (Swift and libphp stat), elapsed time (systemUptime and
        // CACurrentMediaTime) and free disk space (libphp statfs).
        let manifest = include_str!("../../../ios-host/App/PrivacyInfo.xcprivacy");
        for expected in [
            "<key>NSPrivacyTracking</key>\n    <false/>",
            "<key>NSPrivacyTrackingDomains</key>\n    <array/>",
            "<key>NSPrivacyCollectedDataTypes</key>\n    <array/>",
        ] {
            assert!(manifest.contains(expected), "missing {expected}");
        }
        for (category, reason) in [
            ("UserDefaults", "CA92.1"),
            ("FileTimestamp", "C617.1"),
            ("SystemBootTime", "35F9.1"),
            ("DiskSpace", "E174.1"),
        ] {
            let entry = format!(
                "<string>NSPrivacyAccessedAPICategory{category}</string>\n            \
                 <key>NSPrivacyAccessedAPITypeReasons</key>\n            <array>\n                \
                 <string>{reason}</string>"
            );
            assert!(manifest.contains(&entry), "missing {category} {reason}");
        }

        let pbx = include_str!("../../../ios-host/PamNativeApp.xcodeproj/project.pbxproj");
        assert!(pbx.contains(
            "200000000000000000000008 /* PrivacyInfo.xcprivacy */ = {isa = PBXFileReference; \
             lastKnownFileType = text.xml; path = PrivacyInfo.xcprivacy; sourceTree = \"<group>\"; };"
        ));
        assert!(pbx.contains(
            "100000000000000000000009 /* PrivacyInfo.xcprivacy in Resources */ = {isa = PBXBuildFile; \
             fileRef = 200000000000000000000008 /* PrivacyInfo.xcprivacy */; };"
        ));
        assert!(pbx.contains(
            "children = (200000000000000000000001, 200000000000000000000007, 200000000000000000000008); path = App;"
        ));
        assert!(pbx.contains(
            "300000000000000000000002 = {isa = PBXResourcesBuildPhase; buildActionMask = 2147483647; \
             files = (100000000000000000000003, 100000000000000000000008, 100000000000000000000009);"
        ));
    }

    #[test]
    fn ios_development_region_and_localizations_reach_info_plist_and_project() {
        let ios: IosOptions = serde_json::from_value(serde_json::json!({
            "developmentRegion": "pt-BR",
            "localizations": ["en", "pt-BR"]
        }))
        .unwrap();
        validate_ios_app_options(&ios).unwrap();
        let mut info = serde_json::json!({
            "CFBundleDevelopmentRegion": "$(DEVELOPMENT_LANGUAGE)"
        });
        merge_ios_app_info(&ios, &mut info).unwrap();
        assert_eq!(info["CFBundleDevelopmentRegion"], "pt-BR");
        assert_eq!(
            info["CFBundleLocalizations"],
            serde_json::json!(["pt-BR", "en"])
        );

        let template = include_str!("../../../ios-host/PamNativeApp.xcodeproj/project.pbxproj");
        let pbx = apply_ios_project_regions(template, &ios).unwrap();
        assert!(pbx.contains("developmentRegion = \"pt-BR\";"));
        assert!(pbx.contains("knownRegions = (\"pt-BR\", \"en\", \"Base\");"));
        assert!(!pbx.contains("developmentRegion = en;"));

        let default = IosOptions::default();
        assert_eq!(
            apply_ios_project_regions(template, &default).unwrap(),
            template
        );
        let mut untouched = serde_json::json!({});
        merge_ios_app_info(&default, &mut untouched).unwrap();
        assert!(untouched.get("CFBundleLocalizations").is_none());

        for tag in ["", "p", "portuguese", "pt_BR", "pt-", "pt-BR\""] {
            let ios = IosOptions {
                development_region: Some(tag.to_owned()),
                ..IosOptions::default()
            };
            assert!(validate_ios_app_options(&ios).is_err(), "accepted {tag:?}");
        }
        let ios = IosOptions {
            localizations: vec!["pt-BR".to_owned(), "pt-br".to_owned()],
            ..IosOptions::default()
        };
        assert!(validate_ios_app_options(&ios).is_err());
    }

    #[test]
    fn ios_links_validate_bounds_reserved_schemes_and_domain_syntax() {
        for scheme in [
            "",
            "https",
            "file",
            "pam-native-abcd",
            "bad scheme",
            "1invalid",
            "zechat://",
        ] {
            let mut ios = IosOptions::default();
            ios.url_schemes.push(scheme.to_owned());
            assert!(validate_ios_links(&ios).is_err(), "accepted {scheme:?}");
        }
        for domain in [
            "example.com",
            "applinks:",
            "applinks:bad/path",
            "applinks:bad?mode=developer",
            "applinks:bad..host",
            "applinks:host.-bad",
            "applinks:*",
        ] {
            let mut ios = IosOptions::default();
            ios.associated_domains.push(domain.to_owned());
            assert!(validate_ios_links(&ios).is_err(), "accepted {domain:?}");
        }
        let mut ios = IosOptions {
            url_schemes: vec!["zechat".into(), "ZECHAT".into()],
            ..IosOptions::default()
        };
        assert!(validate_ios_links(&ios).is_err());
        ios.url_schemes = (0..33).map(|n| format!("app{n}")).collect();
        assert!(validate_ios_links(&ios).is_err());
        ios.url_schemes.clear();
        let mut info = serde_json::json!({});
        let mut entitlements = serde_json::json!({});
        assert!(!merge_ios_links(&ios, &mut info, &mut entitlements).unwrap());
        assert_eq!(info, serde_json::json!({}));
        ios.associated_domains = vec!["applinks:example.com".into()];
        entitlements =
            serde_json::json!({"com.apple.developer.associated-domains":"invalid plugin value"});
        assert!(merge_ios_links(&ios, &mut info, &mut entitlements).is_err());
    }

    #[test]
    fn ios_push_entitlement_follows_the_build_configuration() {
        let mut entitlements = serde_json::json!({});
        assert!(!apply_ios_push_entitlement(&mut entitlements, false));
        assert_eq!(entitlements, serde_json::json!({}));

        assert!(apply_ios_push_entitlement(&mut entitlements, true));
        assert_eq!(
            entitlements["aps-environment"],
            serde_json::json!("$(PAM_APS_ENVIRONMENT)")
        );

        // A plugin's fixed `development` would sign Release for the sandbox.
        let mut plugin = serde_json::json!({"aps-environment": "development"});
        assert!(apply_ios_push_entitlement(&mut plugin, false));
        assert_eq!(
            plugin["aps-environment"],
            serde_json::json!("$(PAM_APS_ENVIRONMENT)")
        );

        let project = include_str!("../../../ios-host/PamNativeApp.xcodeproj/project.pbxproj");
        assert_eq!(
            project
                .matches("PAM_APS_ENVIRONMENT = development;")
                .count(),
            1
        );
        assert_eq!(
            project.matches("PAM_APS_ENVIRONMENT = production;").count(),
            1
        );
        let debug = project
            .lines()
            .find(|line| line.contains("PAM_APS_ENVIRONMENT = development;"))
            .expect("debug app configuration");
        assert!(debug.contains("name = Debug;"));
        assert!(debug.contains("__PAM_CODE_SIGN_ENTITLEMENTS__"));
        let release = project
            .lines()
            .find(|line| line.contains("PAM_APS_ENVIRONMENT = production;"))
            .expect("release app configuration");
        assert!(release.contains("name = Release;"));
        assert!(release.contains("__PAM_CODE_SIGN_ENTITLEMENTS__"));
    }

    #[test]
    fn ios_firebase_config_compiles_the_fcm_token_bridge() {
        let root = std::env::temp_dir().join(format!(
            "pam-ios-firebase-{}-{}",
            std::process::id(),
            SystemTime::now()
                .duration_since(SystemTime::UNIX_EPOCH)
                .expect("clock")
                .as_nanos()
        ));
        fs::create_dir_all(root.join("vendor")).expect("vendor");
        fs::write(root.join("vendor/autoload.php"), "<?php\n").expect("autoload");
        fs::write(root.join("index.php"), "<?php\n").expect("entry");
        fs::write(
            root.join(MANIFEST_NAME),
            r#"{
                "version": 1,
                "applicationId": "app.pam.push",
                "name": "Push",
                "entry": "index.php",
                "modules": [],
                "views": []
            }"#,
        )
        .expect("manifest");
        let native_home = root.join("pam-native-home");
        fs::create_dir_all(native_home.join("ios/Firebase")).expect("native iOS package");
        fs::write(native_home.join("ios/Package.swift"), "// fixture\n").expect("Package.swift");
        fs::write(
            native_home.join(IOS_FIREBASE_BRIDGE),
            include_str!("../../../ios/Firebase/PamFirebaseMessaging.swift"),
        )
        .expect("bridge");
        let package = root.join(".pam-native/ios/PamNativePlugins");
        let sources = package.join("Sources/PamNativePlugins");

        let project = load_project(&root).expect("project");
        assert!(ios_firebase_config(&root).is_none());
        write_ios_plugin_package(&project, &native_home).expect("package without Firebase");
        let manifest = fs::read_to_string(package.join("Package.swift")).expect("Package.swift");
        assert!(!manifest.contains("firebase-ios-sdk"));
        assert!(!manifest.contains("resources:"));
        assert!(!sources.join("PamFirebaseMessaging.swift").exists());
        let registry =
            fs::read_to_string(sources.join("PamNativePlugins.swift")).expect("registry");
        assert!(!registry.contains("PamFirebaseMessaging"));

        fs::create_dir_all(root.join(".pam")).expect(".pam");
        fs::write(root.join(".pam/GoogleService-Info.plist"), "<plist/>\n").expect("plist");
        assert_eq!(
            ios_firebase_config(&root),
            Some(root.join(".pam/GoogleService-Info.plist"))
        );
        write_ios_plugin_package(&project, &native_home).expect("package with Firebase");
        let manifest = fs::read_to_string(package.join("Package.swift")).expect("Package.swift");
        assert!(manifest.contains(
            ".package(url: \"https://github.com/firebase/firebase-ios-sdk.git\", exact: \"12.17.0\")"
        ));
        assert!(
            manifest
                .contains(".product(name: \"FirebaseMessaging\", package: \"firebase-ios-sdk\")")
        );
        assert!(
            manifest.contains(".product(name: \"FirebaseCore\", package: \"firebase-ios-sdk\")")
        );
        assert!(manifest.contains("resources: [.copy(\"GoogleService-Info.plist\")]"));
        assert_eq!(
            fs::read_to_string(sources.join("GoogleService-Info.plist")).expect("bundled plist"),
            "<plist/>\n"
        );
        let bridge =
            fs::read_to_string(sources.join("PamFirebaseMessaging.swift")).expect("bridge");
        assert!(bridge.contains("PamPushNotifications.tokenProvider = shared"));
        assert!(bridge.contains("setAPNSToken(apnsToken, type: .unknown)"));
        let registry =
            fs::read_to_string(sources.join("PamNativePlugins.swift")).expect("registry");
        let install = registry
            .find("PamFirebaseMessaging.install()")
            .expect("install");
        assert!(install < registry.find("return [:]").expect("modules"));
        let _ = fs::remove_dir_all(&root);
    }

    #[test]
    fn ios_link_host_hooks_cover_cold_warm_universal_and_diagnostics() {
        let host = include_str!("../../../ios-host/App/PamAppDelegate.swift");
        let project = include_str!("../../../ios-host/PamNativeApp.xcodeproj/project.pbxproj");
        assert!(
            host.find("PamLinking.captureInitial(url)").unwrap()
                < host.find("runtime.start(").unwrap()
        );
        assert!(host.contains("launchOptions?[.userActivityDictionary]"));
        assert!(host.contains("continue userActivity: NSUserActivity"));
        assert!(host.contains("NSUserActivityTypeBrowsingWeb"));
        assert!(host.contains("guard acceptsApplicationURL(url) else { return false }"));
        assert_eq!(host.matches("PamLinking.open(url)").count(), 2);
        assert!(host.contains("publishDiagnostics(snapshot, requestID: requestID)"));
        assert!(host.contains("CFBundleURLSchemes"));
        assert_eq!(
            project
                .matches("SWIFT_ACTIVE_COMPILATION_CONDITIONS = DEBUG")
                .count(),
            3,
            "every Debug scope must compile the host and UI driver diagnostic hooks"
        );
        assert_eq!(
            project
                .matches("SWIFT_OPTIMIZATION_LEVEL = \"-Onone\"")
                .count(),
            3,
            "Debug builds must remain debuggable and must not inherit Release optimisation"
        );
        assert_eq!(
            project.matches(IOS_ROOT_GROUP_CHILDREN).count(),
            1,
            "extension integration must target the current root group, including UI tests"
        );
        assert_eq!(project.matches(IOS_PRODUCT_GROUP_CHILDREN).count(), 1);
        assert_eq!(project.matches(IOS_PROJECT_TARGETS).count(), 1);
    }
}
