<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Commands\Inspect;
use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\Type;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;
use Pam\Native\Protocol;

/**
 * The generated Xcode project (`.pam-native/ios/App`, `.pam-native/tvos/App`):
 * the SDK `ios-host` template, the PHP runtime and engine frameworks, the
 * bundle, the merged Info.plist and entitlements, launch assets, app icon and
 * plugin app extensions (`prepare_apple` and its helpers in mobile.rs).
 * pbxproj object ids of extensions are derived from their names
 * ({@see self::pbxId()}), so the project is reproducible byte for byte.
 */
final class AppleHost
{
    public const string TVOS_MINIMUM = '15.0';
    private const string APS_ENVIRONMENT = '$(PAM_APS_ENVIRONMENT)';
    /** `UIRequiresFullScreenIgnoredStartingWithVersion`: iOS and iPadOS from 26 ignore `UIRequiresFullScreen` (read from 26.2 on). */
    private const string FULL_SCREEN_IGNORED_FROM = '26';
    private const int MAX_IOS_RUNTIME_ARCHIVE_BYTES = 512 * 1024 * 1024;
    private const int MAX_APPLE_ENGINE_ARCHIVE_BYTES = 256 * 1024 * 1024;
    private const int MAX_CHECKSUM_BYTES = 4 * 1024;
    private const string ROOT_GROUP_CHILDREN = 'children = (400000000000000000000002, 400000000000000000000003, 400000000000000000000004, 400000000000000000000006, 400000000000000000000005);';
    private const string PRODUCT_GROUP_CHILDREN = 'children = (200000000000000000000006, 200000000000000000000012); name = Products;';
    private const string PROJECT_TARGETS = 'targets = (500000000000000000000001, 500000000000000000000003);';
    private const array EXTENSION_KINDS = [1 => 'share', 2 => 'widget', 3 => 'notificationService', 4 => 'intents', 5 => 'liveActivity'];
    /**
     * Swift condition of each device permission the PamNative target can
     * compile, with the Info.plist usage description that turns it on and the
     * framework that turns it on when a plugin links it (board #738).
     *
     * @var array<string, array{0: string, 1: ?string}>
     */
    private const array PERMISSION_CONDITIONS = [
        'PAM_PERMISSION_BLUETOOTH' => ['NSBluetoothAlwaysUsageDescription', null],
        'PAM_PERMISSION_CAMERA' => ['NSCameraUsageDescription', null],
        'PAM_PERMISSION_CONTACTS' => ['NSContactsUsageDescription', null],
        'PAM_PERMISSION_LOCATION' => ['NSLocationWhenInUseUsageDescription', null],
        'PAM_PERMISSION_MICROPHONE' => ['NSMicrophoneUsageDescription', null],
        // A plugin that links Photos (pam-native-media) calls the public
        // PamPhotoAssetURI API, and already brings the framework itself.
        'PAM_PERMISSION_PHOTOS' => ['NSPhotoLibraryUsageDescription', 'Photos'],
    ];
    private const string PERMISSION_CONDITIONS_LINE = '/^let pamPermissionConditions: \[String\] = \[[^\n]*\]$/m';
    private const string DARK_APPEARANCE = "      \"appearances\" : [\n        {\n          \"appearance\" : \"luminosity\",\n          \"value\" : \"dark\"\n        }\n      ],\n";
    private const string CATALOG_INFO = "  \"info\" : {\n    \"author\" : \"xcode\",\n    \"version\" : 1\n  }\n}\n";

    /** `AppleOs::name`. */
    public static function osName(string $os): string
    {
        return $os === 'ios' ? 'iOS' : 'tvOS';
    }

    public static function applicationId(array $manifest): string
    {
        return $manifest['ios']['bundle_identifier'] ?? $manifest['application_id'];
    }

    /** `prepare_apple`: the Xcode workspace of `$os` (`ios` or `tvos`). */
    public static function prepare(Project $project, string $os): string
    {
        $project->requireIosPluginMinimum();
        $nativeHome = Runtime::nativeHome();
        $runtime = Runtime::resolve($project->manifest, Runtime::pamHome());
        $slot = $os === 'ios' ? $runtime->iosRoot : $runtime->tvosRoot;
        if (self::phpReady($slot)) {
            $runtimeRoot = $slot;
        } elseif ($os === 'ios') {
            // PAM releases ship an empty iOS slot: the verified PHP XCFramework
            // is a separate immutable asset, downloaded once and cached.
            try {
                $runtimeRoot = self::resolveIosPhpRuntime($runtime);
            } catch (Failure $download) {
                throw new Failure('verified PHP ' . $runtime->release['php_version'] . ' iOS runtime is missing (' . $download->getMessage()
                    . '). It downloads from the `runtime-ios-' . $runtime->id . '` PAM release; to build it locally instead (opt-in, about an '
                    . 'hour), run `runtime-builder/ios/build.sh --php ' . $project->manifest['runtime']['php'] . ' all` in a PAM checkout and '
                    . 'point PAM_HOME at it (expected ' . Fs::display($slot) . ')');
            }
        } else {
            throw new Failure('verified PHP ' . $runtime->release['php_version'] . ' ' . self::osName($os)
                . ' runtime is missing; build it on macOS with `runtime-builder/ios/build.sh --php ' . $project->manifest['runtime']['php']
                . ' tvos` (expected ' . Fs::display($slot) . ')');
        }
        $engineRoot = self::resolveEngine($runtimeRoot, $nativeHome, $os);
        RuntimeInstall::writeLock($project, $runtime);
        PluginPlans::writeLock($project);
        PluginPlans::writeIosPlan($project);

        $source = Fs::join($nativeHome, 'ios-host');
        $workspace = Fs::join(Fs::join(Fs::join($project->root, '.pam-native'), $os), 'App');
        self::createDirAll($workspace, 'cannot create ' . Fs::display($workspace) . ': ');
        AndroidHost::pruneTree($source, $workspace, ['build', 'DerivedData']);
        AndroidHost::copyTree($source, $workspace, ['build', 'DerivedData']);

        $sdk = Fs::join($workspace, 'PamNativeSDK/ios');
        self::createDirAll($sdk, 'cannot create ' . Fs::display($sdk) . ': ');
        AndroidHost::copyTree(Fs::join($nativeHome, 'ios'), $sdk, ['.build', '.swiftpm']);

        $bridge = Fs::join($workspace, 'Bridge');
        self::createDirAll(Fs::join($bridge, 'include'), 'cannot create iOS bridge directory: ');
        self::copy(Fs::join($nativeHome, 'ios/Sources/PamNative/Bridge/pam_native_ios_bridge.cpp'), Fs::join($bridge, 'pam_native_ios_bridge.cpp'), 'cannot stage iOS bridge: ');
        self::copy(Fs::join($nativeHome, 'ios/include/pam_native_ios_bridge.h'), Fs::join($bridge, 'include/pam_native_ios_bridge.h'), 'cannot stage iOS bridge header: ');
        // The native tree encoder is shared with Android; the iOS bridge
        // compiles it into the same translation unit.
        foreach (['pam_tree_encoder.cpp', 'pam_tree_encoder.h'] as $file) {
            self::copy(Fs::join(Fs::join($nativeHome, 'android/app/src/main/cpp'), $file), Fs::join($bridge, $file), 'cannot stage iOS native tree encoder: ');
        }

        $runtimeDestination = Fs::join($workspace, 'Runtime');
        self::createDirAll($runtimeDestination, 'cannot create iOS runtime directory: ');
        foreach (['PamPhp.xcframework' => $runtimeRoot, 'PamNativeEngine.xcframework' => $engineRoot] as $framework => $root) {
            $destination = Fs::join($runtimeDestination, $framework);
            self::removeIfExists($destination);
            AndroidHost::copyTree(Fs::join($root, $framework), $destination, []);
        }

        PluginPlans::writeIosPackage($project, Fs::join($workspace, 'PamNativeSDK'));
        $generatedPlugins = Fs::join($project->root, '.pam-native/ios/PamNativePlugins');
        $hostPlugins = Fs::join($workspace, 'PamNativePlugins');
        self::removeIfExists($hostPlugins);
        AndroidHost::copyTree($generatedPlugins, $hostPlugins, ['.build', '.swiftpm']);
        Bundle::stageAt($project, Fs::join($runtimeDestination, 'PamBundle'), true);

        $hasAppEntitlements = self::mergeAppMetadata($project, $workspace, $info);
        self::writePermissionConditions(Fs::join($sdk, 'Package.swift'), self::permissionConditions($info, $project->plugins));
        self::integrateExtensions($project, $workspace);
        $appIcon = self::syncIcon($project->manifest['ios']['icon'], $project->root, Fs::join($workspace, 'App/PamLaunch.xcassets'))
            ? 'ASSETCATALOG_COMPILER_APPICON_NAME = AppIcon; '
            : '';

        $team = getenv('PAM_IOS_DEVELOPMENT_TEAM');
        $team = is_string($team) && preg_match('//u', $team) === 1 ? $team : '';
        $codeSignEntitlements = $hasAppEntitlements ? 'CODE_SIGN_ENTITLEMENTS = App/PamNativeApp.entitlements; ' : '';
        if ($os === 'tvos') {
            self::adaptForTvos($workspace);
        }
        $manifest = $project->manifest;
        $applicationId = self::applicationId($manifest);
        $pbxPath = Fs::join($workspace, 'PamNativeApp.xcodeproj/project.pbxproj');
        self::replacePlaceholders($pbxPath, [
            ['__PAM_APPLICATION_ID__', $applicationId],
            ['__PAM_APPLICATION_NAME__', self::productName($manifest['name'], $applicationId)],
            ['__PAM_VERSION_CODE__', (string) $manifest['version_code']],
            ['__PAM_VERSION_NAME__', $manifest['version_name']],
            ['__PAM_IOS_MINIMUM__', $manifest['ios']['minimum_version']],
            ['__PAM_DEVELOPMENT_TEAM__', $team],
            ['__PAM_CODE_SIGN_ENTITLEMENTS__', $codeSignEntitlements],
            ['__PAM_APP_ICON__', $appIcon],
        ]);
        $pbx = self::readString($pbxPath);
        $patched = self::applyProjectRegions($pbx, $manifest['ios']);
        if ($patched !== $pbx) {
            Fs::writeAtomic($pbxPath, $patched);
        }
        $scheme = self::diagnosticsScheme($applicationId);
        self::replacePlaceholders(Fs::join($workspace, 'App/PamAppDelegate.swift'), [
            ['__PAM_ENTRY_BASENAME__', 'index'],
            ['__PAM_ENTRY_EXTENSION__', 'php'],
            ['__PAM_DIAGNOSTICS_SCHEME__', $scheme],
        ]);
        self::replacePlaceholders(Fs::join($workspace, 'App/Info.plist'), [['__PAM_DIAGNOSTICS_SCHEME__', $scheme]]);

        return $workspace;
    }

