<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Commands;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\Type;
use Pam\Native\Cli\Project\AndroidHost;
use Pam\Native\Cli\Project\Engine;
use Pam\Native\Cli\Project\Plugin;
use Pam\Native\Cli\Project\PluginHarness;
use Pam\Native\Cli\Project\Project;
use Pam\Native\Cli\Project\Runtime;
use Pam\Native\Cli\Project\Tools;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Protocol;

/**
 * Read-only commands: environment doctors, signing status, runtimes and
 * plugins. They print reports and never change the project.
 */
final class Inspect
{

    /**
     * The Android doctor. `$iosMinimumBlocks`: an `ios.minimumVersion` below
     * what a plugin requires fails it too (off for Android-only releases).
     */
    public static function doctor(string $path, bool $iosMinimumBlocks = true): int
    {
        $project = Project::load($path);
        $nativeHome = Runtime::nativeHome();
        $runtime = Runtime::resolve($project->manifest, Runtime::pamHome());
        echo "Pam Native Android doctor\n\n";
        Tools::check('Native SDK', true, Fs::display($nativeHome));
        Tools::check('Project', true, $project->manifest['name'] . ' (' . $project->manifest['application_id'] . ')');
        $debugId = $project->isolatedDebugApplicationId($error);
        $healthy = $debugId !== null;
        Tools::check('Debug application ID', $debugId !== null, $debugId ?? (string) $error);
        $iosReady = self::iosMinimumCheck($project);
        $healthy = self::javaCheck() && $healthy;
        $sdk = self::androidSdk($sdkError);
        $healthy = $healthy && $sdk !== null;
        Tools::check('Android SDK', $sdk !== null, $sdk === null ? (string) $sdkError : Fs::display($sdk));
        $ndkVersion = $runtime->release['ndk_version'];
        $ndk = $sdk !== null && is_dir(Fs::join(Fs::join($sdk, 'ndk'), $ndkVersion));
        $healthy = $healthy && $ndk;
        Tools::check('Android NDK', $ndk, $ndkVersion);
        $platform = $sdk !== null && is_dir(Fs::join($sdk, 'platforms/' . AndroidHost::COMPILE_SDK_PLATFORM));
        $healthy = $healthy && $platform;
        Tools::check('Android platform', $platform, AndroidHost::COMPILE_SDK_PLATFORM . ' (compileSdk; targetSdk ' . $project->manifest['android']['target_sdk'] . ')');
        $cmake = $sdk !== null && is_dir(Fs::join($sdk, 'cmake/3.22.1'));
        $healthy = $healthy && $cmake;
        Tools::check('CMake', $cmake, '3.22.1');
        $adb = $sdk !== null && is_file(Fs::join($sdk, 'platform-tools/adb'));
        $healthy = $healthy && $adb;
        Tools::check('ADB', $adb, 'Android platform-tools');
        $phpVersion = (string) $runtime->release['php_version'];
        $installLater = self::androidRuntimeRows($runtime->root, $phpVersion);
        $engine = self::engineCheck($nativeHome, 'compiled by CMake with the app');
        $healthy = $healthy && $engine;
        $other = $installLater === [] ? null : self::otherBuildOfSeries($runtime, $installLater);
        if ($other !== null) {
            echo "\nPHP " . $phpVersion . ' (' . $runtime->id . ') is the Android runtime this PAM pins, but ' . Fs::display(dirname($runtime->root))
                . ' holds ' . $other . " instead (a newer PAM release installed it): run `pam self-update`, then `pam mobile runtime:install`.\n";
        } elseif ($installLater !== []) {
            echo "\nThe PHP " . $phpVersion . ' runtime for ' . implode(', ', $installLater)
                . " is not installed yet: `pam mobile build` installs it, or run `pam mobile doctor --fix` to install it now.\n";
        }
        if (!$healthy) {
            throw new Failure('Pam Native doctor found blocking Android requirements');
        }
        echo "\nPam Native is ready to build Android applications.\n";
        if (!$iosReady && $iosMinimumBlocks) {
            throw new Failure('Pam Native doctor found an iOS minimum below what the installed plugins require');
        }

        return 0;
    }

