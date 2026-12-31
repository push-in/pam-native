<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Commands;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\Type;
use Pam\Native\Cli\Json\Writer;
use Pam\Native\Cli\Project\AndroidHost;
use Pam\Native\Cli\Project\AppleHost;
use Pam\Native\Cli\Project\ApplePlist;
use Pam\Native\Cli\Project\Bundle;
use Pam\Native\Cli\Project\Project;
use Pam\Native\Cli\Project\Tools;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/**
 * iOS and tvOS commands: `ios:prepare`, `tvos:prepare`, `ios:build`,
 * `tvos:build`, `ios:run`, `tvos:run`, `ios:package` and the simulator
 * commands (`ios:devices`, `ios:logs`, `ios:screenshot`, `ios:devtools`,
 * `ios:diagnostics`). Builds and packages need macOS with Xcode; the
 * simulator commands go through `xcrun simctl`.
 */
final class Apple
{
    public static function prepare(string $path, string $os): int
    {
        $project = Project::load($path);
        $workspace = AppleHost::prepare($project, $os);
        echo 'Prepared ' . $project->manifest['name'] . ' for ' . AppleHost::osName($os) . ' at ' . Fs::display($workspace) . "\n";

        return 0;
    }

    /** `build_apple`: the simulator app, preserved in `dist/`. */
    public static function build(string $path, string $os, bool $release = false): int
    {
        $project = Project::load($path);
        $destination = self::withCleanup($project->root, static function () use ($project, $os, $release): string {
            $app = self::buildIntermediate($project->root, $release, $os);
            $output = Fs::join($project->root, 'dist');
            $error = Fs::makeDirAll($output);
            if ($error !== null) {
                throw new Failure('cannot create ' . Fs::display($output) . ': ' . $error);
            }
            $destination = Fs::join($output, AndroidBuild::artifactStem($project) . '-' . $project->manifest['version_name'] . '-' . $os . '-' . ($release ? 'release' : 'debug') . '.app');
            clearstatcache();
            if (file_exists($destination)) {
                $error = Fs::removeDirAll($destination);
                if ($error !== null) {
                    throw new Failure('cannot replace ' . Fs::display($destination) . ': ' . $error);
                }
            }
            AndroidHost::copyTree($app, $destination, []);

            return $destination;
        });
        echo 'Built ' . AndroidBuild::shownPath($destination) . "\n";

        return 0;
    }

    /** `build_apple_intermediate`: xcodebuild for the generic simulator. */
    public static function buildIntermediate(string $projectPath, bool $release, string $os): string
    {
        Bundle::$releaseStaging = $release;
        if (PHP_OS_FAMILY !== 'Darwin') {
            throw new Failure(AppleHost::osName($os) . ' builds require macOS with Xcode');
        }
        $project = Project::load($projectPath);
        $workspace = AppleHost::prepare($project, $os);
        $configuration = $release ? 'Release' : 'Debug';
        $derived = Fs::join($workspace, 'DerivedData');
        $status = Process::status('xcodebuild', [
            ...self::xcodebuildArguments($os, $configuration, $derived, self::simulatorArchs($workspace)),
        ], false, $workspace);
        if (is_string($status)) {
            throw new Failure('cannot start xcodebuild: ' . $status);
        }
        if ($status !== 0) {
            throw new Failure('xcodebuild exited with ' . Rust::exitStatus($status));
        }
        $app = Fs::join(Fs::join(Fs::join($derived, 'Build/Products'), $configuration . '-' . self::simulatorSdk($os)), AppleHost::productName($project->manifest['name'], AppleHost::applicationId($project->manifest)) . '.app');
        if (!is_dir($app)) {
            throw new Failure('Xcode did not produce ' . Fs::display($app));
        }

        return $app;
    }

    /**
     * The simulator build command line (after `xcodebuild`). Code coverage
     * is off: the project has no shared scheme, and a `build` with the scheme
     * Xcode creates takes the coverage of its test action (`-profile-generate`
     * in every Swift module). The build settings turn it off for Swift, Clang
     * and the link; `-enableCodeCoverage NO` would too, but `xcodebuild build`
     * refuses it ("only supported when testing").
     *
     * @return list<string>
     */
    public static function xcodebuildArguments(string $os, string $configuration, string $derived, ?string $archs): array
    {
        return [
            '-project', 'PamNativeApp.xcodeproj', '-scheme', 'PamNativeApp', '-configuration', $configuration,
            '-destination', $os === 'ios' ? 'generic/platform=iOS Simulator' : 'generic/platform=tvOS Simulator',
            '-derivedDataPath', $derived, ...($archs === null ? [] : [$archs]), 'CODE_SIGNING_ALLOWED=NO', 'ENABLE_CODE_COVERAGE=NO', 'CLANG_COVERAGE_MAPPING=NO', 'build',
        ];
    }

