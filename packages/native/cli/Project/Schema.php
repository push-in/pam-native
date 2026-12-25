<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Json\Type as T;

/**
 * The documents the CLI reads, field for field (declaration order, JSON
 * names, defaults and unknown-field policy) so decoding behaves like the
 * Rust structs: `pam-native.json`, `pam-native.plugin.json`, Composer's
 * `installed.json`, PAM's runtime catalog and the route manifest.
 */
final class Schema
{
    private const string R = T::REQUIRED;
    private const string E = T::EMPTY;

    private static function strings(): array
    {
        return T::vec(T::string());
    }

    private static function paths(): array
    {
        return T::vec(T::path());
    }

    private static function orientation(): array
    {
        return T::enum('IosOrientation', [
            'portrait' => 'portrait',
            'portraitUpsideDown' => 'portraitUpsideDown',
            'landscapeLeft' => 'landscapeLeft',
            'landscapeRight' => 'landscapeRight',
        ]);
    }

    public static function manifest(): array
    {
        $binding = static fn (string $name): array => T::struct($name, [
            ['name', 'name', T::string(), self::R],
            ['class', 'class', T::string(), self::R],
            ['iosClass', 'ios_class', T::option(T::string()), null],
        ]);
        $palette = T::struct('AppearancePalette', [
            ['background', 'background', T::option(T::string()), null],
            ['statusBar', 'status_bar', T::option(T::string()), null],
            ['navigationBar', 'navigation_bar', T::option(T::string()), null],
            ['splashBackground', 'splash_background', T::option(T::string()), null],
        ]);

        return T::struct('NativeManifest', [
            ['$schema', 'schema', T::option(T::string()), null],
            ['version', 'version', T::unsigned(32), self::R],
            ['applicationId', 'application_id', T::string(), self::R],
            ['name', 'name', T::string(), self::R],
            ['entry', 'entry', T::path(), self::R],
            ['runtime', 'runtime', T::struct('RuntimeRequest', [
                ['php', 'php', T::string(), '8.5'],
                ['channel', 'channel', T::string(), 'stable'],
            ]), self::E],
            ['versionCode', 'version_code', T::unsigned(32), 1],
            ['versionName', 'version_name', T::string(), '0.1.0'],
            ['targets', 'targets', T::vec(T::enum('AppTarget', [
                'android' => 'android',
                'ios' => 'ios',
                'android-tv' => 'android-tv',
                'tizen' => 'tizen',
                'webos' => 'webos',
            ])), ['android', 'ios']],
            ['android', 'android', T::struct('AndroidOptions', [
                ['minSdk', 'min_sdk', T::unsigned(32), 26],
                ['targetSdk', 'target_sdk', T::unsigned(32), 36],
                ['debugApplicationIdSuffix', 'debug_application_id_suffix', T::option(T::string()), null],
                ['debugFirebase', 'debug_firebase', T::bool(), true],
                ['benchmarkApplicationIdSuffix', 'benchmark_application_id_suffix', T::option(T::string()), null],
                ['permissions', 'permissions', self::strings(), []],
                ['deepLinks', 'deep_links', T::vec(T::struct('AndroidDeepLink', [
                    ['scheme', 'scheme', T::string(), self::R],
                    ['host', 'host', T::option(T::string()), null],
                    ['pathPrefix', 'path_prefix', T::option(T::string()), null],
                    ['autoVerify', 'auto_verify', T::bool(), false],
                ])), []],
                ['shareTargets', 'share_targets', self::strings(), []],
                ['orientations', 'orientations', T::vec(self::orientation()), []],
                ['queries', 'queries', T::struct('AndroidQueries', [
                    ['packages', 'packages', self::strings(), []],
                    ['intents', 'intents', T::vec(T::struct('AndroidQueryIntent', [
                        ['action', 'action', T::string(), self::R],
                        ['scheme', 'scheme', T::option(T::string()), null],
                        ['mimeType', 'mime_type', T::option(T::string()), null],
                    ])), []],
                ]), self::E],
                ['pictureInPicture', 'picture_in_picture', T::bool(), false],
                ['safeAreaBottomFallback', 'safe_area_bottom_fallback', T::unsigned(32), 0],
                ['icon', 'icon', T::option(T::struct('AndroidIcon', [
                    ['foreground', 'foreground', T::string(), self::R],
                    ['background', 'background', T::option(T::string()), null],
                    ['monochrome', 'monochrome', T::option(T::string()), null],
                ])), null],
                ['tv', 'tv', T::struct('AndroidTvOptions', [
                    ['banner', 'banner', T::option(T::path()), null],
                    ['overscan', 'overscan', T::bool(), true],
                ]), self::E],
            ]), self::E],
            ['ios', 'ios', T::struct('IosOptions', [
                ['minimumVersion', 'minimum_version', T::string(), '15.0'],
                ['icon', 'icon', T::option(T::string()), null],
                ['urlSchemes', 'url_schemes', self::strings(), []],
                ['associatedDomains', 'associated_domains', self::strings(), []],
                ['bundleIdentifier', 'bundle_identifier', T::option(T::string()), null],
                ['usageDescriptions', 'usage_descriptions', T::map(T::string()), []],
                ['orientations', 'orientations', T::vec(self::orientation()), []],
                ['developmentRegion', 'development_region', T::option(T::string()), null],
                ['localizations', 'localizations', self::strings(), []],
                ['firebaseMessaging', 'firebase_messaging', T::bool(), true],
            ]), self::E],
            ['web', 'web', T::struct('WebOptions', [
                ['icon', 'icon', T::option(T::path()), null],
                ['tv', 'tv', T::struct('WebTvOptions', [
                    ['overscan', 'overscan', T::bool(), true],
                ]), self::E],
            ]), self::E],
            ['appearance', 'appearance', T::struct('AppearanceOptions', [
                ['splash', 'splash', T::struct('SplashOptions', [
                    ['logo', 'logo', T::option(T::string()), null],
                    ['darkLogo', 'dark_logo', T::option(T::string()), null],
                    ['size', 'size', T::unsigned(32), 96],
                    ['android12Icon', 'android12_icon', T::enum('SplashAndroid12Icon', [
                        'logo' => 'logo',
                        'appIcon' => 'appIcon',
                    ]), 'logo'],
                ]), self::E],
                ['defaultMode', 'default_mode', T::enum('AppearanceMode', [
                    'system' => 'system',
                    'light' => 'light',
                    'dark' => 'dark',
                ]), 'system'],
                ['legacyStartingWindow', 'legacy_starting_window', T::enum('LegacyStartingWindow', [
                    'theme' => 'theme',
                    'none' => 'none',
                ]), 'theme'],
                ['firstFrame', 'first_frame', T::enum('FirstFrame', ['php' => 'php', 'window' => 'window']), 'php'],
                ['light', 'light', $palette, self::E],
                ['dark', 'dark', $palette, self::E],
            ]), self::E],
            ['theme', 'theme', T::struct('ThemeOptions', [
                ['tokens', 'tokens', T::option(T::string()), null],
            ]), self::E],
            ['devErrorOverlay', 'dev_error_overlay', self::devErrorOverlay(), 'debug'],
            ['modules', 'modules', T::vec($binding('NativeModule')), []],
            ['views', 'views', T::vec($binding('NativeView')), []],
            ['plugins', 'plugins', T::map(T::value()), []],
            ['links', 'links', T::option(T::struct('LinkOptions', [
                ['schemes', 'schemes', self::strings(), []],
                ['hosts', 'hosts', self::strings(), []],
                ['autoVerify', 'auto_verify', T::bool(), true],
            ])), null],
            ['routes', 'routes', T::option(self::routesOptions()), null],
            ['linking', 'linking', T::struct('LinkingOptions', [
                ['openSchemes', 'open_schemes', self::strings(), []],
            ]), self::E],
        ]);
    }