    /** `ios_diagnostics_scheme`: `pam-native-` and 12 hex digits of sha256(id). */
    public static function diagnosticsScheme(string $applicationId): string
    {
        return 'pam-native-' . substr(hash('sha256', $applicationId), 0, 12);
    }

    /** `apple_php_ready`: the PHP half of an Apple runtime slot. */
    public static function phpReady(string $root): bool
    {
        return is_file(Fs::join($root, 'PamPhp.xcframework/Info.plist')) && is_file(Fs::join($root, 'runtime.json'));
    }

    private static function cacheRoot(): string
    {
        return Inspect::appleEngineCacheRoot() ?? throw new Failure('HOME is not set; set PAM_NATIVE_ENGINE_CACHE');
    }

    /** `resolve_ios_php_runtime`: the cached, verified runtime, downloaded on first use. */
    private static function resolveIosPhpRuntime(Runtime $runtime): string
    {
        $cache = Fs::join(Fs::join(self::cacheRoot(), 'ios-runtime'), $runtime->id);
        if (self::phpReady($cache)) {
            return $cache;
        }
        [$url, $pinned] = Inspect::iosRuntimeSource(Runtime::pamHome(), $runtime->id);
        self::downloadIosPhpRuntime($url, $pinned, $runtime->id, $cache);
        echo 'Using the prebuilt iOS PHP runtime ' . $runtime->id . ' (' . Fs::display($cache) . ")\n";

        return $cache;
    }

    /** `<parent>/.download-<pid>-<nanos>`, created. */
    private static function downloadDirectory(string $destination): string
    {
        $parent = dirname($destination);
        self::createDirAll($parent, 'cannot create ' . Fs::display($parent) . ': ');
        $nanos = (string) (int) (microtime(true) * 1e6) . sprintf('%03d', hrtime(true) % 1000);
        $temporary = Fs::join($parent, '.download-' . getmypid() . '-' . $nanos);
        error_clear_last();
        if (!@mkdir($temporary, 0777)) {
            throw new Failure('cannot create ' . Fs::display($temporary) . ': ' . Fs::lastError($temporary));
        }

        return $temporary;
    }

    private static function downloadIosPhpRuntime(string $url, ?string $pinned, string $runtimeId, string $destination): void
    {
        $temporary = self::downloadDirectory($destination);
        try {
            $slash = strrpos($url, '/');
            $asset = $slash === false ? $url : substr($url, $slash + 1);
            $archive = Fs::join($temporary, $asset);
            RuntimeInstall::download($url, $archive, self::MAX_IOS_RUNTIME_ARCHIVE_BYTES);
            $actual = self::boundedSha256($archive, self::MAX_IOS_RUNTIME_ARCHIVE_BYTES, 'iOS runtime archive');
            if ($pinned !== null) {
                $expected = $pinned;
            } else {
                $checksum = Fs::join($temporary, $asset . '.sha256');
                RuntimeInstall::download($url . '.sha256', $checksum, self::MAX_CHECKSUM_BYTES);
                $text = Fs::readToString($checksum, $error);
                if ($text === null) {
                    throw new Failure('cannot read ' . Fs::display($checksum) . ': ' . $error);
                }
                $expected = strtolower(Engine::whitespaceSplit($text)[0] ?? '');
            }
            if (strlen($expected) !== 64 || strcasecmp($actual, $expected) !== 0) {
                throw new Failure('iOS runtime checksum mismatch for ' . $asset . ': expected ' . $expected . ', got ' . $actual);
            }
            $listing = Process::output('tar', ['-tzf', $archive]);
            if (is_string($listing)) {
                throw new Failure('cannot inspect the iOS runtime archive: ' . $listing);
            }
            if ($listing['status'] !== 0) {
                throw new Failure('cannot inspect the iOS runtime archive: ' . Rust::exitStatus($listing['status']));
            }
            foreach (Engine::lines(Rust::lossy($listing['stdout'])) as $line) {
                $trimmed = $line;
                while (str_starts_with($trimmed, './')) {
                    $trimmed = substr($trimmed, 2);
                }
                $safe = (Fs::startsWith($trimmed, 'PamPhp.xcframework') || Fs::same($trimmed, 'runtime.json')) && self::normalOnly($trimmed);
                if (!$safe && $trimmed !== '') {
                    throw new Failure('unsafe iOS runtime archive path: ' . $line);
                }
            }
            $unpacked = Fs::join($temporary, 'unpacked');
            error_clear_last();
            if (!@mkdir($unpacked, 0777)) {
                throw new Failure('cannot create ' . Fs::display($unpacked) . ': ' . Fs::lastError($unpacked));
            }
            $status = Process::status('tar', ['-xzf', $archive, '-C', $unpacked]);
            if (is_string($status)) {
                throw new Failure('cannot unpack the iOS runtime: ' . $status);
            }
            if ($status !== 0) {
                throw new Failure('cannot unpack the iOS runtime: ' . Rust::exitStatus($status));
            }
            $text = Fs::readToString(Fs::join($unpacked, 'runtime.json'), $error);
            if ($text === null) {
                throw new Failure('the iOS runtime has no runtime.json: ' . $error);
            }
            try {
                $manifest = Deserializer::fromStr($text, Type::value());
            } catch (JsonError $error) {
                throw new Failure('invalid iOS runtime.json: ' . $error->getMessage());
            }
            if (!$manifest instanceof JsonObject || $manifest->get('runtimeId') !== $runtimeId) {
                throw new Failure('the iOS runtime archive is not ' . $runtimeId);
            }
            if (!self::phpReady($unpacked)) {
                throw new Failure('the iOS runtime archive has no PamPhp.xcframework');
            }
            self::replaceWith($unpacked, $destination, 'cannot store the iOS runtime in ');
        } finally {
            Fs::removeDirAll($temporary);
        }
    }

    /** `bounded_file_sha256`. */
    private static function boundedSha256(string $path, int $maximumBytes, string $label): string
    {
        clearstatcache();
        if (!file_exists($path) && !is_link($path)) {
            throw new Failure('cannot inspect ' . $label . ' ' . Fs::display($path) . ': ' . Fs::errorText($path));
        }
        if (is_link($path) || !is_file($path) || filesize($path) > $maximumBytes) {
            throw new Failure($label . ' must be a regular file no larger than ' . $maximumBytes . ' bytes');
        }
        $digest = hash_file('sha256', $path);
        if ($digest === false) {
            throw new Failure('cannot read ' . Fs::display($path) . ': ' . Fs::errorText($path));
        }

        return $digest;
    }

    /** Removes `$destination` when present, then renames `$source` onto it. */
    private static function replaceWith(string $source, string $destination, string $message): void
    {
        clearstatcache();
        if (file_exists($destination)) {
            $error = Fs::removeDirAll($destination);
            if ($error !== null) {
                throw new Failure('cannot replace ' . Fs::display($destination) . ': ' . $error);
            }
        }
        error_clear_last();
        if (!@rename($source, $destination)) {
            throw new Failure($message . Fs::display($destination) . ': ' . Fs::lastError($destination));
        }
    }

    private static function normalOnly(string $path): bool
    {
        foreach (Fs::components($path) as [$kind]) {
            if ($kind !== 'normal') {
                return false;
            }
        }

        return true;
    }

    /**
     * `resolve_apple_engine`: the runtime slot when its engine matches these
     * sources, else (iOS) the cache keyed by version, protocol and engine
     * fingerprint, filled once from the release asset.
     */
    private static function resolveEngine(string $runtimeRoot, string $nativeHome, string $os): string
    {
        $local = self::engineMismatch($runtimeRoot, $nativeHome);
        if ($local === null) {
            return $runtimeRoot;
        }
        if ($os !== 'ios') {
            throw new Failure($local);
        }
        $version = Protocol::SDK_VERSION;
        $protocol = Engine::protocolFingerprint($nativeHome);
        $engine = Engine::sourceFingerprint($nativeHome);
        if ($protocol === null || $engine === null) {
            throw new Failure($local);
        }
        $key = $version . '-' . $protocol . '-' . $engine;
        $cache = Fs::join(Fs::join(self::cacheRoot(), 'ios'), $key);
        if (self::engineMismatch($cache, $nativeHome) === null) {
            return $cache;
        }
        $base = getenv('PAM_NATIVE_RELEASE_BASE_URL');
        if (!is_string($base) || preg_match('//u', $base) !== 1) {
            $base = 'https://github.com/push-in/pam-native/releases/download/v' . $version;
        }
        $asset = 'pam-native-ios-engine-' . $key . '.zip';
        $httpStatus = 0;
        try {
            self::downloadEngine(rtrim($base, '/'), $asset, $cache, $httpStatus);
            $mismatch = self::engineMismatch($cache, $nativeHome);
            if ($mismatch !== null) {
                throw new Failure($mismatch);
            }
        } catch (Failure $download) {
            if ($httpStatus === 404) {
                throw new Failure(self::unpublishedEngine($version, rtrim($base, '/') . '/' . $asset));
            }
            throw new Failure('no prebuilt iOS engine for pam-native ' . $version . ' could be used (' . $download->getMessage() . '); ' . $local);
        }
        echo 'Using the prebuilt iOS engine ' . $key . ' (' . Fs::display($cache) . ")\n";

        return $cache;
    }