    /** The release archive and export command lines (after `xcodebuild`). @return array{0: list<string>, 1: list<string>} */
    public static function packageArguments(string $archive, string $export, string $team, string $exportOptions): array
    {
        return [
            ['-project', 'PamNativeApp.xcodeproj', '-scheme', 'PamNativeApp', '-configuration', 'Release', '-destination', 'generic/platform=iOS',
                '-archivePath', $archive, 'DEVELOPMENT_TEAM=' . $team, '-allowProvisioningUpdates', 'archive'],
            ['-exportArchive', '-archivePath', $archive, '-exportPath', $export, '-exportOptionsPlist', $exportOptions, '-allowProvisioningUpdates'],
        ];
    }

    private static function simulatorSdk(string $os): string
    {
        return $os === 'ios' ? 'iphonesimulator' : 'appletvsimulator';
    }

    /**
     * `simulator_archs`: `ARCHS=…` limited to the simulator architectures the
     * PHP runtime ships, or null when they cannot be read.
     */
    public static function simulatorArchs(string $workspace): ?string
    {
        try {
            $info = ApplePlist::read(Fs::join($workspace, 'Runtime/PamPhp.xcframework/Info.plist'));
        } catch (Failure) {
            return null;
        }
        $libraries = $info instanceof JsonObject ? $info->get('AvailableLibraries') : null;
        if (!is_array($libraries)) {
            return null;
        }
        foreach ($libraries as $library) {
            if ($library instanceof JsonObject && $library->get('SupportedPlatformVariant') === 'simulator') {
                $architectures = $library->get('SupportedArchitectures');
                if (!is_array($architectures)) {
                    return null;
                }
                $archs = implode(' ', array_values(array_filter($architectures, is_string(...))));

                return $archs === '' ? null : 'ARCHS=' . $archs;
            }
        }

        return null;
    }

    public static function run(string $path, string $os): int
    {
        $project = Project::load($path);

        return self::withCleanup($project->root, static function () use ($project, $os): int {
            $simulator = self::bootedSimulator($os);
            $app = self::buildIntermediate($project->root, false, $os);
            self::installAndLaunch($project, $simulator, $app);

            return 0;
        });
    }

    /** `booted_simulator`: the first booted simulator of `$os`. */
    public static function bootedSimulator(string $os): string
    {
        $name = AppleHost::osName($os);
        $output = Process::output('xcrun', ['simctl', 'list', 'devices', 'booted', '--json']);
        if (is_string($output)) {
            throw new Failure('cannot query ' . $name . ' simulators: ' . $output);
        }
        if ($output['status'] !== 0) {
            throw new Failure('cannot query booted ' . $name . ' simulators');
        }
        try {
            $value = Deserializer::fromSlice($output['stdout'], Type::value());
        } catch (JsonError $error) {
            throw new Failure('invalid simctl response: ' . $error->getMessage());
        }
        $devices = $value instanceof JsonObject ? $value->get('devices') : null;
        if ($devices instanceof JsonObject) {
            foreach ($devices->pairs as [$runtime, $list]) {
                if (!str_contains($runtime, '.SimRuntime.' . $name . '-') || !is_array($list)) {
                    continue;
                }
                foreach ($list as $device) {
                    $udid = $device instanceof JsonObject ? $device->get('udid') : null;
                    if (is_string($udid)) {
                        return $udid;
                    }
                }
            }
        }
        throw new Failure('no booted ' . $name . ' simulator; open Simulator or run `xcrun simctl boot <udid>`');
    }

    public static function installAndLaunch(Project $project, string $simulator, string $app): void
    {
        $applicationId = AppleHost::applicationId($project->manifest);
        AndroidBuild::commandStatus('xcrun', ['simctl', 'install', $simulator, Rust::lossy($app)]);
        AndroidBuild::commandStatus('xcrun', ['simctl', 'launch', $simulator, $applicationId]);
        echo 'Started ' . $applicationId . ' on ' . $simulator . "\n";
    }

    /** `with_ios_build_cleanup`. */
    public static function withCleanup(string $root, \Closure $operation): mixed
    {
        return AndroidBuild::cleanupAfter($operation, static fn () => self::cleanDevArtifacts($root), 'iOS');
    }