    public static function routesOptions(): array
    {
        return T::struct('RoutesOptions', [
            ['file', 'file', T::path(), 'routes.php'],
            ['namespace', 'namespace', T::string(), 'App\\Navigation\\Generated'],
            ['output', 'output', T::path(), 'src/Navigation/Generated'],
        ]);
    }

    /** `true`/`"debug"`, `false`/`"off"` or `"always"`. */
    private static function devErrorOverlay(): array
    {
        return T::then(
            T::untagged('Raw', [T::bool(), T::string()], static fn (int $variant, mixed $value): mixed => $value),
            static function (bool|string $value): string {
                return match ($value) {
                    true, 'debug' => 'debug',
                    false, 'off' => 'off',
                    'always' => 'always',
                    default => throw new JsonError(
                        'devErrorOverlay must be true, false, "debug", "off" or "always", got "' . $value . '"',
                    ),
                };
            },
        );
    }

    public static function plugin(): array
    {
        $binding = static fn (string $name): array => T::struct($name, [
            ['name', 'name', T::string(), self::R],
            ['class', 'class', T::string(), self::R],
            ['iosClass', 'ios_class', T::option(T::string()), null],
        ]);
        $kind = static fn (string $message): array => T::then(T::unsigned(8), static function (int $value) use ($message): int {
            if ($value < 1 || $value > 5) {
                throw new JsonError($message);
            }
            return $value;
        });

        $extensions = T::vec(T::struct('PluginIosExtension', [
            ['kind', 'kind', $kind('iOS extension kind must be an integer from 1 through 5'), self::R],
            ['name', 'name', T::string(), self::R],
            ['bundleSuffix', 'bundle_suffix', T::string(), self::R],
            ['sourceDirs', 'source_dirs', self::paths(), []],
            ['resourceDirs', 'resource_dirs', self::paths(), []],
            ['entitlements', 'entitlements', T::option(T::path()), null],
            ['infoPlist', 'info_plist', T::option(T::path()), null],
        ]));

        return T::struct('PluginManifest', [
            ['$schema', 'schema', T::option(T::string()), null],
            ['version', 'version', T::unsigned(32), self::R],
            ['protocol', 'protocol', T::unsigned(32), self::R],
            ['pamNative', 'pam_native', T::struct('PluginCompatibility', [
                ['minimum', 'minimum', T::string(), self::R],
                ['maximumExclusive', 'maximum_exclusive', T::string(), self::R],
            ]), self::R],
            ['capabilities', 'capabilities', T::struct('PluginCapabilities', [
                ['required', 'required', self::strings(), []],
                ['optional', 'optional', self::strings(), []],
            ]), self::E],
            ['php', 'php', T::struct('PluginPhp', [
                ['provider', 'provider', T::option(T::string()), null],
                ['components', 'components', T::option(T::string()), null],
            ]), self::E],
            ['android', 'android', T::struct('PluginAndroid', [
                ['namespace', 'namespace', T::option(T::string()), null],
                ['minSdk', 'min_sdk', T::unsigned(32), 24],
                ['permissions', 'permissions', self::strings(), []],
                ['repositories', 'repositories', self::strings(), []],
                ['dependencies', 'dependencies', self::strings(), []],
                ['localAars', 'local_aars', self::paths(), []],
                ['sourceDirs', 'source_dirs', self::paths(), []],
                ['resourceDirs', 'resource_dirs', self::paths(), []],
                ['assetDirs', 'asset_dirs', self::paths(), []],
                ['jniLibDirs', 'jni_lib_dirs', self::paths(), []],
                ['manifest', 'manifest', T::option(T::path()), null],
                ['consumerRules', 'consumer_rules', T::option(T::path()), null],
                ['firebaseMessaging', 'firebase_messaging', T::bool(), false],
            ]), self::E],
            ['ios', 'ios', T::struct('PluginIos', [
                ['minimumVersion', 'minimum_version', T::string(), '15.0'],
                ['sourceDirs', 'source_dirs', self::paths(), []],
                ['resourceDirs', 'resource_dirs', self::paths(), []],
                ['swiftPackages', 'swift_packages', T::vec(T::struct('PluginSwiftPackage', [
                    ['url', 'url', T::string(), self::R],
                    ['requirement', 'requirement', T::struct('PluginSwiftPackageRequirement', [
                        ['kind', 'kind', $kind('Swift package requirement kind must be an integer from 1 through 5'), self::R],
                        ['value', 'value', T::string(), self::R],
                    ]), self::R],
                    ['products', 'products', self::strings(), self::R],
                ])), []],
                ['frameworks', 'frameworks', self::strings(), []],
                ['usageDescriptions', 'usage_descriptions', T::map(T::string()), []],
                ['entitlements', 'entitlements', T::option(T::path()), null],
                ['infoPlist', 'info_plist', T::option(T::path()), null],
                ['firebaseMessaging', 'firebase_messaging', T::bool(), false],
                ['extensions', 'extensions', $extensions, []],
            ]), self::E],
            ['idl', 'idl', T::option(T::path()), null],
            ['modules', 'modules', T::vec($binding('NativeModule')), []],
            ['views', 'views', T::vec($binding('NativeView')), []],
            ['share', 'share', T::option(T::struct('PluginShare', [
                ['configKey', 'config_key', T::string(), self::R],
                ['accept', 'accept', self::strings(), ['*/*']],
                ['multiple', 'multiple', self::shareMultiple(), true],
            ])), null],
            ['options', 'options', T::option(T::struct('PluginOptions', [
                ['configKey', 'config_key', T::string(), self::R],
                ['flags', 'flags', T::map(T::struct('PluginOption', [
                    ['description', 'description', T::option(T::string()), null],
                    ['requires', 'requires', self::strings(), []],
                    ['android', 'android', T::struct('PluginOptionAndroid', [
                        ['manifest', 'manifest', T::option(T::path()), null],
                    ]), self::E],
                    ['ios', 'ios', T::struct('PluginOptionIos', [
                        ['infoPlist', 'info_plist', T::option(T::path()), null],
                        ['entitlements', 'entitlements', T::option(T::path()), null],
                        ['extensions', 'extensions', $extensions, []],
                    ]), self::E],
                ])), []],
                ['fields', 'fields', T::map(T::struct('PluginOptionField', [
                    ['type', 'type', T::string(), self::R],
                    ['required', 'required', T::bool(), false],
                    ['default', 'default', T::option(T::value()), null],
                    ['description', 'description', T::option(T::string()), null],
                    ['android', 'android', T::struct('PluginOptionFieldAndroid', [
                        ['resource', 'resource', T::option(T::string()), null],
                        ['manifestPlaceholder', 'manifest_placeholder', T::option(T::string()), null],
                    ]), self::E],
                    ['ios', 'ios', T::struct('PluginOptionFieldIos', [
                        ['plistKey', 'plist_key', T::option(T::string()), null],
                    ]), self::E],
                ])), []],
            ])), null],
        ]);
    }