    /**
     * One row per Android ABI for the PHP runtime. A missing runtime does not
     * block: `pam mobile build` (and `doctor --fix`) download it, verified,
     * before they compile. Returns the ABIs still to install.
     *
     * @return list<string>
     */
    public static function androidRuntimeRows(string $runtimeRoot, string $phpVersion): array
    {
        $missing = [];
        foreach (Runtime::ABIS as [$abi]) {
            $label = 'PHP ' . $phpVersion . ' runtime (' . $abi . ')';
            if (Runtime::readyAt($runtimeRoot, $abi)) {
                Tools::check($label, true, Fs::display(Fs::join($runtimeRoot, $abi)));
                continue;
            }
            Tools::auto($label, 'installed by pam mobile build');
            $missing[] = $abi;
        }

        return $missing;
    }

    /**
     * The newest runtime build of the pinned PHP series that is newer than
     * the pinned one (8.5.14-r1 beside a pinned 8.5.13-r1) and ready for
     * every ABI in `$abis`: what an older PAM is left with after an earlier
     * Pam Native downloaded the runtime of a newer PAM release.
     *
     * @param list<string> $abis
     */
    private static function otherBuildOfSeries(Runtime $runtime, array $abis): ?string
    {
        $pinned = self::runtimeBuild($runtime->id);
        $parent = dirname($runtime->root);
        $found = null;
        foreach (is_dir($parent) ? (scandir($parent) ?: []) : [] as $id) {
            $build = self::runtimeBuild($id);
            if ($pinned === null || $build === null || $build[0] !== $pinned[0] || self::compareBuilds($build, $pinned) <= 0
                || ($found !== null && self::compareBuilds($build, $found) <= 0)) {
                continue;
            }
            if (array_filter($abis, static fn (string $abi): bool => !Runtime::readyAt(Fs::join($parent, $id), $abi)) === []) {
                $found = $build;
            }
        }

        return $found === null ? null : $found[0] . '.' . $found[1] . '-r' . $found[2];
    }

    /** `8.5.13-r1` as [series, patch, revision]. @return array{0: string, 1: int, 2: int}|null */
    private static function runtimeBuild(string $id): ?array
    {
        if (preg_match('/^([0-9]+\.[0-9]+)\.([0-9]+)-r([0-9]+)$/D', $id, $match) !== 1) {
            return null;
        }

        return [$match[1], (int) $match[2], (int) $match[3]];
    }

    /**
     * @param array{0: string, 1: int, 2: int} $left
     * @param array{0: string, 1: int, 2: int} $right
     */
    private static function compareBuilds(array $left, array $right): int
    {
        return [$left[1], $left[2]] <=> [$right[1], $right[2]];
    }

    /** `android_sdk`: ANDROID_HOME, ANDROID_SDK_ROOT, then ~/Android/Sdk. */
    public static function androidSdk(?string &$error = null): ?string
    {
        foreach (['ANDROID_HOME', 'ANDROID_SDK_ROOT'] as $name) {
            $path = getenv($name);
            if (is_string($path) && $path !== '' && is_dir($path)) {
                $resolved = Fs::canonicalize($path, $reason);
                if ($resolved === null) {
                    $error = 'cannot resolve ' . Fs::display($path) . ': ' . $reason;
                }
                return $resolved;
            }
        }
        $home = getenv('HOME');
        if (is_string($home)) {
            $candidate = Fs::join($home, 'Android/Sdk');
            if (is_dir($candidate)) {
                $resolved = Fs::canonicalize($candidate, $reason);
                if ($resolved === null) {
                    $error = 'cannot resolve Android SDK: ' . $reason;
                }
                return $resolved;
            }
        }
        $error = 'Android SDK not found; set ANDROID_HOME';

        return null;
    }

    /**
     * The `ios.minimumVersion` row: it must meet the highest iOS minimum of
     * the installed plugins. Only iOS work needs it, so the other checks go
     * on, and `doctor --fix` raises it (#785).
     */
    private static function iosMinimumCheck(Project $project): bool
    {
        $minimum = $project->manifest['ios']['minimum_version'];
        $requirement = $project->iosPluginRequirement();
        Tools::check(
            'iOS minimum version',
            $requirement === null,
            $requirement === null
                ? $minimum . ', meets every installed plugin'
                : Project::iosRequirementText($requirement, $minimum) . '; run `pam mobile doctor --fix` to raise it',
        );

        return $requirement === null;
    }