    /** `clean_ios_dev_artifacts`. */
    public static function cleanDevArtifacts(string $root): void
    {
        AndroidBuild::cleanPaths($root, [
            Fs::join($root, '.pam-native/ios/App/DerivedData'),
            Fs::join($root, '.pam-native/ios/App/build'),
            Fs::join($root, '.pam-native/tvos/App/DerivedData'),
            Fs::join($root, '.pam-native/tvos/App/build'),
            Fs::join($root, '.pam-native/ios/HotReloadBundle'),
        ]);
    }

    public static function devices(string $path): int
    {
        Project::load($path);
        AndroidBuild::commandStatus('xcrun', ['simctl', 'list', 'devices', 'available']);

        return 0;
    }

    public static function logs(string $path): int
    {
        $project = Project::load($path);
        $simulator = self::bootedSimulator('ios');
        $product = AppleHost::productName($project->manifest['name'], AppleHost::applicationId($project->manifest));
        AndroidBuild::commandStatus('xcrun', ['simctl', 'spawn', $simulator, 'log', 'stream', '--level', 'debug', '--predicate', 'process == ' . Rust::debug($product)]);

        return 0;
    }

    public static function screenshot(array $options): int
    {
        $project = Project::load($options['project']);
        $simulator = self::bootedSimulator('ios');
        $directory = Fs::join($project->root, '.pam-native/screenshots');
        $error = Fs::makeDirAll($directory);
        if ($error !== null) {
            throw new Failure('cannot create temporary screenshot directory ' . Fs::display($directory) . ': ' . $error);
        }
        $temporary = Fs::join($directory, 'capture-' . getmypid() . '.png');
        $status = Process::status('xcrun', ['simctl', 'io', $simulator, 'screenshot', $temporary]);
        if (is_string($status)) {
            throw new Failure('cannot capture iOS screenshot: ' . $status);
        }
        if ($status !== 0) {
            Fs::removeFile($temporary);
            throw new Failure('iOS screenshot failed with ' . Rust::exitStatus($status));
        }
        $bytes = Fs::read($temporary, $error);
        Fs::removeFile($temporary);
        if ($bytes === null) {
            throw new Failure('cannot read ' . Fs::display($temporary) . ': ' . $error);
        }
        $path = AndroidBuild::writeScreenshot($project->root, $options['output'], $bytes, $options['force']);
        echo 'Captured iOS screenshot at ' . Fs::display($path) . "\n";

        return 0;
    }

    public static function devtools(string $path): int
    {
        [, $manifest] = Project::loadManifest($path);
        $simulator = self::bootedSimulator('ios');
        $applicationId = AppleHost::applicationId($manifest);
        AndroidBuild::commandStatus('xcrun', ['simctl', 'openurl', $simulator, AppleHost::diagnosticsScheme($applicationId) . '://devtools']);
        echo 'Toggled Pam Native DevTools in ' . $applicationId . "\n";

        return 0;
    }

    /** `capture_ios_diagnostics`: the snapshot the debug app writes to its caches. */
    public static function diagnostics(string $path): int
    {
        [$root, $manifest] = Project::loadManifest($path);
        $simulator = self::bootedSimulator('ios');
        $requestId = AndroidBuild::diagnosticRequestId($root);
        $applicationId = AppleHost::applicationId($manifest);
        AndroidBuild::commandStatus('xcrun', ['simctl', 'openurl', $simulator, AppleHost::diagnosticsScheme($applicationId) . '://diagnostics/' . $requestId]);
        $container = Process::output('xcrun', ['simctl', 'get_app_container', $simulator, $applicationId, 'data']);
        if (is_string($container)) {
            throw new Failure('cannot locate the iOS application container: ' . $container);
        }
        if ($container['status'] !== 0) {
            throw new Failure($applicationId . ' is not installed on the booted simulator; start it with `pam dev` first');
        }
        if (preg_match('//u', $container['stdout']) !== 1) {
            throw new Failure('simctl returned a non-UTF-8 application container path');
        }
        $directory = Tools::trim($container['stdout']);
        if (!str_starts_with($directory, '/') || !is_dir($directory)) {
            throw new Failure('simctl returned an invalid application container path');
        }
        $file = Fs::join(Fs::join($directory, 'Library/Caches'), 'pam-diagnostics-' . $requestId . '.json');
        $snapshot = null;
        for ($attempt = 0; $attempt < 200; $attempt++) {
            clearstatcache();
            $stat = @lstat($file);
            if ($stat === false) {
                if (Fs::errno($file) !== 2) {
                    throw new Failure('cannot inspect iOS Native diagnostics: ' . Fs::errorText($file));
                }
                usleep(50_000);
                continue;
            }
            $regular = ($stat['mode'] & 0170000) === 0100000;
            if ($regular && $stat['size'] <= 64 * 1024) {
                $snapshot = Fs::read($file, $error);
                if ($snapshot === null) {
                    throw new Failure('cannot read iOS Native diagnostics: ' . $error);
                }
                break;
            }
            if ($stat['size'] > 64 * 1024) {
                Fs::removeFile($file);
                throw new Failure('Native diagnostic snapshot exceeds 64 KiB');
            }
            throw new Failure('iOS Native diagnostic path is not a regular file');
        }
        Fs::removeFile($file);
        if ($snapshot === null) {
            throw new Failure('iOS Native diagnostic snapshot was not published; restart the debug app and retry');
        }
        $value = AndroidBuild::decodeSnapshot($snapshot);
        if (AndroidBuild::asU64($value->get('platformCode')) !== 2) {
            throw new Failure('Native diagnostic snapshot does not identify the iOS platform');
        }
        echo Writer::pretty($value) . "\n";

        return 0;
    }