    /**
     * The release asset of this version's engine does not exist: the version
     * reached Composer before its GitHub release was published (a tag pushed
     * by hand; release.yml only creates the tag with the release, #759).
     */
    private static function unpublishedEngine(string $version, string $url): string
    {
        $release = 'https://github.com/push-in/pam-native/releases/tag/v' . $version;

        return 'the prebuilt iOS engine of pam-native ' . $version . ' is not published yet (' . $url . ' answered 404). '
            . 'Its GitHub release (' . $release . ') provides it once published; until then, stay on the previous release: '
            . 'pam composer require "pushinbr/pam-native:<' . $version . '"';
    }

    private static function downloadEngine(string $base, string $asset, string $destination, int &$httpStatus = 0): void
    {
        $temporary = self::downloadDirectory($destination);
        try {
            $archive = Fs::join($temporary, $asset);
            $checksum = Fs::join($temporary, $asset . '.sha256');
            RuntimeInstall::download($base . '/' . $asset, $archive, self::MAX_APPLE_ENGINE_ARCHIVE_BYTES, $httpStatus);
            RuntimeInstall::download($base . '/' . $asset . '.sha256', $checksum, self::MAX_CHECKSUM_BYTES);
            RuntimeInstall::verifyChecksum($archive, $checksum, $asset);
            $listing = Process::output('unzip', ['-Z1', $archive]);
            if (is_string($listing)) {
                throw new Failure('cannot inspect the iOS engine archive: ' . $listing);
            }
            if ($listing['status'] !== 0) {
                throw new Failure('cannot inspect the iOS engine archive: ' . Rust::exitStatus($listing['status']));
            }
            foreach (Engine::lines(Rust::lossy($listing['stdout'])) as $line) {
                if (!Fs::startsWith($line, 'PamNativeEngine.xcframework') || !self::normalOnly($line)) {
                    throw new Failure('unsafe iOS engine archive path: ' . $line);
                }
            }
            $unpacked = Fs::join($temporary, 'unpacked');
            $status = Process::status('unzip', ['-q', $archive, '-d', $unpacked]);
            if (is_string($status)) {
                throw new Failure('cannot unpack the iOS engine: ' . $status);
            }
            if ($status !== 0) {
                throw new Failure('cannot unpack the iOS engine: ' . Rust::exitStatus($status));
            }
            self::replaceWith($unpacked, $destination, 'cannot store the iOS engine in ');
        } finally {
            Fs::removeDirAll($temporary);
        }
    }

    /** `ios_engine_matches`: null when the engine was built from these sources. */
    public static function engineMismatch(string $iosRoot, string $nativeHome): ?string
    {
        $markerPath = Fs::join($iosRoot, 'PamNativeEngine.xcframework/pam-native-engine-version');
        $marker = Fs::readToString($markerPath) ?? '';
        $empty = Tools::trim($marker) === '';
        if (Engine::markerMatches($marker, $nativeHome, true) && !$empty) {
            return null;
        }
        $protocol = Engine::protocolFingerprint($nativeHome) ?? 'unknown';

        return 'the iOS Pam Native engine at ' . Fs::display(Fs::join($iosRoot, 'PamNativeEngine.xcframework'))
            . ' was not built from these sources (expected SDK ' . Protocol::SDK_VERSION . ' with protocol ' . $protocol
            . ' and engine sources ' . (Engine::sourceFingerprint($nativeHome) ?? 'unknown') . ', found '
            . ($empty ? 'no marker' : implode(' ', Engine::whitespaceSplit($marker))) . '); rebuild PamNativeEngine.xcframework from '
            . Fs::display($nativeHome) . ' with scripts/build-ios-engine.sh (Xcode clang; it writes this marker) or record a matching build with: printf \''
            . str_replace("\n", '\\n', Engine::markerFor($nativeHome, Protocol::SDK_VERSION, $protocol)) . '\' > ' . Fs::display($markerPath);
    }

    /**
     * `adapt_host_for_tvos`: tvOS SDK and device family, the tvOS runtime
     * slices on the header paths, and no iPhone-only Info.plist keys.
     */
    private static function adaptForTvos(string $workspace): void
    {
        $path = Fs::join($workspace, 'PamNativeApp.xcodeproj/project.pbxproj');
        $pbx = self::readString($path);
        $pbx = str_replace('SDKROOT = iphoneos;', 'SDKROOT = appletvos;', $pbx);
        $pbx = str_replace('IPHONEOS_DEPLOYMENT_TARGET = __PAM_IOS_MINIMUM__;', 'TVOS_DEPLOYMENT_TARGET = ' . self::TVOS_MINIMUM . ';', $pbx);
        $pbx = str_replace('TARGETED_DEVICE_FAMILY = "1,2";', 'TARGETED_DEVICE_FAMILY = 3;', $pbx);
        $pbx = str_replace('[sdk=iphoneos*]', '[sdk=appletvos*]', $pbx);
        $pbx = str_replace('[sdk=iphonesimulator*]', '[sdk=appletvsimulator*]', $pbx);
        foreach (['PamPhp.xcframework', 'PamNativeEngine.xcframework'] as $framework) {
            [$device, $simulator] = self::tvosSlices(Fs::join(Fs::join($workspace, 'Runtime'), $framework));
            $pbx = str_replace($framework . '/ios-arm64/', $framework . '/' . $device . '/', $pbx);
            $pbx = str_replace($framework . '/ios-arm64_x86_64-simulator/', $framework . '/' . $simulator . '/', $pbx);
        }
        Fs::writeAtomic($path, $pbx);

        $infoPath = Fs::join($workspace, 'App/Info.plist');
        $info = ApplePlist::read($infoPath);
        if ($info instanceof JsonObject) {
            $removed = ['LSRequiresIPhoneOS', 'UIRequiredDeviceCapabilities', 'UISupportedInterfaceOrientations', 'UISupportedInterfaceOrientations~ipad',
                'UIRequiresFullScreen', 'UIRequiresFullScreenIgnoredStartingWithVersion', 'UIViewControllerBasedStatusBarAppearance', 'UILaunchScreen'];
            $info->pairs = array_values(array_filter($info->pairs, static fn (array $pair): bool => !in_array($pair[0], $removed, true)));
        }
        ApplePlist::write($infoPath, $info);
    }

    /** @return array{0: string, 1: string} device and simulator slice directories */
    private static function tvosSlices(string $framework): array
    {
        $names = Fs::readDir($framework, $error);
        if ($names === null) {
            throw new Failure('cannot read ' . Fs::display($framework) . ': ' . $error);
        }
        $device = null;
        $simulator = null;
        foreach ($names as $name) {
            $name = Rust::lossy($name);
            if (!str_starts_with($name, 'tvos-') || !is_dir(Fs::join($framework, $name))) {
                continue;
            }
            if (str_ends_with($name, '-simulator')) {
                $simulator = $name;
            } else {
                $device = $name;
            }
        }
        $simulator ??= $device ?? throw new Failure(Fs::display($framework) . ' has no tvOS slice');

        return [$device ?? $simulator, $simulator];
    }

    /** `merge_ios_app_metadata`: whether the app has entitlements. */
    /** @param-out JsonObject $info the merged App/Info.plist */
    private static function mergeAppMetadata(Project $project, string $workspace, mixed &$info = null): bool
    {
        $manifest = $project->manifest;
        $applicationId = self::applicationId($manifest);
        $infoPath = Fs::join($workspace, 'App/Info.plist');
        $info = ApplePlist::read($infoPath);
        $entitlements = new JsonObject();
        $hasEntitlements = false;
        $notDictionary = Fs::display($infoPath) . ' must contain a top-level dictionary';
        $appDescriptions = array_map(static fn (array $pair): string => $pair[0], $manifest['ios']['usage_descriptions']);

        foreach ($project->plugins as $plugin) {
            $ios = $plugin->manifest['ios'];
            if ($ios['info_plist'] !== null) {
                $path = PluginPlans::canonicalPath($plugin, $ios['info_plist']);
                $value = ApplePlist::replaceApplicationId(ApplePlist::read($path), $applicationId);
                ApplePlist::merge($info, $value, 'plugin ' . $plugin->package . ' Info.plist');
            }
            // Options the app enabled in plugins.<configKey> (ADR 0022); an
            // option's entitlements reach only those apps (ADR 0034).
            foreach ($plugin->enabledOptions($manifest) as $option) {
                $fragments = $plugin->option($option);
                if ($fragments['info_plist'] !== null) {
                    $value = ApplePlist::replaceApplicationId(ApplePlist::read(PluginPlans::canonicalPath($plugin, $fragments['info_plist'])), $applicationId);
                    ApplePlist::merge($info, $value, 'plugin ' . $plugin->package . ' option ' . $option . ' Info.plist');
                }
                if ($fragments['entitlements'] !== null) {
                    $value = ApplePlist::replaceApplicationId(ApplePlist::read(PluginPlans::canonicalPath($plugin, $fragments['entitlements'])), $applicationId);
                    ApplePlist::merge($entitlements, $value, 'plugin ' . $plugin->package . ' option ' . $option . ' entitlements');
                    $hasEntitlements = true;
                }
            }
            // Option fields the plugin reads from Info.plist (plugins.<configKey>.<field>).
            foreach ($plugin->fieldValues($manifest) as $field) {
                if ($field['plist_key'] === null) {
                    continue;
                }
                if (!$info instanceof JsonObject) {
                    throw new Failure($notDictionary);
                }
                if ($info->has($field['plist_key']) && !ApplePlist::equals($info->get($field['plist_key']), $field['value'])) {
                    throw new Failure('plugin ' . $plugin->package . ' option field ' . $field['name'] . ' conflicts with the existing iOS value for ' . $field['plist_key']);
                }
                $info->set($field['plist_key'], $field['value']);
            }
            foreach ($ios['usage_descriptions'] as [$key, $value]) {
                // The app owns the wording of any privacy string it declares;
                // plugin defaults only fill keys the app left out.
                if (in_array($key, $appDescriptions, true)) {
                    continue;
                }
                if (!$info instanceof JsonObject) {
                    throw new Failure($notDictionary);
                }
                if ($info->has($key)) {
                    if (!ApplePlist::equals($info->get($key), $value)) {
                        throw new Failure('plugin ' . $plugin->package . ' conflicts with the existing iOS value for ' . $key);
                    }
                } else {
                    $info->set($key, $value);
                }
            }
            if ($ios['entitlements'] !== null) {
                $path = PluginPlans::canonicalPath($plugin, $ios['entitlements']);
                $value = ApplePlist::replaceApplicationId(ApplePlist::read($path), $applicationId);
                ApplePlist::merge($entitlements, $value, 'plugin ' . $plugin->package . ' entitlements');
                $hasEntitlements = true;
            }
        }

        $hasEntitlements = self::mergeLinks($manifest['ios'], $info, $entitlements) || $hasEntitlements;
        self::mergeOpenSchemes($manifest['linking'], $info);
        self::mergeAppInfo($manifest['ios'], $info);
        self::object($info, 'App/Info.plist must contain a top-level dictionary');
        $info->set('CFBundleDisplayName', $manifest['name']);
        $info->set('CFBundleName', $manifest['name']);
        $firebase = self::firebaseConfig($project->root);
        // Firebase Messaging (a plugin asked for it, ADR 0034) needs
        // `aps-environment`. Without it the entitlement comes only from a
        // plugin that declares it (raw APNs tokens), and a Firebase config
        // used for Analytics alone adds no push capability.
        $hasEntitlements = self::applyPushEntitlement($entitlements, $firebase !== null && $project->firebaseMessaging('ios')) || $hasEntitlements;
        if ($firebase !== null) {
            self::warnFirebaseBundle($firebase, $applicationId);
            // PamAppDelegate owns notifications; Firebase gets the APNs token
            // through PamFirebaseMessaging instead of swizzling the delegate.
            $info->set('FirebaseAppDelegateProxyEnabled', false);
        }
        self::mergeAppearance($project, $info, $notDictionary);
        self::writeLaunchAssets($project, $workspace, $info, $notDictionary);
        $info->set('PamDevErrorOverlay', match ($manifest['dev_error_overlay']) {
            'off' => 0,
            'debug' => 1,
            default => 2,
        });
        ApplePlist::write($infoPath, $info);
        if ($hasEntitlements) {
            ApplePlist::write(Fs::join($workspace, 'App/PamNativeApp.entitlements'), $entitlements);
        }

        return $hasEntitlements;
    }