    /** The C engine sources the build compiles; their fingerprint, or what is missing. */
    private static function engineCheck(string $nativeHome, string $how): bool
    {
        $fingerprint = Engine::sourceFingerprint($nativeHome);
        $ready = $fingerprint !== null && Engine::protocolFingerprint($nativeHome) !== null;
        Tools::check(
            'Native engine sources',
            $ready,
            $ready ? 'engine ' . $fingerprint . ', ' . $how : 'missing under ' . Fs::display(Fs::join($nativeHome, 'engine')),
        );

        return $ready;
    }

    public static function iosDoctor(string $path): int
    {
        $project = Project::load($path);
        $runtime = Runtime::resolve($project->manifest, Runtime::pamHome());
        $macos = PHP_OS_FAMILY === 'Darwin';
        $healthy = $macos;
        echo "Pam Native iOS doctor\n\n";
        Tools::check('macOS host', $macos, $macos ? 'macos' : strtolower(PHP_OS_FAMILY));
        $xcode = Tools::succeeds('xcodebuild', ['-version']);
        $healthy = $healthy && $xcode;
        Tools::check('Xcode', $xcode, Tools::version('xcodebuild', ['-version']));
        $simctl = Tools::succeeds('xcrun', ['--find', 'simctl']);
        $healthy = $healthy && $simctl;
        Tools::check('Xcode command line tools', $simctl, Tools::version('xcrun', ['--find', 'simctl']));
        $cacheRoot = self::appleEngineCacheRoot();
        $cached = $cacheRoot === null ? null : Fs::join(Fs::join($cacheRoot, 'ios-runtime'), $runtime->id);
        if ($cached !== null && !self::applePhpReady($cached)) {
            $cached = null;
        }
        if (self::applePhpReady($runtime->iosRoot)) {
            $detail = Fs::display($runtime->iosRoot);
        } elseif ($cached !== null) {
            $detail = Fs::display($cached);
        } else {
            $detail = 'downloaded on the first ios:prepare (' . self::iosRuntimeSource(Runtime::pamHome(), $runtime->id)[0] . ')';
        }
        Tools::check('PHP ' . $runtime->release['php_version'] . ' iOS runtime', true, $detail);
        $engine = self::engineCheck(Runtime::nativeHome(), 'prebuilt for this fingerprint or built with scripts/build-ios-engine.sh');
        $healthy = $healthy && $engine;
        $healthy = self::iosMinimumCheck($project) && $healthy;
        if (!$healthy) {
            throw new Failure('Pam Native doctor found blocking iOS requirements');
        }
        echo "\nPam Native is ready to build iOS applications.\n";

        return 0;
    }

    private static function applePhpReady(string $root): bool
    {
        return is_file(Fs::join($root, 'PamPhp.xcframework/Info.plist')) && is_file(Fs::join($root, 'runtime.json'));
    }

    /** `apple_engine_cache_root`, or null when HOME is unset. */
    public static function appleEngineCacheRoot(): ?string
    {
        $configured = getenv('PAM_NATIVE_ENGINE_CACHE');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        $cache = getenv('XDG_CACHE_HOME');
        if (is_string($cache) && $cache !== '' && str_starts_with($cache, '/')) {
            return Fs::join($cache, 'pam-native/engines');
        }
        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            return null;
        }