    /** `true`/`false` or the MIME types that may arrive several at once. */
    public static function shareMultiple(): array
    {
        return T::untagged('ShareMultiple', [T::bool(), self::strings()], static fn (int $variant, mixed $value): mixed => $value);
    }

    public static function shareConfig(): array
    {
        return T::struct('ShareConfig', [
            ['accept', 'accept', T::option(self::strings()), null],
            ['multiple', 'multiple', T::option(self::shareMultiple()), null],
        ]);
    }

    /** A package of `installed.json`, or a package's own `composer.json`. */
    public static function composerPackage(): array
    {
        return T::struct('ComposerPackage', [
            ['name', 'name', T::string(), self::R],
            ['version', 'version', T::string(), ''],
            ['install-path', 'install_path', T::option(T::path()), null],
            ['require', 'require', T::map(T::string()), []],
            ['extra', 'extra', T::struct('ComposerExtra', [
                ['pam-native', 'pam_native', T::option(T::struct('ComposerPamNative', [
                    ['plugin', 'plugin', T::option(T::path()), null],
                ], false)), self::R],
            ], false), self::E],
        ], false);
    }

    /** Composer's `vendor/composer/installed.json` (an object or the legacy list). */
    public static function composerInstalled(): array
    {
        $package = self::composerPackage();

        return T::untagged('ComposerInstalled', [
            T::struct('Object', [['packages', 'packages', T::vec($package), self::R]], false),
            T::vec($package),
        ], static fn (int $variant, array $value): array => $variant === 0 ? $value['packages'] : $value);
    }