    /**
     * The `PAM_PERMISSION_*` Swift conditions of the PamNative target for an
     * app: a device permission's code (and the protected API it references)
     * builds only when the merged Info.plist declares its usage description,
     * or for Photos when a plugin links the framework. App Store review
     * rejects a binary that references a protected API without the usage
     * description (ITMS-90683, board #738).
     *
     * @param list<Plugin> $plugins
     * @return list<string>
     */
    public static function permissionConditions(JsonObject $info, array $plugins): array
    {
        $frameworks = [];
        foreach ($plugins as $plugin) {
            foreach ($plugin->manifest['ios']['frameworks'] as $framework) {
                $frameworks[$framework] = true;
            }
        }
        $conditions = [];
        foreach (self::PERMISSION_CONDITIONS as $condition => [$usageKey, $framework]) {
            if ($info->has($usageKey) || ($framework !== null && isset($frameworks[$framework]))) {
                $conditions[] = $condition;
            }
        }

        return $conditions;
    }

    /**
     * Replaces the `pamPermissionConditions` list of the staged PamNative
     * `Package.swift` (every condition on in the package itself).
     *
     * @param list<string> $conditions
     */
    public static function writePermissionConditions(string $packageSwift, array $conditions): void
    {
        $source = self::readString($packageSwift);
        $line = 'let pamPermissionConditions: [String] = [' . implode(', ', array_map(static fn (string $condition): string => '"' . $condition . '"', $conditions)) . ']';
        $count = 0;
        $updated = preg_replace(self::PERMISSION_CONDITIONS_LINE, $line, $source, -1, $count);
        if (!is_string($updated) || $count !== 1) {
            throw new Failure(Fs::display($packageSwift) . ' must declare `pamPermissionConditions` once on one line; reinstall pushinbr/pam-native');
        }
        Fs::writeAtomic($packageSwift, $updated);
    }

    /** @phpstan-assert JsonObject $value */
    private static function object(mixed $value, string $message): void
    {
        if (!$value instanceof JsonObject) {
            throw new Failure($message);
        }
    }

    /** `merge_ios_links`: URL schemes into Info.plist, associated domains into the entitlements. */
    public static function mergeLinks(array $ios, mixed &$info, mixed &$entitlements): bool
    {
        Project::validateIosLinks($ios);
        if ($ios['url_schemes'] !== []) {
            ApplePlist::merge($info, ApplePlist::object(['CFBundleURLTypes' => [ApplePlist::object([
                'CFBundleTypeRole' => 'Editor',
                'CFBundleURLName' => 'PAM application links',
                'CFBundleURLSchemes' => $ios['url_schemes'],
            ])]]), 'ios.urlSchemes');
        }
        if ($ios['associated_domains'] !== []) {
            ApplePlist::merge($entitlements, ApplePlist::object(['com.apple.developer.associated-domains' => $ios['associated_domains']]), 'ios.associatedDomains');
        }

        return $ios['associated_domains'] !== [];
    }

    /** `merge_ios_open_schemes`: `LSApplicationQueriesSchemes` and `PamOpenURLSchemes`. */
    public static function mergeOpenSchemes(array $linking, mixed &$info): void
    {
        Project::validateLinking($linking);
        self::object($info, 'App/Info.plist must contain a top-level dictionary');
        $info->set('PamOpenURLSchemes', $linking['open_schemes']);
        if ($linking['open_schemes'] !== []) {
            ApplePlist::merge($info, ApplePlist::object(['LSApplicationQueriesSchemes' => $linking['open_schemes']]), 'linking.openSchemes');
        }
    }

    /** `merge_ios_app_info`: privacy strings, orientations, region and localizations. */
    public static function mergeAppInfo(array $ios, mixed &$info): void
    {
        self::object($info, 'App/Info.plist must contain a top-level dictionary');
        foreach ($ios['usage_descriptions'] as [$key, $value]) {
            $info->set($key, $value);
        }
        if ($ios['orientations'] !== []) {
            $values = array_map(static fn (string $orientation): string => match ($orientation) {
                'portrait' => 'UIInterfaceOrientationPortrait',
                'portraitUpsideDown' => 'UIInterfaceOrientationPortraitUpsideDown',
                'landscapeLeft' => 'UIInterfaceOrientationLandscapeLeft',
                default => 'UIInterfaceOrientationLandscapeRight',
            }, $ios['orientations']);
            $info->set('UISupportedInterfaceOrientations', $values);
            $info->set('UISupportedInterfaceOrientations~ipad', $values);
            // App Store validation rejects an iPad app that supports fewer
            // than all four orientations unless it opts out of multitasking.
            // iPadOS 26 deprecates that opt-out: in a resizable window it only
            // scales the app. From the version below the system ignores the
            // key (TN3192) and the host locks the scene's orientation instead
            // (PamHostViewController.prefersInterfaceOrientationLocked);
            // earlier versions keep the full-screen behavior.
            if (count($ios['orientations']) < 4) {
                $info->set('UIRequiresFullScreen', true);
                $info->set('UIRequiresFullScreenIgnoredStartingWithVersion', self::FULL_SCREEN_IGNORED_FROM);
            }
        }
        if ($ios['development_region'] !== null) {
            $info->set('CFBundleDevelopmentRegion', $ios['development_region']);
        }
        $localizations = self::effectiveLocalizations($ios);
        if ($localizations !== []) {
            $info->set('CFBundleLocalizations', $localizations);
        }
    }

    /** `IosOptions::effective_localizations`. @return list<string> */
    public static function effectiveLocalizations(array $ios): array
    {
        $values = [];
        foreach ([...($ios['development_region'] === null ? [] : [$ios['development_region']]), ...$ios['localizations']] as $value) {
            foreach ($values as $existing) {
                if (self::asciiCaseEqual($existing, $value)) {
                    continue 2;
                }
            }
            $values[] = $value;
        }

        return $values;
    }

    /** `str::eq_ignore_ascii_case`. */
    private static function asciiCaseEqual(string $left, string $right): bool
    {
        return strlen($left) === strlen($right) && strtolower($left) === strtolower($right);
    }

    /** `apply_ios_project_regions`: the template's `en` region and known regions. */
    public static function applyProjectRegions(string $pbx, array $ios): string
    {
        $region = $ios['development_region'];
        if ($region === null) {
            if ($ios['localizations'] === []) {
                return $pbx;
            }
            return self::replaceKnownRegions($pbx, ['en', ...$ios['localizations']]);
        }
        $development = 'developmentRegion = en;';
        $position = strpos($pbx, $development);
        if ($position === false) {
            throw new Failure('the iOS project template has no developmentRegion');
        }
        $pbx = substr_replace($pbx, 'developmentRegion = "' . $region . '";', $position, strlen($development));

        return self::replaceKnownRegions($pbx, self::effectiveLocalizations($ios));
    }

    /** @param list<string> $regions */
    private static function replaceKnownRegions(string $pbx, array $regions): string
    {
        $known = 'knownRegions = (en, Base);';
        $position = strpos($pbx, $known);
        if ($position === false) {
            throw new Failure('the iOS project template has no knownRegions');
        }
        $values = [];
        foreach ([...$regions, 'Base'] as $region) {
            foreach ($values as $existing) {
                if (self::asciiCaseEqual($existing, $region)) {
                    continue 2;
                }
            }
            $values[] = $region;
        }
        $list = implode(', ', array_map(static fn (string $region): string => '"' . $region . '"', $values));

        return substr_replace($pbx, 'knownRegions = (' . $list . ');', $position, strlen($known));
    }