    /** `validate_ios_signing`. @return array{0: string, 1: string} team and export options */
    private static function signing(): array
    {
        $team = getenv('PAM_IOS_DEVELOPMENT_TEAM');
        if (!is_string($team) || preg_match('//u', $team) !== 1) {
            throw new Failure('PAM_IOS_DEVELOPMENT_TEAM is required for an iOS release');
        }
        if (strlen($team) !== 10 || preg_match('/^[A-Za-z0-9]+$/D', $team) !== 1) {
            throw new Failure('PAM_IOS_DEVELOPMENT_TEAM must be a 10-character Apple team ID');
        }
        $options = getenv('PAM_IOS_EXPORT_OPTIONS_PLIST');
        if (!is_string($options)) {
            throw new Failure('PAM_IOS_EXPORT_OPTIONS_PLIST must point to release export options');
        }
        if (!is_file($options)) {
            throw new Failure('iOS export options do not exist: ' . Fs::display($options));
        }

        return [$team, $options];
    }

    public static function package(string $path): int
    {
        $project = Project::load($path);

        return self::withCleanup($project->root, static fn (): int => self::packageIntermediate($path));
    }

    private static function packageIntermediate(string $path): int
    {
        if (PHP_OS_FAMILY !== 'Darwin') {
            throw new Failure('iOS packaging requires macOS with Xcode');
        }
        $project = Project::load($path);
        [$team, $exportOptions] = self::signing();
        $workspace = AppleHost::prepare($project, 'ios');
        $archive = Fs::join($workspace, 'build/PamNativeApp.xcarchive');
        $export = Fs::join($workspace, 'build/export');
        [$archiveArguments, $exportArguments] = self::packageArguments($archive, $export, $team, $exportOptions);
        $status = Process::status('xcodebuild', $archiveArguments, false, $workspace);
        if (is_string($status)) {
            throw new Failure('cannot archive iOS application: ' . $status);
        }
        if ($status !== 0) {
            throw new Failure('iOS archive failed with ' . Rust::exitStatus($status));
        }
        $status = Process::status('xcodebuild', $exportArguments);
        if (is_string($status)) {
            throw new Failure('cannot export iOS application: ' . $status);
        }
        if ($status !== 0) {
            throw new Failure('iOS export failed with ' . Rust::exitStatus($status));
        }
        $ipa = null;
        foreach (self::filesIn($export) as $file) {
            if (Fs::extension($file) === 'ipa') {
                $ipa = $file;
                break;
            }
        }
        if ($ipa === null) {
            throw new Failure('Xcode did not produce an IPA in ' . Fs::display($export));
        }
        $dist = Fs::join($project->root, 'dist');
        $error = Fs::makeDirAll($dist);
        if ($error !== null) {
            throw new Failure('cannot create ' . Fs::display($dist) . ': ' . $error);
        }
        $product = AppleHost::productName($project->manifest['name'], AppleHost::applicationId($project->manifest));
        $destination = Fs::join($dist, str_replace(' ', '-', strtolower($product)) . '-' . $project->manifest['version_name'] . '-ios.ipa');
        $error = Fs::copy($ipa, $destination);
        if ($error !== null) {
            throw new Failure('cannot copy IPA: ' . $error);
        }
        AndroidBuild::writeChecksum($destination);
        echo 'Packaged ' . Fs::display($destination) . "\n";

        return 0;
    }

    /** `files_in`: every non-directory below `$root`, sorted by relative path. @return list<string> */
    private static function filesIn(string $root): array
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
}