        return Fs::join($home, PHP_OS_FAMILY === 'Darwin' ? 'Library/Caches/pam-native/engines' : '.cache/pam-native/engines');
    }

    /**
     * URL and pinned sha256 of the iOS PHP runtime: from ios-runtimes.json,
     * else the release asset (verified by its published .sha256).
     *
     * @return array{0: string, 1: ?string}
     */
    public static function iosRuntimeSource(string $pamHome, string $runtimeId): array
    {
        $text = Fs::readToString(Fs::join($pamHome, 'runtime/ios-runtimes.json'));
        if ($text !== null) {
            try {
                $manifest = Deserializer::fromStr($text, Type::value());
            } catch (JsonError) {
                $manifest = null;
            }
            $entry = self::member(self::member($manifest, 'runtimes'), $runtimeId);
            $url = self::member($entry, 'url');
            $sha256 = self::member($entry, 'sha256');
            if (is_string($url) && is_string($sha256) && strlen($sha256) === 64 && preg_match('/^[0-9A-Fa-f]+$/D', $sha256) === 1) {
                return [$url, strtolower($sha256)];
            }
        }
        $base = getenv('PAM_IOS_RUNTIME_BASE_URL');
        if (!is_string($base)) {
            $base = 'https://github.com/push-in/pam/releases/download/runtime-ios-' . $runtimeId;
        }

        return [rtrim($base, '/') . '/pam-ios-runtime-' . $runtimeId . '.tar.gz', null];
    }

    /** `Value::get(key)` on an object. */
    public static function member(mixed $value, string $key): mixed
    {
        return $value instanceof JsonObject && $value->has($key) ? $value->get($key) : null;
    }

    public static function sign(string $path): int
    {
        $project = Project::load($path);
        $missing = [];
        foreach (['PAM_ANDROID_KEYSTORE', 'PAM_ANDROID_KEY_ALIAS', 'PAM_ANDROID_KEYSTORE_PASSWORD', 'PAM_ANDROID_KEY_PASSWORD'] as $name) {
            $value = getenv($name);
            if (!is_string($value) || $value === '') {
                $missing[] = $name;
            }
        }
        if ($missing !== []) {
            echo 'Android release signing is not configured for ' . $project->manifest['name'] . '. Set: ' . implode(', ', $missing)
                . ". PAM never writes signing passwords into the project.\n";
            return 1;
        }
        $keystore = (string) getenv('PAM_ANDROID_KEYSTORE');
        if (!is_file($keystore)) {
            echo 'Android keystore does not exist: ' . Fs::display($keystore) . "\n";
            return 1;
        }
        echo 'Android release signing is configured for ' . $project->manifest['name'] . ".\n";

        return 0;
    }

    public static function iosSign(string $path): int
    {
        Project::load($path);
        $team = getenv('PAM_IOS_DEVELOPMENT_TEAM');
        if (!is_string($team) || preg_match('//u', $team) !== 1) {
            echo "PAM_IOS_DEVELOPMENT_TEAM is required for an iOS release\n";
            return 1;
        }
        if (strlen($team) !== 10 || preg_match('/^[A-Za-z0-9]+$/D', $team) !== 1) {
            echo "PAM_IOS_DEVELOPMENT_TEAM must be a 10-character Apple team ID\n";
            return 1;
        }
        $options = getenv('PAM_IOS_EXPORT_OPTIONS_PLIST');
        if (!is_string($options)) {
            echo "PAM_IOS_EXPORT_OPTIONS_PLIST must point to release export options\n";
            return 1;
        }
        if (!is_file($options)) {
            echo 'iOS export options do not exist: ' . Fs::display($options) . "\n";
            return 1;
        }
        echo 'iOS release signing is configured for team ' . $team . ' with ' . Fs::display($options) . ".\n";

        return 0;
    }

    public static function runtimeList(string $path): int
    {
        $project = Project::load($path);
        $pamHome = Runtime::pamHome();
        $catalog = Runtime::catalog($pamHome);
        echo "Pam Native PHP runtimes\n\n";
        foreach ($catalog['channels'] as [$series, $id]) {
            $release = Runtime::lookup($catalog['releases'], $id)
                ?? throw new Failure('runtime catalog points to missing release ' . $id);
            $installed = true;
            foreach (Runtime::ABIS as [$abi]) {
                $installed = $installed && Runtime::readyAt(Fs::join(Fs::join($pamHome, 'runtime/android'), $id), $abi);
            }
            echo ($series === $project->manifest['runtime']['php'] ? '*' : ' ') . ' PHP ' . $release['php_version']
                . ' · ' . $id . ' · ' . ($installed ? 'installed' : 'not built') . "\n";
        }

        return 0;
    }

    public static function runtimeInfo(string $path): int
    {
        $project = Project::load($path);
        $runtime = Runtime::resolve($project->manifest, Runtime::pamHome());
        $release = $runtime->release;
        echo "Pam Native runtime\n\n";
        echo 'PHP:          ' . $release['php_version'] . "\n";
        echo 'Runtime:      ' . $runtime->id . "\n";
        echo 'Revision:     ' . $release['runtime_revision'] . "\n";
        echo 'Android API:  ' . $release['android_api'] . "\n";
        echo 'NDK:          ' . $release['ndk_version'] . "\n";
        echo 'Extensions:   ' . implode(', ', $release['extensions']) . "\n";
        echo 'Location:     ' . Fs::display($runtime->root) . "\n";

        return 0;
    }

    public static function pluginList(string $path): int
    {
        $project = Project::load($path);
        if ($project->plugins === []) {
            echo "No Pam Native Composer plugins are installed.\n";
            return 0;
        }
        echo 'Pam Native plugins · protocol ' . Plugin::PROTOCOL_VERSION . ' · SDK ' . Protocol::SDK_VERSION . "\n\n";
        foreach ($project->plugins as $plugin) {
            $provider = $plugin->manifest['php']['provider'];
            echo $plugin->package . ' ' . ($plugin->packageVersion === '' ? 'unknown' : $plugin->packageVersion)
                . ' · ' . count($plugin->manifest['modules']) . ' module(s) · ' . count($plugin->manifest['views']) . ' view(s)'
                . ($provider === null ? '' : ' · provider ' . $provider) . "\n";
            echo '  ' . Fs::display($plugin->descriptor) . "\n";
        }

        return 0;
    }

    /**
     * `plugin:harness [path]`: the Android and iOS harness of a plugin package
     * (its own descriptor) or of an application (its installed plugins).
     */
    public static function pluginHarness(string $path): int
    {
        $nativeHome = Runtime::nativeHome();
        if (is_file(Fs::join($path, Project::MANIFEST_NAME))) {
            $project = Project::load($path);
            $project->requireIosPluginMinimum();
            [$root, $plugins, $iosMinimum, $subject, $ownTests] = [$project->root, $project->plugins, $project->manifest['ios']['minimum_version'], $project->manifest['name'], false];
        } else {
            $plugin = Plugin::fromPackage($path);
            [$root, $plugins, $iosMinimum, $subject, $ownTests] = [$plugin->root, [$plugin], $plugin->manifest['ios']['minimum_version'], $plugin->package, true];
        }
        $modules = PluginHarness::write($plugins, $root, $iosMinimum, $nativeHome, $ownTests);
        $installed = is_file(Fs::join($root, 'vendor/composer/installed.json')) ? Plugin::installedPamNativeVersion($root) : 'not installed by Composer';
        $directory = Fs::join($root, PluginHarness::DIRECTORY);
        echo 'Pam Native plugin harness for ' . $subject . "\n";
        echo '  SDK: ' . Fs::display($nativeHome) . ' (pushinbr/pam-native ' . $installed . ")\n";
        echo '  Android: ' . ($modules === [] ? 'no plugin has an Android payload' : implode(', ', $modules)) . "\n";
        echo '    ' . Fs::display(Fs::join($nativeHome, 'android/gradlew')) . ' -p ' . Fs::display(Fs::join($directory, 'android')) . " harnessAssemble harnessTest harnessLint\n";
        echo "  iOS (macOS):\n";
        echo '    cd ' . Fs::display(Fs::join($directory, PluginHarness::IOS_DIRECTORY)) . " && xcodebuild -scheme PamNativeHarness -destination 'generic/platform=iOS Simulator' CODE_SIGNING_ALLOWED=NO build\n";

        return 0;
    }

    public static function pluginDoctor(string $path): int
    {
        $project = Project::load($path);
        echo "Pam Native plugin doctor\n\n";
        $metadata = Fs::join($project->root, 'vendor/composer/installed.json');
        Tools::check(
            'Composer metadata',
            is_file($metadata),
            is_file($metadata) ? Fs::display($metadata) : 'not generated; no Composer plugins can be discovered',
        );
        Tools::check('Plugin protocol', true, 'version ' . Plugin::PROTOCOL_VERSION);
        Tools::check('Installed plugins', true, (string) count($project->plugins));
        $errors = self::pluginLockErrors($project);
        Tools::check(
            'Composer plugin lock',
            $errors === [],
            $errors === [] ? 'every plugin is pinned by name and exact version' : implode('; ', $errors),
        );
        foreach ($project->plugins as $plugin) {
            Tools::check(
                $plugin->package,
                true,
                ($plugin->packageVersion === '' ? 'unknown' : $plugin->packageVersion) . ' · descriptor ' . substr($plugin->descriptorDigest, 0, 16)
                    . self::pluginOptionsSummary($plugin, $project->manifest),
            );
        }
        if ($errors === []) {
            echo "\nAll discovered plugins are compatible, independent, locked, and safe to autolink.\n";
            return 0;
        }
        echo "\nPlugin certification failed; regenerate and commit composer.lock.\n";

        return 1;
    }

    /** ` · options: a (on), b (off) · set in plugins.<configKey>` for a plugin with options (ADR 0022). */
    private static function pluginOptionsSummary(Plugin $plugin, array $app): string
    {
        $options = $plugin->manifest['options'];
        if ($options === null) {
            return '';
        }
        $enabled = $plugin->enabledOptions($app);
        $states = array_map(
            static fn (array $flag): string => $flag[0] . (in_array($flag[0], $enabled, true) ? ' (on)' : ' (off)'),
            $options['flags'],
        );
        // Field values stay out of the output: one can be an API key.
        $config = null;
        foreach ($app['plugins'] as [$key, $value]) {
            if ($key === $options['config_key']) {
                $config = $value;
            }
        }
        foreach ($options['fields'] as [$name, $field]) {
            $states[] = $name . match (true) {
                $config instanceof JsonObject && $config->has($name) => ' (set)',
                $field['default'] !== null => ' (default)',
                default => ' (not set)',
            };
        }

        return ' · options: ' . implode(', ', $states) . ' · set in plugins.' . $options['config_key'];
    }

    /** @return list<string> */
    private static function pluginLockErrors(Project $project): array
    {
        $path = Fs::join($project->root, 'composer.lock');
        $bytes = Fs::read($path, $error);
        if ($bytes === null) {
            throw new Failure('cannot read ' . Fs::display($path) . ': ' . $error);
        }
        if (strlen($bytes) > 16 * 1024 * 1024) {
            throw new Failure('composer.lock exceeds the 16 MiB certification limit');
        }
        try {
            $document = Deserializer::fromSlice($bytes, Type::value());
        } catch (JsonError $error) {
            throw new Failure('invalid ' . Fs::display($path) . ': ' . $error->getMessage());
        }
        $locked = [];
        foreach (['packages', 'packages-dev'] as $key) {
            $packages = self::member($document, $key);
            if (!is_array($packages)) {
                continue;
            }
            foreach ($packages as $package) {
                $name = self::member($package, 'name');
                $version = self::member($package, 'version');
                if (is_string($name) && is_string($version)) {
                    $locked["\0" . $name] = $version;
                }
            }
        }
        $errors = [];
        foreach ($project->plugins as $plugin) {
            $version = $locked["\0" . $plugin->package] ?? null;
            if ($version === null) {
                $errors[] = $plugin->package . ' is absent from composer.lock';
            } elseif ($version !== $plugin->packageVersion) {
                $errors[] = $plugin->package . ' installed ' . $plugin->packageVersion . ' but lock pins ' . $version;
            }
            if ($plugin->packageVersion === '' || str_starts_with($plugin->packageVersion, 'dev-') || str_ends_with($plugin->packageVersion, '-dev')) {
                $errors[] = $plugin->package . ' does not use an immutable release version';
            }
        }

        return $errors;
    }

    /**
     * The Java row: the JDK Gradle will use (JAVA_HOME first, then the PATH)
     * and where it came from. A JAVA_HOME without bin/java is a warning, and
     * the PATH is checked instead.
     */
    public static function javaCheck(): bool
    {
        $java = Tools::java();
        if ($java['invalid'] !== null) {
            Tools::warn('JAVA_HOME', Fs::display($java['invalid']) . ' has no bin/java; Gradle will refuse it');
        }
        $version = Tools::version($java['command'], ['-version']);
        $major = Tools::javaMajorVersion($version);
        $found = Tools::commandExists($java['command']);
        $ready = $found && $major !== null && $major >= 17;
        $firstLine = (string) (preg_split('/\r?\n/', $version)[0] ?? '');
        Tools::check('Java 17+', $ready, $found ? $firstLine . ' (' . $java['source'] . ')' : $version);

        return $ready;
    }
}