    /** `ios_firebase_config`: `.pam/GoogleService-Info.plist`, then the project root. */
    private static function firebaseConfig(string $root): ?string
    {
        foreach (['.pam/GoogleService-Info.plist', 'GoogleService-Info.plist'] as $candidate) {
            if (is_file(Fs::join($root, $candidate))) {
                return Fs::join($root, $candidate);
            }
        }

        return null;
    }

    /** `apply_ios_push_entitlement`: `aps-environment` follows the build configuration. */
    public static function applyPushEntitlement(mixed $entitlements, bool $firebase): bool
    {
        if (!$entitlements instanceof JsonObject || (!$firebase && !$entitlements->has('aps-environment'))) {
            return false;
        }
        $entitlements->set('aps-environment', self::APS_ENVIRONMENT);

        return true;
    }

    /** FCM only reaches the app registered for the plist's bundle identifier. */
    private static function warnFirebaseBundle(string $config, string $applicationId): void
    {
        try {
            $value = ApplePlist::read($config);
        } catch (Failure) {
            return;
        }
        $bundle = $value instanceof JsonObject ? $value->get('BUNDLE_ID') : null;
        if (is_string($bundle) && $bundle !== $applicationId) {
            fwrite(STDERR, 'warning: ' . Fs::display($config) . ' is for ' . $bundle . ', but applicationId is ' . $applicationId
                . '; Firebase (FCM pushes, Analytics) will not match this app until Firebase has an iOS app for ' . $applicationId . "\n");
        }
    }

    /** `merge_ios_appearance`. */
    private static function mergeAppearance(Project $project, JsonObject $info, string $notDictionary): void
    {
        $appearance = $project->manifest['appearance'];
        $info->set('PamAppearanceDefaultMode', match ($appearance['default_mode']) {
            'system' => 1,
            'light' => 2,
            default => 3,
        });
        $info->set('PamFirstFrameWaitsForPHP', $appearance['first_frame'] === 'php');
        $info->set('PamAppearanceLightBackground', sprintf('#%06X', Appearance::palette($appearance['light'], 'light')['background']));
        $info->set('PamAppearanceDarkBackground', sprintf('#%06X', Appearance::palette($appearance['dark'], 'dark')['background']));
    }

    /** `write_ios_launch_assets`: launch screen colour, logo and `UILaunchScreen`. */
    private static function writeLaunchAssets(Project $project, string $workspace, JsonObject $info, string $notDictionary): void
    {
        $appearance = $project->manifest['appearance'];
        $catalog = Fs::join($workspace, 'App/PamLaunch.xcassets');
        $colorSet = Fs::join($catalog, 'PamSplashBackground.colorset');
        self::createDirAll($colorSet, 'Cannot create ' . Fs::display($colorSet) . ': ');
        Fs::writeAtomic(Fs::join($catalog, 'Contents.json'), "{\n" . self::CATALOG_INFO);
        Fs::writeAtomic(Fs::join($colorSet, 'Contents.json'), self::colorSet(
            Appearance::palette($appearance['light'], 'light')['splash_background'],
            Appearance::palette($appearance['dark'], 'dark')['splash_background'],
        ));
        $imageSet = Fs::join($catalog, 'PamSplashLogo.imageset');
        clearstatcache();
        if (file_exists($imageSet)) {
            $error = Fs::removeDirAll($imageSet);
            if ($error !== null) {
                throw new Failure('Cannot remove ' . Fs::display($imageSet) . ': ' . $error);
            }
        }
        $splash = $appearance['splash'];
        $launch = new JsonObject();
        $launch->set('UIColorName', 'PamSplashBackground');
        $pngLogo = $splash['logo'] !== null && Appearance::splashExtension($splash['logo']) === 'png' ? $splash['logo'] : null;
        if ($pngLogo !== null) {
            self::createDirAll($imageSet, 'Cannot create ' . Fs::display($imageSet) . ': ');
            $images = [];
            foreach ([[$pngLogo, false], [$splash['dark_logo'], true]] as [$source, $dark]) {
                if ($source === null) {
                    continue;
                }
                $bytes = Fs::read(Fs::join($project->root, $source), $error);
                if ($bytes === null) {
                    throw new Failure('Cannot read appearance.splash logo ' . $source . ': ' . $error);
                }
                $scale = self::splashScale($bytes, $splash['size']);
                $name = 'logo' . ($dark ? '-dark' : '') . '@' . $scale . 'x.png';
                Fs::writeAtomic(Fs::join($imageSet, $name), $bytes);
                $images[] = "    {\n" . ($dark ? self::DARK_APPEARANCE : '') . "      \"filename\" : \"{$name}\",\n      \"idiom\" : \"universal\",\n      \"scale\" : \"{$scale}x\"\n    }";
            }
            Fs::writeAtomic(Fs::join($imageSet, 'Contents.json'), "{\n  \"images\" : [\n" . implode(",\n", $images) . "\n  ],\n" . self::CATALOG_INFO);
            $launch->set('UIImageName', 'PamSplashLogo');
            $launch->set('UIImageRespectsSafeAreaInsets', true);
        } elseif ($splash['logo'] !== null) {
            fwrite(STDERR, "PAM Native: appearance.splash WebP logos are Android-only; the iOS launch screen shows the splash background.\n");
        }
        $info->set('UILaunchScreen', $launch);
        if ($pngLogo !== null) {
            $info->set('PamSplashLogoSize', $splash['size']);
        } else {
            $info->pairs = array_values(array_filter($info->pairs, static fn (array $pair): bool => $pair[0] !== 'PamSplashLogoSize'));
        }
    }

    /** `ios_color_set`: an asset-catalog colour set with a dark variant. */
    public static function colorSet(int $light, int $dark): string
    {
        $entry = static fn (int $rgb, bool $dark): string => "    {\n" . ($dark ? self::DARK_APPEARANCE : '')
            . "      \"color\" : {\n        \"color-space\" : \"srgb\",\n        \"components\" : {\n          \"alpha\" : \"1.000\",\n"
            . sprintf("          \"blue\" : \"0x%02X\",\n          \"green\" : \"0x%02X\",\n          \"red\" : \"0x%02X\"\n", $rgb & 0xFF, ($rgb >> 8) & 0xFF, ($rgb >> 16) & 0xFF)
            . "        }\n      },\n      \"idiom\" : \"universal\"\n    }";

        return "{\n  \"colors\" : [\n" . $entry($light, false) . ",\n" . $entry($dark, true) . "\n  ],\n" . self::CATALOG_INFO;
    }

    /** `ios_splash_scale`: the 1x–3x scale whose point width is closest to `size`. */
    public static function splashScale(string $png, int $size): int
    {
        $width = strlen($png) >= 24 && str_starts_with($png, "\x89PNG\r\n\x1a\n") ? unpack('N', substr($png, 16, 4))[1] : 0;
        if ($width === 0 || $size === 0) {
            return 3;
        }

        return max(1, min(3, (int) round($width / $size)));
    }

    /** `app_icon::sync_ios_icon`: whether `AppIcon` is configured. */
    private static function syncIcon(?string $icon, string $root, string $catalog): bool
    {
        $iconSet = Fs::join($catalog, 'AppIcon.appiconset');
        clearstatcache();
        if (file_exists($iconSet)) {
            $error = Fs::removeDirAll($iconSet);
            if ($error !== null) {
                throw new Failure('Cannot remove ' . Fs::display($iconSet) . ': ' . $error);
            }
        }
        if ($icon === null) {
            return false;
        }
        if (Appearance::splashExtension($icon) !== 'png') {
            throw new Failure('ios.icon must be a project-relative .png path, got ' . Rust::debug($icon));
        }
        $bytes = Fs::read(Fs::join($root, $icon), $error);
        if ($bytes === null) {
            throw new Failure('Cannot read ios.icon ' . $icon . ': ' . $error);
        }
        if (strlen($bytes) < 24 || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n") || substr($bytes, 12, 4) !== 'IHDR') {
            throw new Failure('ios.icon ' . $icon . ' is not a PNG file');
        }
        $width = unpack('N', substr($bytes, 16, 4))[1];
        $height = unpack('N', substr($bytes, 20, 4))[1];
        if ($width !== 1024 || $height !== 1024) {
            throw new Failure('ios.icon must be 1024x1024 pixels, ' . $icon . ' is ' . $width . 'x' . $height);
        }
        self::createDirAll($iconSet, 'Cannot create ' . Fs::display($iconSet) . ': ');
        Fs::writeAtomic(Fs::join($iconSet, 'AppIcon-1024.png'), $bytes);
        Fs::writeAtomic(Fs::join($iconSet, 'Contents.json'), "{\n  \"images\" : [\n    {\n      \"filename\" : \"AppIcon-1024.png\",\n      \"idiom\" : \"universal\",\n      \"platform\" : \"ios\",\n      \"size\" : \"1024x1024\"\n    }\n  ],\n" . self::CATALOG_INFO);

        return true;
    }