    public static function runtimeCatalog(): array
    {
        return T::struct('RuntimeCatalog', [
            ['schemaVersion', 'schema_version', T::unsigned(32), self::R],
            ['default', 'default', T::string(), self::R],
            ['channels', 'channels', T::map(T::string()), self::R],
            ['releases', 'releases', T::map(T::struct('RuntimeRelease', [
                ['phpVersion', 'php_version', T::string(), self::R],
                ['runtimeRevision', 'runtime_revision', T::unsigned(32), self::R],
                ['sourceUrl', 'source_url', T::string(), self::R],
                ['sourceSha256', 'source_sha256', T::string(), self::R],
                ['androidApi', 'android_api', T::unsigned(32), self::R],
                ['ndkVersion', 'ndk_version', T::string(), self::R],
                ['iosMinimumVersion', 'ios_minimum_version', T::string(), '15.0'],
                ['extensions', 'extensions', self::strings(), self::R],
            ])), self::R],
        ]);
    }

    public static function routeManifest(): array
    {
        return T::struct('RouteManifest', [
            ['version', 'version', T::unsigned(32), self::R],
            ['routes', 'routes', T::vec(T::struct('RouteEntry', [
                ['name', 'name', T::string(), self::R],
                ['path', 'path', T::option(T::string()), null],
                ['linkable', 'linkable', T::bool(), false],
                ['aliases', 'aliases', self::strings(), []],
            ], false)), self::R],
        ], false);
    }
}