    /** `integrate_ios_extensions`: plugin app extensions as Xcode targets. */
    private static function integrateExtensions(Project $project, string $workspace): void
    {
        $extensions = [];
        foreach ($project->plugins as $plugin) {
            foreach ($plugin->iosExtensions($project->manifest) as $extension) {
                $extensions[] = [$plugin, $extension];
            }
        }
        if ($extensions === []) {
            return;
        }
        $applicationId = self::applicationId($project->manifest);
        $buildFiles = $fileReferences = $frameworkPhases = $groups = $nativeTargets = '';
        $resourcePhases = $sourcePhases = $targetProxies = $targetDependencies = $configurations = $configurationLists = '';
        $foundationEmbedFiles = $extensionKitEmbedFiles = $productReferences = $extensionGroups = $extensionTargets = $appDependencies = [];

        foreach ($extensions as [$plugin, $extension]) {
            $name = $extension['name'];
            $kind = self::EXTENSION_KINDS[$extension['kind']];
            $extensionRoot = Fs::join(Fs::join($workspace, 'Extensions'), $name);
            $sourcesRoot = Fs::join($extensionRoot, 'Sources');
            $resourcesRoot = Fs::join($extensionRoot, 'Resources');
            self::createDirAll($sourcesRoot, 'cannot create iOS extension ' . $name . ': ');
            foreach ($extension['source_dirs'] as $source) {
                self::copyExtensionSources(PluginPlans::canonicalPath($plugin, $source), $sourcesRoot);
            }
            foreach ($extension['resource_dirs'] as $resources) {
                self::createDirAll($resourcesRoot, 'cannot create iOS extension resources: ');
                AndroidHost::copyTree(PluginPlans::canonicalPath($plugin, $resources), $resourcesRoot, []);
            }

            $infoPath = Fs::join($extensionRoot, 'Info.plist');
            $info = self::extensionBasePlist($project, $extension, $kind);
            if ($extension['info_plist'] !== null) {
                $value = ApplePlist::replaceApplicationId(ApplePlist::read(PluginPlans::canonicalPath($plugin, $extension['info_plist'])), $applicationId);
                ApplePlist::merge($info, $value, 'plugin ' . $plugin->package . ' extension ' . $name . ' Info.plist');
            }
            // The application's values reach the extension too: it runs in its
            // own process, with its own Info.plist.
            foreach ($plugin->fieldValues($project->manifest) as $field) {
                if ($field['plist_key'] === null) {
                    continue;
                }
                self::object($info, 'iOS extension Info.plist must be a dictionary');
                if ($info->has($field['plist_key']) && !ApplePlist::equals($info->get($field['plist_key']), $field['value'])) {
                    throw new Failure('plugin ' . $plugin->package . ' option field ' . $field['name'] . ' conflicts with the Info.plist of extension ' . $name . ' for ' . $field['plist_key']);
                }
                $info->set($field['plist_key'], $field['value']);
            }
            if ($kind === 'share') {
                $types = $plugin->shareTypes($project->manifest);
                if ($types !== null) {
                    self::setShareActivationRule($info, $types);
                }
            }
            if (!$info instanceof JsonObject) {
                throw new Failure('iOS extension Info.plist must be a dictionary');
            }
            if ($kind === 'intents') {
                $info->pairs = array_values(array_filter($info->pairs, static fn (array $pair): bool => $pair[0] !== 'NSExtension'));
                $info->set('EXAppExtensionAttributes', ApplePlist::object(['EXExtensionPointIdentifier' => 'com.apple.appintents-extension']));
            }
            ApplePlist::write($infoPath, $info);

            $entitlementsSetting = '';
            if ($extension['entitlements'] !== null) {
                $value = ApplePlist::replaceApplicationId(ApplePlist::read(PluginPlans::canonicalPath($plugin, $extension['entitlements'])), $applicationId);
                ApplePlist::write(Fs::join($extensionRoot, 'Extension.entitlements'), $value);
                $entitlementsSetting = 'CODE_SIGN_ENTITLEMENTS = Extensions/' . $name . '/Extension.entitlements; ';
            }

            $id = static fn (string $part): string => self::pbxId('extension:' . $name . ':' . $part);
            $targetId = $id('target');
            $productId = $id('product');
            $groupId = $id('group');
            $sourcesPhaseId = $id('sources');
            $resourcesPhaseId = $id('resources');
            $frameworksPhaseId = $id('frameworks');
            $debugConfigId = $id('debug');
            $releaseConfigId = $id('release');
            $configListId = $id('config-list');
            $proxyId = $id('proxy');
            $dependencyId = $id('dependency');
            $embedId = $id('embed');

            $groupChildren = $sourceBuildIds = $resourceBuildIds = [];
            foreach (self::collectTreeFiles($extensionRoot) as $path) {
                $relative = substr($path, strlen(rtrim($extensionRoot, '/')) + 1);
                $relativeText = Rust::lossy($relative);
                if ($relativeText === 'Info.plist' || $relativeText === 'Extension.entitlements') {
                    continue;
                }
                $relativeText = str_replace('\\', '/', $relativeText);
                $referenceId = $id('file:' . $relativeText);
                $buildId = $id('build:' . $relativeText);
                $extensionName = Fs::extension($relative);
                $fileReferences .= "\t\t{$referenceId} /* {$relativeText} */ = {isa = PBXFileReference; lastKnownFileType = " . self::xcodeFileType($extensionName)
                    . '; path = ' . PluginPlans::swiftString($relativeText) . "; sourceTree = \"<group>\"; };\n";
                $groupChildren[] = "{$referenceId} /* {$relativeText} */";
                $isSource = in_array($extensionName, ['swift', 'm', 'mm', 'c', 'cc', 'cpp'], true);
                $buildFiles .= "\t\t{$buildId} /* {$relativeText} in " . ($isSource ? 'Sources' : 'Resources') . " */ = {isa = PBXBuildFile; fileRef = {$referenceId} /* {$relativeText} */; };\n";
                if ($isSource) {
                    $sourceBuildIds[] = "{$buildId} /* {$relativeText} in Sources */";
                } else {
                    $resourceBuildIds[] = "{$buildId} /* {$relativeText} in Resources */";
                }
            }

            $isExtensionKit = $kind === 'intents';
            $productName = $name . '.appex';
            $productFileType = $isExtensionKit ? 'wrapper.extensionkit-extension' : 'wrapper.app-extension';
            $productType = $isExtensionKit ? 'com.apple.product-type.extensionkit-extension' : 'com.apple.product-type.app-extension';
            $embedPhaseName = $isExtensionKit ? 'Embed ExtensionKit Extensions' : 'Embed App Extensions';
            $buildFiles .= "\t\t{$embedId} /* {$productName} in {$embedPhaseName} */ = {isa = PBXBuildFile; fileRef = {$productId} /* {$productName} */; settings = {ATTRIBUTES = (CodeSignOnCopy, RemoveHeadersOnCopy, ); }; };\n";
            $fileReferences .= "\t\t{$productId} /* {$productName} */ = {isa = PBXFileReference; explicitFileType = \"{$productFileType}\"; path = " . PluginPlans::swiftString($productName) . "; sourceTree = BUILT_PRODUCTS_DIR; };\n";
            $groups .= "\t\t{$groupId} /* {$name} */ = {isa = PBXGroup; children = (" . implode(', ', $groupChildren) . '); path = ' . PluginPlans::swiftString('Extensions/' . $name) . "; sourceTree = \"<group>\"; };\n";
            $frameworkPhases .= "\t\t{$frameworksPhaseId} = {isa = PBXFrameworksBuildPhase; buildActionMask = 2147483647; files = (); runOnlyForDeploymentPostprocessing = 0; };\n";
            $sourcePhases .= "\t\t{$sourcesPhaseId} = {isa = PBXSourcesBuildPhase; buildActionMask = 2147483647; files = (" . implode(', ', $sourceBuildIds) . "); runOnlyForDeploymentPostprocessing = 0; };\n";
            $resourcePhases .= "\t\t{$resourcesPhaseId} = {isa = PBXResourcesBuildPhase; buildActionMask = 2147483647; files = (" . implode(', ', $resourceBuildIds) . "); runOnlyForDeploymentPostprocessing = 0; };\n";
            $nativeTargets .= "\t\t{$targetId} /* {$name} */ = {isa = PBXNativeTarget; buildConfigurationList = {$configListId}; buildPhases = ({$sourcesPhaseId}, {$frameworksPhaseId}, {$resourcesPhaseId}); buildRules = (); dependencies = (); name = {$name}; productName = {$name}; productReference = {$productId} /* {$productName} */; productType = \"{$productType}\"; };\n";
            $targetProxies .= "\t\t{$proxyId} = {isa = PBXContainerItemProxy; containerPortal = 500000000000000000000002 /* Project object */; proxyType = 1; remoteGlobalIDString = {$targetId}; remoteInfo = {$name}; };\n";
            $targetDependencies .= "\t\t{$dependencyId} = {isa = PBXTargetDependency; target = {$targetId} /* {$name} */; targetProxy = {$proxyId}; };\n";
            $settings = "APPLICATION_EXTENSION_API_ONLY = YES; {$entitlementsSetting}CODE_SIGN_STYLE = Automatic; CURRENT_PROJECT_VERSION = __PAM_VERSION_CODE__; DEVELOPMENT_TEAM = \"__PAM_DEVELOPMENT_TEAM__\"; GENERATE_INFOPLIST_FILE = NO; INFOPLIST_FILE = Extensions/{$name}/Info.plist; IPHONEOS_DEPLOYMENT_TARGET = "
                . $plugin->manifest['ios']['minimum_version'] . '; MARKETING_VERSION = __PAM_VERSION_NAME__; PRODUCT_BUNDLE_IDENTIFIER = __PAM_APPLICATION_ID__.' . $extension['bundle_suffix']
                . "; PRODUCT_NAME = \"{$name}\"; SDKROOT = iphoneos; SKIP_INSTALL = YES; SWIFT_VERSION = 5.0; TARGETED_DEVICE_FAMILY = \"1,2\"; ";
            $configurations .= "\t\t{$debugConfigId} = {isa = XCBuildConfiguration; buildSettings = {{$settings}}; name = Debug; };\n\t\t{$releaseConfigId} = {isa = XCBuildConfiguration; buildSettings = {{$settings}SWIFT_COMPILATION_MODE = wholemodule; VALIDATE_PRODUCT = YES; }; name = Release; };\n";
            $configurationLists .= "\t\t{$configListId} = {isa = XCConfigurationList; buildConfigurations = ({$debugConfigId}, {$releaseConfigId}); defaultConfigurationIsVisible = 0; defaultConfigurationName = Release; };\n";
            $embedReference = "{$embedId} /* {$productName} in {$embedPhaseName} */";
            if ($isExtensionKit) {
                $extensionKitEmbedFiles[] = $embedReference;
            } else {
                $foundationEmbedFiles[] = $embedReference;
            }
            $productReferences[] = "{$productId} /* {$productName} */";
            $extensionGroups[] = "{$groupId} /* {$name} */";
            $extensionTargets[] = "{$targetId} /* {$name} */";
            $appDependencies[] = $dependencyId;
        }

        $foundationCopyPhaseId = self::pbxId('extensions:foundation-embed-phase');
        $extensionKitCopyPhaseId = self::pbxId('extensions:extensionkit-embed-phase');
        $copyPhases = "/* Begin PBXCopyFilesBuildPhase section */\n";
        $appCopyPhases = [];
        if ($foundationEmbedFiles !== []) {
            $copyPhases .= "\t\t{$foundationCopyPhaseId} /* Embed App Extensions */ = {isa = PBXCopyFilesBuildPhase; buildActionMask = 2147483647; dstPath = \"\"; dstSubfolderSpec = 13; files = ("
                . implode(', ', $foundationEmbedFiles) . "); name = \"Embed App Extensions\"; runOnlyForDeploymentPostprocessing = 0; };\n";
            $appCopyPhases[] = $foundationCopyPhaseId;
        }
        if ($extensionKitEmbedFiles !== []) {
            $copyPhases .= "\t\t{$extensionKitCopyPhaseId} /* Embed ExtensionKit Extensions */ = {isa = PBXCopyFilesBuildPhase; buildActionMask = 2147483647; dstPath = \"\$(EXTENSIONS_FOLDER_PATH)\"; dstSubfolderSpec = 16; files = ("
                . implode(', ', $extensionKitEmbedFiles) . "); name = \"Embed ExtensionKit Extensions\"; runOnlyForDeploymentPostprocessing = 0; };\n";
            $appCopyPhases[] = $extensionKitCopyPhaseId;
        }
        $copyPhases .= "/* End PBXCopyFilesBuildPhase section */\n\n";
        $projectPath = Fs::join($workspace, 'PamNativeApp.xcodeproj/project.pbxproj');
        $pbx = self::readString($projectPath);
        self::insertSection($pbx, '/* End PBXBuildFile section */', $buildFiles);
        self::insertSection($pbx, '/* Begin PBXFileReference section */', $copyPhases);
        self::insertSection($pbx, '/* End PBXFileReference section */', $fileReferences);
        self::insertSection($pbx, '/* End PBXFrameworksBuildPhase section */', $frameworkPhases);
        self::insertSection($pbx, '/* End PBXGroup section */', $groups);
        self::insertSection($pbx, '/* End PBXNativeTarget section */', $nativeTargets);
        self::insertSection($pbx, '/* End PBXResourcesBuildPhase section */', $resourcePhases);
        self::insertSection($pbx, '/* End PBXSourcesBuildPhase section */', $sourcePhases);
        self::insertSection($pbx, '/* Begin PBXBuildFile section */', "/* Begin PBXContainerItemProxy section */\n{$targetProxies}/* End PBXContainerItemProxy section */\n\n");
        self::insertSection($pbx, '/* Begin XCBuildConfiguration section */', "/* Begin PBXTargetDependency section */\n{$targetDependencies}/* End PBXTargetDependency section */\n\n");
        self::insertSection($pbx, '/* End XCBuildConfiguration section */', $configurations);
        self::insertSection($pbx, '/* End XCConfigurationList section */', $configurationLists);
        self::replaceOnce($pbx, 'buildPhases = (300000000000000000000003, 300000000000000000000001, 300000000000000000000002);',
            'buildPhases = (300000000000000000000003, 300000000000000000000001, 300000000000000000000002, ' . implode(', ', $appCopyPhases) . ');');
        self::replaceOnce($pbx, 'dependencies = (); name = PamNativeApp;', 'dependencies = (' . implode(', ', $appDependencies) . '); name = PamNativeApp;');
        self::replaceOnce($pbx, self::ROOT_GROUP_CHILDREN,
            'children = (400000000000000000000002, 400000000000000000000003, 400000000000000000000004, 400000000000000000000006, ' . implode(', ', $extensionGroups) . ', 400000000000000000000005);');
        self::replaceOnce($pbx, self::PRODUCT_GROUP_CHILDREN, 'children = (200000000000000000000006, ' . implode(', ', $productReferences) . ', 200000000000000000000012); name = Products;');
        self::replaceOnce($pbx, self::PROJECT_TARGETS, 'targets = (500000000000000000000001, ' . implode(', ', $extensionTargets) . ', 500000000000000000000003);');
        Fs::writeAtomic($projectPath, $pbx);
    }

    /** `ios_extension_base_plist`. */
    private static function extensionBasePlist(Project $project, array $extension, string $kind): JsonObject
    {
        $point = match ($kind) {
            'share' => 'com.apple.share-services',
            'widget', 'liveActivity' => 'com.apple.widgetkit-extension',
            'notificationService' => 'com.apple.usernotifications.service',
            default => 'com.apple.appintents-extension',
        };
        $intents = $kind === 'intents';

        return ApplePlist::object([
            'CFBundleDevelopmentRegion' => '$(DEVELOPMENT_LANGUAGE)',
            'CFBundleDisplayName' => $extension['name'],
            'CFBundleExecutable' => '$(EXECUTABLE_NAME)',
            'CFBundleIdentifier' => '$(PRODUCT_BUNDLE_IDENTIFIER)',
            'CFBundleInfoDictionaryVersion' => '6.0',
            'CFBundleName' => '$(PRODUCT_NAME)',
            'CFBundlePackageType' => '$(PRODUCT_BUNDLE_PACKAGE_TYPE)',
            'CFBundleShortVersionString' => $project->manifest['version_name'],
            'CFBundleVersion' => (string) $project->manifest['version_code'],
            ($intents ? 'EXAppExtensionAttributes' : 'NSExtension') => ApplePlist::object([($intents ? 'EXExtensionPointIdentifier' : 'NSExtensionPointIdentifier') => $point]),
        ]);
    }

    /** `set_ios_share_activation_rule`. @param list<array{mime: string, multiple: bool}> $types */
    private static function setShareActivationRule(mixed $plist, array $types): void
    {
        $rule = self::activationRule($types);
        if (!$plist instanceof JsonObject) {
            throw new Failure('iOS extension Info.plist must be a dictionary');
        }
        if (!$plist->has('NSExtension')) {
            $plist->set('NSExtension', new JsonObject());
        }
        $extension = $plist->get('NSExtension');
        if (!$extension instanceof JsonObject) {
            throw new Failure('iOS Share Extension NSExtension must be a dictionary');
        }
        if (!$extension->has('NSExtensionAttributes')) {
            $extension->set('NSExtensionAttributes', new JsonObject());
        }
        $attributes = $extension->get('NSExtensionAttributes');
        if (!$attributes instanceof JsonObject) {
            throw new Failure('iOS Share Extension NSExtensionAttributes must be a dictionary');
        }
        $attributes->set('NSExtensionActivationRule', $rule);
    }

    /**
     * `plugin_share::ios_class`: `['any']`, `['text', uti]`, `['image']`,
     * `['movie']`, `['specific', uti]`, or null.
     */
    private static function shareClass(string $mime): ?array
    {
        return match ($mime) {
            '*/*' => ['any'],
            'text/plain' => ['text', 'public.plain-text'],
            'text/*' => ['text', 'public.text'],
            'image/*' => ['image'],
            'video/*' => ['movie'],
            default => (static function () use ($mime): ?array {
                $uti = self::typeIdentifier($mime);
                return $uti === null ? null : ['specific', $uti];
            })(),
        };
    }

    private static function typeIdentifier(string $mime): ?string
    {
        return match ($mime) {
            'application/*', 'application/octet-stream' => 'public.data',
            'audio/*' => 'public.audio',
            'font/*' => 'public.font',
            'application/pdf' => 'com.adobe.pdf',
            'application/json' => 'public.json',
            'application/zip' => 'public.zip-archive',
            'application/xml', 'text/xml' => 'public.xml',
            'application/rtf', 'text/rtf' => 'public.rtf',
            'application/msword' => 'com.microsoft.word.doc',
            'application/vnd.ms-excel' => 'com.microsoft.excel.xls',
            'application/vnd.ms-powerpoint' => 'com.microsoft.powerpoint.ppt',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'org.openxmlformats.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'org.openxmlformats.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'org.openxmlformats.presentationml.presentation',
            'text/html' => 'public.html',
            'text/csv' => 'public.comma-separated-values-text',
            'text/vcard', 'text/x-vcard' => 'public.vcard',
            'text/calendar' => 'com.apple.ical.ics',
            'text/markdown' => 'net.daringfireball.markdown',
            'image/jpeg' => 'public.jpeg',
            'image/png' => 'public.png',
            'image/gif' => 'com.compuserve.gif',
            'image/heic' => 'public.heic',
            'image/heif' => 'public.heif',
            'image/webp' => 'org.webmproject.webp',
            'image/tiff' => 'public.tiff',
            'image/bmp' => 'com.microsoft.bmp',
            'image/svg+xml' => 'public.svg-image',
            'video/mp4' => 'public.mpeg-4',
            'video/quicktime' => 'com.apple.quicktime-movie',
            'video/3gpp' => 'public.3gpp',
            'video/mpeg' => 'public.mpeg',
            'video/x-m4v' => 'com.apple.m4v-video',
            'audio/mpeg' => 'public.mp3',
            'audio/mp4', 'audio/m4a', 'audio/x-m4a' => 'public.mpeg-4-audio',
            'audio/aac' => 'public.aac-audio',
            'audio/wav', 'audio/x-wav' => 'com.microsoft.waveform-audio',
            'audio/aiff', 'audio/x-aiff' => 'public.aiff-audio',
            default => null,
        };
    }

    /**
     * `plugin_share::ios_activation_rule`: the activation dictionary, or a
     * SUBQUERY predicate for specific file types.
     *
     * @param list<array{mime: string, multiple: bool}> $types
     */
    public static function activationRule(array $types): JsonObject|string
    {
        $acceptsAny = false;
        foreach ($types as $type) {
            $acceptsAny = $acceptsAny || $type['mime'] === '*/*';
        }
        $classes = [];
        $hasSpecific = false;
        foreach ($types as $type) {
            $class = self::shareClass($type['mime']);
            if ($class === null) {
                if ($acceptsAny) {
                    continue;
                }
                throw new Failure('share MIME type ' . Rust::debug($type['mime']) . ' has no known iOS type identifier; use a wildcard such as "application/*"');
            }
            $classes[] = [$class, $type['multiple']];
            $hasSpecific = $hasSpecific || $class[0] === 'specific';
        }
        if ($hasSpecific && !$acceptsAny) {
            return self::activationPredicate($classes);
        }
        $rule = new JsonObject();
        $raise = static function (string $key, int $count) use ($rule): void {
            $current = $rule->get($key);
            if ($count > (is_int($current) ? $current : 0)) {
                $rule->set($key, $count);
            }
        };
        $count = static fn (bool $multiple, int $maximum): int => $multiple ? $maximum : 1;
        $text = false;
        foreach ($classes as [$class, $multiple]) {
            switch ($class[0]) {
                case 'any':
                    $text = true;
                    $raise('NSExtensionActivationSupportsWebURLWithMaxCount', $count($multiple, 8));
                    $raise('NSExtensionActivationSupportsFileWithMaxCount', $count($multiple, 32));
                    $raise('NSExtensionActivationSupportsImageWithMaxCount', $count($multiple, 32));
                    $raise('NSExtensionActivationSupportsMovieWithMaxCount', $count($multiple, 8));
                    break;
                case 'text':
                    $text = true;
                    $raise('NSExtensionActivationSupportsWebURLWithMaxCount', $count($multiple, 8));
                    break;
                case 'image':
                    $raise('NSExtensionActivationSupportsImageWithMaxCount', $count($multiple, 32));
                    break;
                case 'movie':
                    $raise('NSExtensionActivationSupportsMovieWithMaxCount', $count($multiple, 8));
                    break;
            }
        }
        if ($text) {
            $rule->set('NSExtensionActivationSupportsText', true);
        }

        return $rule;
    }

    private static function activationPredicate(array $classes): string
    {
        $identifiers = [];
        $maximum = 1;
        foreach ($classes as [$class, $multiple]) {
            [$classIdentifiers, $classMaximum] = match ($class[0]) {
                'text' => [$class[1] === 'public.text' ? ['public.text', 'public.url'] : ['public.plain-text', 'public.url'], 8],
                'image' => [['public.image'], 32],
                'movie' => [['public.movie'], 8],
                default => [[$class[1]], 32],
            };
            foreach ($classIdentifiers as $identifier) {
                if (!in_array($identifier, $identifiers, true)) {
                    $identifiers[] = $identifier;
                }
            }
            if ($multiple) {
                $maximum = max($maximum, $classMaximum);
            }
        }
        $conforms = implode(' OR ', array_map(static fn (string $identifier): string => 'ANY $attachment.registeredTypeIdentifiers UTI-CONFORMS-TO "' . $identifier . '"', $identifiers));

        return 'SUBQUERY(extensionItems, $extensionItem, $extensionItem.attachments.@count >= 1 AND $extensionItem.attachments.@count <= ' . $maximum
            . ' AND SUBQUERY($extensionItem.attachments, $attachment, ' . $conforms . ').@count == $extensionItem.attachments.@count).@count >= 1';
    }

    /** `collect_tree_files`: every non-directory below `$root`, sorted by path. @return list<string> */
    private static function collectTreeFiles(string $root): array
    {
        $files = [];
        $visit = static function (string $directory) use (&$visit, &$files): void {
            $names = Fs::readDir($directory, $error);
            if ($names === null) {
                throw new Failure('cannot read ' . Fs::display($directory) . ': ' . $error);
            }
            foreach ($names as $name) {
                $path = Fs::join($directory, $name);
                if (!is_link($path) && is_dir($path)) {
                    $visit($path);
                } else {
                    $files[] = $path;
                }
            }
        };
        $visit($root);
        usort($files, Fs::compare(...));

        return $files;
    }

    /** `copy_ios_extension_sources`: no symlinks, property lists or entitlements. */
    public static function copyExtensionSources(string $source, string $destination): void
    {
        $names = Fs::readDir($source, $error);
        if ($names === null) {
            throw new Failure('cannot read ' . Fs::display($source) . ': ' . $error);
        }
        foreach ($names as $name) {
            $path = Fs::join($source, $name);
            $type = Fs::entryType($path);
            if ($type === 'link') {
                throw new Failure('refusing symlink in iOS extension sources: ' . Fs::display($path));
            }
            $target = Fs::join($destination, $name);
            if ($type === 'dir') {
                self::createDirAll($target, 'cannot create ' . Fs::display($target) . ': ');
                self::copyExtensionSources($path, $target);
            } elseif ($type === 'file' && !in_array(Fs::extension($path), ['plist', 'entitlements'], true)) {
                $error = Fs::copy($path, $target);
                if ($error !== null) {
                    throw new Failure('cannot copy ' . Fs::display($path) . ': ' . $error);
                }
            }
        }
    }

    private static function xcodeFileType(?string $extension): string
    {
        return match ($extension) {
            'swift' => 'sourcecode.swift',
            'm' => 'sourcecode.c.objc',
            'mm' => 'sourcecode.cpp.objcpp',
            'c' => 'sourcecode.c.c',
            'cc', 'cpp' => 'sourcecode.cpp.cpp',
            'plist' => 'text.plist.xml',
            'xcassets' => 'folder.assetcatalog',
            'strings' => 'text.plist.strings',
            'json' => 'text.json',
            default => 'file',
        };
    }

    /** `pbx_id`: the first 12 bytes of sha256(label), uppercase hex. */
    public static function pbxId(string $label): string
    {
        return strtoupper(substr(hash('sha256', $label), 0, 24));
    }

    private static function insertSection(string &$project, string $marker, string $contents): void
    {
        $position = strpos($project, $marker);
        if ($position === false) {
            throw new Failure('generated Xcode template is missing ' . $marker);
        }
        $project = substr_replace($project, $contents, $position, 0);
    }

    private static function replaceOnce(string &$project, string $expected, string $replacement): void
    {
        if (substr_count($project, $expected) !== 1) {
            throw new Failure('generated Xcode template must contain exactly one ' . Rust::debug($expected));
        }
        $project = str_replace($expected, $replacement, $project);
    }

    /** `replace_ios_placeholders`. @param list<array{0: string, 1: string}> $replacements */
    private static function replacePlaceholders(string $path, array $replacements): void
    {
        $contents = self::readString($path);
        foreach ($replacements as [$placeholder, $value]) {
            if (strpbrk($value, "\n\r\0\"") !== false) {
                throw new Failure('unsafe iOS project value for ' . $placeholder);
            }
            $contents = str_replace($placeholder, $value, $contents);
        }
        Fs::writeAtomic($path, $contents);
    }

    private static function readString(string $path): string
    {
        $contents = Fs::readToString($path, $error);
        if ($contents === null) {
            throw new Failure('cannot read ' . Fs::display($path) . ': ' . $error);
        }

        return $contents;
    }

    private static function createDirAll(string $path, string $message): void
    {
        $error = Fs::makeDirAll($path);
        if ($error !== null) {
            throw new Failure($message . $error);
        }
    }

    private static function copy(string $source, string $target, string $message): void
    {
        $error = Fs::copy($source, $target);
        if ($error !== null) {
            throw new Failure($message . $error);
        }
    }

    private static function removeIfExists(string $path): void
    {
        clearstatcache();
        if (file_exists($path)) {
            $error = Fs::removeDirAll($path);
            if ($error !== null) {
                throw new Failure('cannot replace ' . Fs::display($path) . ': ' . $error);
            }
        }
    }

    /**
     * `ios_product_name`: the ASCII-safe Xcode `PRODUCT_NAME` (executable
     * and `.app` folder). ASCII names are kept; accents are transliterated;
     * falls back to the last bundle identifier segment, then `PamNativeApp`.
     */
    public static function productName(string $name, string $applicationId): string
    {
        if (preg_match('/^[\x00-\x7f]*$/', $name) === 1) {
            return $name;
        }
        $product = '';
        preg_match_all('/./su', $name, $characters);
        foreach ($characters[0] as $character) {
            if (preg_match('/^[A-Za-z0-9_-]$/', $character) === 1) {
                $product .= $character;
            } elseif (preg_match('/^[\x{9}-\x{d}\x{20}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]$/u', $character) === 1) {
                $product .= ' ';
            } else {
                $product .= self::asciiSpelling($character);
            }
        }
        $product = implode(' ', array_values(array_filter(explode(' ', $product), static fn (string $part): bool => $part !== '')));
        if ($product !== '') {
            return $product;
        }
        $dot = strrpos($applicationId, '.');
        $segment = $dot === false ? $applicationId : substr($applicationId, $dot + 1);
        $segment = (string) preg_replace('/[^A-Za-z0-9-]/u', '', $segment);

        return $segment === '' ? 'PamNativeApp' : $segment;
    }

    /** `push_ascii_spelling`: Latin-1 Supplement and Latin Extended-A letters. */
    private static function asciiSpelling(string $character): string
    {
        $pairs = ['Æ' => 'AE', 'æ' => 'ae', 'Þ' => 'Th', 'þ' => 'th', 'ß' => 'ss', 'Ĳ' => 'IJ', 'ĳ' => 'ij', 'Œ' => 'OE', 'œ' => 'oe'];
        if (isset($pairs[$character])) {
            return $pairs[$character];
        }
        $latin1 = 'AAAAAA*CEEEEIIIIDNOOOOO?OUUUUY**aaaaaa*ceeeeiiiidnooooo?ouuuuy*y';
        $extendedA = 'AaAaAaCcCcCcCcDdDdEeEeEeEeEeGgGgGgGgHhHhIiIiIiIiIi**JjKkkLlLlLlLlLlNnNnNnnNnOoOoOo**RrRrRrSsSsSsSsTtTtTtUuUuUuUuUuUuWwYyYZzZzZzs';
        $code = Rust::codePoint($character);
        $letter = match (true) {
            $code >= 0xC0 && $code <= 0xFF => $latin1[$code - 0xC0],
            $code >= 0x100 && $code <= 0x17F => $extendedA[$code - 0x100],
            default => '',
        };

        return preg_match('/^[A-Za-z]$/', $letter) === 1 ? $letter : '';
    }
}
