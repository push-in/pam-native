<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Commands;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\Writer;
use Pam\Native\Cli\Project\Bundle;
use Pam\Native\Cli\Project\Engine;
use Pam\Native\Cli\Project\PageAlignment;
use Pam\Native\Cli\Project\Project;
use Pam\Native\Cli\Project\Runtime;
use Pam\Native\Cli\Project\RuntimeInstall;
use Pam\Native\Cli\Project\Tools;
use Pam\Native\Cli\Project\Validate;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/**
 * Android builds and device commands: `build`, `package`, `run`,
 * `benchmark`, `profile`, `logs`, `devices`, `screenshot`, `devtools`,
 * `diagnostics`, `update:bundle` and `doctor --fix`. Gradle runs through the
 * generated `gradlew`, devices through `adb` on PATH.
 */
final class AndroidBuild
{
    private const int ADB_INSTALL_ATTEMPTS = 12;
    private const int ADB_INSTALL_SERVICE_POLLS = 60;
    private const int ADB_INSTALL_SERVICE_POLL_SECONDS = 2;
    private const int ADB_INSTALL_RECOVERY_SECONDS = 5;
    private const int ADB_LAUNCH_ATTEMPTS = 120;
    private const int ADB_LAUNCH_RETRY_SECONDS = 2;
    private const int MAX_UPDATE_BUNDLE_BYTES = 256 * 1024 * 1024;
    private const int MAX_PROJECT_FILES = 10_000;
    private const int MAX_FILE_BYTES = 8 * 1024 * 1024;
    private const int GRADLE_TAIL_BYTES = 256 * 1024;

    /** `build [project] [--release] [--benchmark] [--abi ...]`. */
    public static function build(array $arguments): int
    {
        $forwarded = [];
        $benchmark = false;
        foreach ($arguments as $argument) {
            if ($argument === '--benchmark') {
                $benchmark = true;
            } else {
                $forwarded[] = $argument;
            }
        }
        $options = Android::parseOptions($forwarded, true);
        if ($benchmark) {
            // Release-optimized (R8, non-debuggable, baseline profile) and
            // debug-signed, installable without the release keystore.
            $options['release'] = true;
        }
        self::buildWith($options, $benchmark);

        return 0;
    }

    public static function package(array $arguments): int
    {
        $options = Android::parseOptions($arguments, true);
        $options['release'] = true;

        return self::packageWith($options);
    }

    /** `package_android`: the signed App Bundle and APK in `dist/`. */
    public static function packageWith(array $options): int
    {
        return self::withCleanup($options['project'], static fn (): int => self::packageIntermediate($options));
    }

    /**
     * The 16 KB page-size check of a built APK or App Bundle (see
     * PageAlignment): a release that ships a library 16 KB devices cannot
     * load stops here, a debug build only reports it, as it reports an
     * archive the check cannot read.
     */
    public static function verifyPageAlignment(string $artifact, bool $release): void
    {
        try {
            $failures = PageAlignment::check($artifact);
        } catch (Failure $failure) {
            if ($release) {
                throw $failure;
            }
            echo 'warning: 16 KB page size not checked: ' . $failure->getMessage() . "\n";

            return;
        }
        if ($failures === []) {
            return;
        }
        $message = PageAlignment::failureMessage($artifact, $failures);
        if ($release) {
            throw new Failure($message);
        }
        echo 'warning: ' . $message . "\n";
    }

    /**
     * `android:page-size <apk|aab|so>...`: every native library and its verdict; exits 1 when one fails.
     *
     * @param list<string> $arguments
     */
    public static function pageSize(array $arguments): int
    {
        if ($arguments === []) {
            throw new Failure('android:page-size requires an APK, an App Bundle or a .so');
        }
        $status = 0;
        foreach ($arguments as $argument) {
            $path = Rust::lossy($argument);
            $failures = PageAlignment::check($path, true);
            if ($failures !== []) {
                echo PageAlignment::failureMessage($path, $failures) . "\n";
                $status = 1;
            }
        }

        return $status;
    }

    /** `build`: the APK, preserved in `dist/` with its checksum. */
    public static function buildWith(array $options, bool $installable): void
    {
        self::deliver($options['project'], static fn (): array => self::buildIntermediate($options, $installable));
    }

    /**
     * Copies the APK `$intermediate` builds to `dist/`, cleans the build
     * artifacts (Gradle's output included) and only then names the copy:
     * the `Built` line points at a file that still exists.
     *
     * @param \Closure(): array{project: Project, path: string, release: bool, installable: bool} $intermediate
     */
    public static function deliver(string $projectPath, \Closure $intermediate): void
    {
        $built = self::withCleanup($projectPath, static fn (): array => self::persist($intermediate()));
        echo 'Built ' . self::shownPath($built['path']) . ' (sha256 ' . $built['sha256'] . ")\n";
    }

    public static function run(array $arguments): int
    {
        $options = Android::parseOptions($arguments, true);
        if ($options['abis'] === Runtime::ABIS) {
            $options['abis'] = [self::connectedAbi()];
        }

        return self::withCleanup($options['project'], static function () use ($options): int {
            $apk = self::buildIntermediate($options, true);
            self::installAndLaunch($apk['project'], $apk['path'], $apk['release']);
            return 0;
        });
    }

    /** `doctor --fix`: installs what Android builds need, then the doctor. */
    public static function repairEnvironment(string $path): void
    {
        RuntimeInstall::repairAndroid($path, Runtime::ABIS);
        $project = Project::load($path);
        $runtime = Runtime::resolve($project->manifest, Runtime::pamHome());
        self::installPackages($project, $runtime, true);
    }

    /**
     * @param array{project: string, abis: list<array{0: string, 1: string}>, release: bool} $options
     * @return array{project: Project, path: string, release: bool, installable: bool}
     */
    public static function buildIntermediate(array $options, bool $installable): array
    {
        $project = Project::load($options['project']);
        Bundle::$releaseStaging = $options['release'];
        if (!$options['release'] && $project->isolatedDebugApplicationId($error) === null) {
            throw new Failure((string) $error);
        }
        $abis = $options['abis'];
        RuntimeInstall::repairAndroid($options['project'], $abis);
        $nativeHome = Runtime::nativeHome();
        $runtime = Runtime::resolve($project->manifest, Runtime::pamHome());
        self::installPackages($project, $runtime, false);
        foreach ($abis as $abi) {
            if (!Runtime::readyAt($runtime->root, $abi[0])) {
                throw new Failure(RuntimeInstall::missingMessage(
                    $runtime->release['php_version'],
                    $abi,
                    ' (expected ' . Fs::display(Fs::join($runtime->root, $abi[0])) . '; '
                        . RuntimeInstall::buildAdvice(Runtime::pamHome(), $project->manifest['runtime']['php'], $abi[0]) . ')',
                ));
            }
        }
        self::requireEngineSources($nativeHome);
        $workspace = Android::prepareWorkspace($project, $nativeHome, $abis);
        $variant = !$options['release'] ? 'debug' : ($installable ? 'benchmark' : 'release');
        $task = !$options['release'] ? 'assembleDebug' : ($installable ? 'assembleBenchmark' : 'assembleRelease');
        $status = self::gradle(Fs::join($workspace, 'gradlew'), [':app:' . $task, '--stacktrace'], $workspace, $project->root);
        if (is_string($status)) {
            throw new Failure('cannot start Gradle: ' . $status);
        }
        if ($status !== 0) {
            throw new Failure('Gradle exited with status ' . Rust::exitStatus($status));
        }
        $outputDirectory = Fs::join(Fs::join($workspace, 'app/build/outputs/apk'), $variant);
        $signed = Fs::join($outputDirectory, 'app-' . $variant . '.apk');
        $unsigned = Fs::join($outputDirectory, 'app-' . $variant . '-unsigned.apk');
        clearstatcache();
        if (is_file($signed)) {
            $apk = $signed;
        } elseif (is_file($unsigned)) {
            $apk = $unsigned;
        } else {
            throw new Failure('Gradle did not produce an APK in ' . Fs::display($outputDirectory)
                . '; if Gradle reported success, its configuration cache may belong to another copy of this project: delete '
                . Fs::display(Fs::join($project->root, '.pam-native')) . ' and build again');
        }
        self::verifyPageAlignment($apk, $options['release']);

        return ['project' => $project, 'path' => $apk, 'release' => $options['release'], 'installable' => $installable];
    }

    /**
     * `persist_built_apk`: `dist/<stem>-<version>-android-<variant>.apk` and its checksum.
     *
     * @param array{project: Project, path: string, release: bool, installable: bool} $built
     * @return array{project: Project, path: string, release: bool, installable: bool, sha256: string}
     */
    private static function persist(array $built): array
    {
        $project = $built['project'];
        $output = Fs::join($project->root, 'dist');
        $error = Fs::makeDirAll($output);
        if ($error !== null) {
            throw new Failure('cannot create ' . Fs::display($output) . ': ' . $error);
        }
        $label = !$built['release'] ? 'debug' : ($built['installable'] ? 'benchmark' : 'release');
        $destination = Fs::join($output, self::artifactStem($project) . '-' . $project->manifest['version_name'] . '-android-' . $label . '.apk');
        $error = Fs::copy($built['path'], $destination);
        if ($error !== null) {
            throw new Failure('cannot copy ' . Fs::display($destination) . ': ' . $error);
        }
        $built['sha256'] = self::writeChecksum($destination);
        $built['path'] = $destination;

        return $built;
    }

    private static function packageIntermediate(array $options): int
    {
        $signing = Project::load($options['project']);
        $error = self::signingError($signing);
        if ($error !== null) {
            throw new Failure($error);
        }
        $built = self::buildIntermediate($options, false);
        $project = $built['project'];
        $workspace = Fs::join($project->root, '.pam-native/android');
        $status = self::gradle(Fs::join($workspace, 'gradlew'), [':app:bundleRelease', '--stacktrace'], $workspace, $project->root);
        if (is_string($status)) {
            throw new Failure('cannot create Android App Bundle: ' . $status);
        }
        if ($status !== 0) {
            throw new Failure('Android App Bundle failed with ' . Rust::exitStatus($status));
        }
        $source = Fs::join($workspace, 'app/build/outputs/bundle/release/app-release.aab');
        clearstatcache();
        if (!is_file($source)) {
            throw new Failure('Gradle did not produce ' . Fs::display($source));
        }
        self::verifyPageAlignment($source, true);
        $output = Fs::join($project->root, 'dist');
        $error = Fs::makeDirAll($output);
        if ($error !== null) {
            throw new Failure('cannot create ' . Fs::display($output) . ': ' . $error);
        }
        $name = self::artifactStem($project);
        $version = $project->manifest['version_name'];
        $destination = Fs::join($output, $name . '-' . $version . '-android.aab');
        $error = Fs::copy($source, $destination);
        if ($error !== null) {
            throw new Failure('cannot copy ' . Fs::display($destination) . ': ' . $error);
        }
        self::writeChecksum($destination);
        $apkDestination = Fs::join($output, $name . '-' . $version . '-android.apk');
        $error = Fs::copy($built['path'], $apkDestination);
        if ($error !== null) {
            throw new Failure('cannot copy ' . Fs::display($apkDestination) . ': ' . $error);
        }
        self::writeChecksum($apkDestination);
        $metadata = JsonObject::sorted([
            ['schemaVersion', 1],
            ['platform', 1],
            ['applicationId', $project->manifest['application_id']],
            ['versionCode', $project->manifest['version_code']],
            ['versionName', $version],
            ['runtime', $project->manifest['runtime']['php']],
            ['artifacts', [Rust::lossy((string) Fs::fileName($destination)), Rust::lossy((string) Fs::fileName($apkDestination))]],
        ]);
        $metadataPath = Fs::join($output, 'android-release.json');
        Fs::writeAtomic($metadataPath, Writer::pretty($metadata) . "\n");
        echo 'Packaged ' . Fs::display($destination) . "\n";
        echo 'Packaged ' . Fs::display($apkDestination) . "\n";
        echo 'Metadata ' . Fs::display($metadataPath) . "\n";

        return 0;
    }

    /** `validate_android_signing`: the error, or null when release signing is configured. */
    public static function signingError(Project $project): ?string
    {
        $missing = [];
        foreach (['PAM_ANDROID_KEYSTORE', 'PAM_ANDROID_KEY_ALIAS', 'PAM_ANDROID_KEYSTORE_PASSWORD', 'PAM_ANDROID_KEY_PASSWORD'] as $name) {
            $value = getenv($name);
            if (!is_string($value) || $value === '') {
                $missing[] = $name;
            }
        }
        if ($missing !== []) {
            return 'Android release signing is not configured for ' . $project->manifest['name'] . '. Set: ' . implode(', ', $missing)
                . '. PAM never writes signing passwords into the project.';
        }
        $keystore = (string) getenv('PAM_ANDROID_KEYSTORE');
        clearstatcache();
        if (!is_file($keystore)) {
            return 'Android keystore does not exist: ' . Fs::display($keystore);
        }

        return null;
    }

    /** `android_artifact_stem`: lowercase ASCII letters and digits, `-` elsewhere, trimmed. */
    public static function artifactStem(Project $project): string
    {
        $stem = '';
        foreach (preg_split('//u', strtolower($project->manifest['name']), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $character) {
            $stem .= preg_match('/^[a-z0-9]$/D', $character) === 1 ? $character : '-';
        }

        return trim($stem, '-');
    }

    /** `write_artifact_checksum`: `<file>.<ext>.sha256` with `<sha256>  <name>`; returns the hex digest. */
    public static function writeChecksum(string $path): string
    {
        $bytes = Fs::read($path, $error);
        if ($bytes === null) {
            throw new Failure('cannot hash ' . Fs::display($path) . ': ' . $error);
        }
        $extension = Fs::extension($path) ?? '';
        $base = $extension === '' ? $path : substr($path, 0, -strlen($extension) - 1);
        $target = $base . '.' . $extension . '.sha256';
        error_clear_last();
        $digest = hash('sha256', $bytes);
        if (is_dir($target) || @file_put_contents($target, $digest . '  ' . Rust::lossy((string) Fs::fileName($path)) . "\n") === false) {
            throw new Failure('cannot write package checksum: ' . (is_dir($target) ? Fs::osError(21) : Fs::lastError($target)));
        }

        return $digest;
    }

    /**
     * A built artifact as the user can reach it: relative to the working
     * directory when it is below it (`dist/app-1.0.0-android-debug.apk`),
     * absolute otherwise.
     */
    public static function shownPath(string $path): string
    {
        $directory = getcwd();
        if ($directory !== false && Fs::startsWith($path, $directory) && !Fs::same($path, $directory)) {
            $relative = array_slice(Fs::components($path), count(Fs::components($directory)));

            return Fs::display(implode('/', array_map(static fn (array $component): string => $component[1], $relative)));
        }

        return Fs::display($path);
    }

    /** `android_gradle_user_home`. */
    private static function gradleUserHome(string $projectRoot): string
    {
        foreach (['PAM_NATIVE_GRADLE_HOME', 'GRADLE_USER_HOME'] as $name) {
            $value = getenv($name);
            if (is_string($value)) {
                return $value;
            }
        }
        $cache = getenv('XDG_CACHE_HOME');
        if (is_string($cache) && str_starts_with($cache, '/')) {
            return Fs::join($cache, 'pam-native/gradle');
        }
        $home = getenv('HOME');
        if (is_string($home) && str_starts_with($home, '/')) {
            return Fs::join($home, '.cache/pam-native/gradle');
        }

        return Fs::join($projectRoot, '.pam-native/gradle-home');
    }

    /**
     * `gradle_status_with_retry`: runs Gradle with its output relayed and
     * retries (three times, 20 s apart and growing) only after a transient
     * repository error.
     */
    private static function gradle(string $gradlew, array $arguments, string $workspace, string $projectRoot): int|string
    {
        $arguments = self::gradleArguments($arguments, $projectRoot);
        for ($attempt = 1; ; $attempt++) {
            $result = Process::relay($gradlew, $arguments, $workspace, ['GRADLE_USER_HOME' => self::gradleUserHome($projectRoot)], self::GRADLE_TAIL_BYTES);
            if (is_string($result)) {
                return $result;
            }
            if ($result['status'] === 0 || $attempt === 4 || !self::transientRepositoryError($result['tail'])) {
                return $result['status'];
            }
            $wait = 20 * $attempt;
            fwrite(STDERR, "Transient repository error (Maven 429 or timeout); retrying Gradle in {$wait} s ({$attempt} of 3).\n");
            sleep($wait);
        }
    }

    /**
     * The Gradle arguments of a build with the configuration cache on. The
     * project's absolute path goes in as `-Ppam.projectRoot`, which
     * `android/app/build.gradle.kts` reads, so the cache entry fingerprints it
     * (Gradle ignores a `-P` the build does not read). A project copied with
     * `cp -a` carries the original's entry in `.pam-native/android/.gradle`;
     * it still points at the original's files, and reusing it would build the
     * original project instead of the copy (board #285).
     *
     * @param list<string> $arguments
     * @return list<string>
     */
    public static function gradleArguments(array $arguments, string $projectRoot): array
    {
        return [...$arguments, '-Ppam.projectRoot=' . $projectRoot];
    }

    public static function transientRepositoryError(string $output): bool
    {
        foreach (['status code 429 from server', 'Too Many Requests', 'Read timed out', 'Connect timed out'] as $needle) {
            if (str_contains($output, $needle)) {
                return true;
            }
        }

        return preg_match('/status code 5\d\d from server/', $output) === 1;
    }

    /** `clean_android_dev_artifacts`. */
    public static function cleanDevArtifacts(string $projectPath): void
    {
        $project = Project::load($projectPath);
        $generated = Fs::join($project->root, '.pam-native/android');
        self::cleanPaths($project->root, [
            Fs::join($generated, 'app/build'),
            Fs::join($generated, 'build'),
            Fs::join($project->root, '.pam-native/gradle-home/caches'),
            Fs::join($project->root, '.pam-native/gradle-home/daemon'),
            Fs::join($project->root, '.pam-native/gradle-home/native'),
            Fs::join($project->root, '.pam-native/gradle-home/notifications'),
            Fs::join($project->root, '.pam-native/gradle-home/workers'),
        ]);
    }

    /**
     * `with_android_build_cleanup`: the build artifacts go away whether the
     * operation worked or not; the operation's error wins.
     */
    public static function withCleanup(string $projectPath, \Closure $operation): mixed
    {
        return self::cleanupAfter($operation, static fn () => self::cleanDevArtifacts($projectPath), 'Android');
    }

    public static function cleanupAfter(\Closure $operation, \Closure $cleanup, string $platform): mixed
    {
        $failure = null;
        $value = null;
        try {
            $value = $operation();
        } catch (Failure $caught) {
            $failure = $caught;
        }
        try {
            $cleanup();
        } catch (Failure $cleanupFailure) {
            if ($failure !== null) {
                fwrite(STDERR, 'PAM Native could not complete mandatory ' . $platform . ' build cleanup: ' . $cleanupFailure->getMessage() . "\n");
                throw $failure;
            }
            throw $cleanupFailure;
        }
        if ($failure !== null) {
            throw $failure;
        }

        return $value;
    }

    /** `clean_dev_paths`. @param list<string> $paths */
    public static function cleanPaths(string $projectRoot, array $paths): void
    {
        $generatedRoot = Fs::join($projectRoot, '.pam-native');
        $removed = 0;
        foreach ($paths as $path) {
            if (!Fs::startsWith($path, $generatedRoot) || Fs::same($path, $generatedRoot)) {
                throw new Failure('refusing to clean development artifacts outside ' . Fs::display($generatedRoot));
            }
            clearstatcache();
            if (!file_exists($path)) {
                continue;
            }
            $removed += self::directorySize($path);
            $error = Fs::removeDirAll($path);
            if ($error !== null) {
                throw new Failure('cannot clean ' . Fs::display($path) . ': ' . $error);
            }
        }
        if ($removed > 0) {
            echo 'Cleaned ' . self::humanBytes($removed) . " of previous development build artifacts.\n";
        }
    }

    private static function directorySize(string $path): int
    {
        $names = Fs::readDir($path, $error);
        if ($names === null) {
            throw new Failure('cannot inspect ' . Fs::display($path) . ': ' . $error);
        }
        $bytes = 0;
        foreach ($names as $name) {
            $child = Fs::join($path, $name);
            $type = Fs::entryType($child);
            if ($type === 'dir') {
                $bytes += self::directorySize($child);
            } elseif ($type === 'file') {
                $bytes += (int) filesize($child);
            }
        }

        return $bytes;
    }

    public static function humanBytes(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024.0 && $unit < count($units) - 1) {
            $value /= 1024.0;
            $unit++;
        }

        return $unit === 0 ? $bytes . ' ' . $units[0] : Rust::fixed($value, 1) . ' ' . $units[$unit];
    }

    /** `install_android_packages`: SDK platform, NDK and CMake through sdkmanager. */
    private static function installPackages(Project $project, Runtime $runtime, bool $acceptLicenses): void
    {
        $sdk = Inspect::androidSdk($error);
        if ($sdk === null) {
            throw new Failure((string) $error);
        }
        $targetSdk = $project->manifest['android']['target_sdk'];
        $ndk = $runtime->release['ndk_version'];
        clearstatcache();
        if (is_file(Fs::join($sdk, 'platform-tools/adb'))
            && is_dir(Fs::join($sdk, 'platforms/android-' . $targetSdk))
            && is_dir(Fs::join(Fs::join($sdk, 'ndk'), $ndk))
            && is_dir(Fs::join($sdk, 'cmake/3.22.1'))) {
            return;
        }
        $manager = self::sdkmanager($sdk) ?? throw new Failure(
            'Android Command-line Tools are missing from ' . Fs::display($sdk) . ". Open Android Studio > SDK Manager > SDK Tools, install `Android SDK Command-line Tools (latest)`, then run `pam doctor --fix`",
        );
        if ($acceptLicenses) {
            echo "Accept the Android SDK licenses below to finish PAM setup.\n\n";
            $status = Process::status($manager, ['--licenses'], false, null, ['ANDROID_SDK_ROOT' => $sdk]);
            if (is_string($status)) {
                throw new Failure('cannot start ' . Fs::display($manager) . ': ' . $status);
            }
            if ($status !== 0) {
                throw new Failure('Android SDK licenses were not accepted');
            }
        }
        $packages = ['platform-tools', 'platforms;android-' . $targetSdk, 'ndk;' . $ndk, 'cmake;3.22.1'];
        echo "Installing the Android components required by PAM Native...\n";
        $status = Process::status($manager, $packages, false, null, ['ANDROID_SDK_ROOT' => $sdk]);
        if (is_string($status)) {
            throw new Failure('cannot start ' . Fs::display($manager) . ': ' . $status);
        }
        if ($status !== 0) {
            throw new Failure('Android SDK setup is incomplete; run `pam doctor --fix` to accept licenses and install the required components');
        }
    }

    /** `sdkmanager`: the known locations, else the greatest `cmdline-tools/<version>/bin`. */
    private static function sdkmanager(string $sdk): ?string
    {
        $executable = PHP_OS_FAMILY === 'Windows' ? 'sdkmanager.bat' : 'sdkmanager';
        foreach ([Fs::join($sdk, 'cmdline-tools/latest/bin'), Fs::join($sdk, 'tools/bin')] as $directory) {
            $candidate = Fs::join($directory, $executable);
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        $versions = Fs::readDir(Fs::join($sdk, 'cmdline-tools'));
        if ($versions === null) {
            return null;
        }
        $found = null;
        foreach ($versions as $version) {
            $candidate = Fs::join(Fs::join(Fs::join($sdk, 'cmdline-tools'), $version), 'bin/' . $executable);
            if (is_file($candidate) && ($found === null || Fs::compare($candidate, $found) > 0)) {
                $found = $candidate;
            }
        }

        return $found;
    }

    /**
     * The C engine (`engine/src`) is compiled by the app's CMake build for
     * every ABI: the SDK only has to carry its sources.
     */
    public static function requireEngineSources(string $nativeHome): void
    {
        if (Engine::sourceFingerprint($nativeHome) === null || Engine::protocolFingerprint($nativeHome) === null) {
            throw new Failure('Pam Native engine sources are missing under ' . Fs::display(Fs::join($nativeHome, 'engine'))
                . '; reinstall pushinbr/pam-native (CMake compiles the engine from engine/src with the app)');
        }
    }

    // Devices.

    /** @return array{status: int, stdout: string, stderr: string}|string */
    private static function adb(array $arguments, ?string $device = null): array|string
    {
        return Process::output('adb', $device === null ? $arguments : ['-s', $device, ...$arguments]);
    }

    /** `command_status`. */
    public static function commandStatus(string $command, array $arguments): void
    {
        $status = Process::status($command, $arguments);
        if (is_string($status)) {
            throw new Failure('cannot start ' . $command . ': ' . $status);
        }
        if ($status !== 0) {
            throw new Failure($command . ' exited with status ' . Rust::exitStatus($status));
        }
    }

    /** `connected_abi`: the ABI of the device adb reaches. @return array{0: string, 1: string} */
    public static function connectedAbi(): array
    {
        $output = self::adb(['shell', 'getprop', 'ro.product.cpu.abi']);
        if (is_string($output)) {
            throw new Failure('cannot query Android device: ' . $output);
        }
        if ($output['status'] !== 0) {
            throw new Failure('no authorized Android device is available through adb');
        }

        return Android::parseAbi(Tools::trim(Rust::lossy($output['stdout'])));
    }

    /** @param \Closure(): void|null $beforeLaunch runs between install and launch */
    public static function installAndLaunch(Project $project, string $apk, bool $release, ?\Closure $beforeLaunch = null): void
    {
        self::installApk($apk);
        $beforeLaunch?->__invoke();
        $applicationId = $release
            ? $project->manifest['application_id'] . ($project->manifest['android']['benchmark_application_id_suffix'] ?? '')
            : $project->debugApplicationId();
        self::launchActivity($applicationId);
        echo 'Started ' . $applicationId . "\n";
    }

    private static function launchActivity(string $applicationId): void
    {
        $component = $applicationId . '/dev.pam.nativeapp.PamActivity';
        $last = '';
        for ($attempt = 1; $attempt <= self::ADB_LAUNCH_ATTEMPTS; $attempt++) {
            $output = self::adb(['shell', 'am', 'start', '-W', '-n', $component]);
            if (is_string($output)) {
                throw new Failure('cannot start adb activity launch: ' . $output);
            }
            fwrite(STDOUT, $output['stdout']);
            fwrite(STDERR, $output['stderr']);
            if ($output['status'] === 0) {
                return;
            }
            $last = Rust::lossy($output['stdout']) . "\n" . Rust::lossy($output['stderr']);
            if ($attempt === self::ADB_LAUNCH_ATTEMPTS || !self::transientLaunchFailure($last)) {
                throw new Failure('adb activity launch failed with status ' . Rust::exitStatus($output['status']) . ': ' . Tools::trim($last));
            }
            fwrite(STDERR, 'pam-native: Android accepted the install but has not registered the activity yet; waiting before launch (' . ($attempt + 1) . '/' . self::ADB_LAUNCH_ATTEMPTS . ")\n");
            sleep(self::ADB_LAUNCH_RETRY_SECONDS);
        }
        throw new Failure('Android activity did not become visible: ' . Tools::trim($last));
    }

    private static function installApk(string $apk): void
    {
        $apk = Rust::lossy($apk);
        self::waitForInstallServices();
        for ($attempt = 1; $attempt <= self::ADB_INSTALL_ATTEMPTS; $attempt++) {
            // A booting PackageInstaller may expose its binder before its storage
            // collaborators exist; the non-streaming transport avoids that path.
            $output = self::adb([...['install'], ...($attempt > 1 ? ['--no-streaming'] : []), '-r', $apk]);
            if (is_string($output)) {
                throw new Failure('cannot start adb install: ' . $output);
            }
            fwrite(STDOUT, $output['stdout']);
            fwrite(STDERR, $output['stderr']);
            if ($output['status'] === 0) {
                return;
            }
            $diagnostic = Rust::lossy($output['stdout']) . "\n" . Rust::lossy($output['stderr']);
            if ($attempt === self::ADB_INSTALL_ATTEMPTS || !self::transientInstallFailure($diagnostic)) {
                throw new Failure('adb install failed with status ' . Rust::exitStatus($output['status']) . ': ' . Tools::trim($diagnostic));
            }
            fwrite(STDERR, 'pam-native: transient adb install-service failure; waiting for Android to recover before non-streaming retry (' . ($attempt + 1) . '/' . self::ADB_INSTALL_ATTEMPTS . ")\n");
            self::waitForInstallServices();
            sleep(self::ADB_INSTALL_RECOVERY_SECONDS);
        }
    }

    private static function waitForInstallServices(): void
    {
        $last = '';
        for ($poll = 1; $poll <= self::ADB_INSTALL_SERVICE_POLLS; $poll++) {
            $output = self::adb(['shell', 'service', 'check', 'package']);
            if (is_string($output)) {
                $last = $output;
            } else {
                $stdout = Rust::lossy($output['stdout']);
                $stderr = Rust::lossy($output['stderr']);
                if ($output['status'] === 0 && str_contains(strtolower($stdout . "\n" . $stderr), 'service package: found')) {
                    $settings = self::adb(['shell', 'settings', 'get', 'global', 'device_provisioned']);
                    if (is_string($settings)) {
                        $last = 'package service ready; cannot query settings provider: ' . $settings;
                    } else {
                        $settingsOut = Rust::lossy($settings['stdout']);
                        $settingsErr = Rust::lossy($settings['stderr']);
                        if ($settings['status'] === 0 && Tools::trim($settingsErr) === '' && in_array(Tools::trim($settingsOut), ['0', '1'], true)) {
                            $storage = self::adb(['shell', 'sm', 'list-volumes', 'all']);
                            if (is_string($storage)) {
                                $last = 'package and settings ready; cannot query storage manager: ' . $storage;
                            } else {
                                $storageOut = Rust::lossy($storage['stdout']);
                                $storageErr = Rust::lossy($storage['stderr']);
                                if ($storage['status'] === 0 && Tools::trim($storageErr) === '' && Tools::trim($storageOut) !== '') {
                                    return;
                                }
                                $last = 'package and settings ready; storage manager response: ' . Tools::trim($storageOut) . "\n" . Tools::trim($storageErr);
                            }
                        } else {
                            $last = 'package service ready; settings provider response: ' . Tools::trim($settingsOut) . "\n" . Tools::trim($settingsErr);
                        }
                    }
                } else {
                    $last = Tools::trim($stdout) . "\n" . Tools::trim($stderr);
                }
            }
            if ($poll < self::ADB_INSTALL_SERVICE_POLLS) {
                sleep(self::ADB_INSTALL_SERVICE_POLL_SECONDS);
            }
        }
        throw new Failure('Android package, settings and storage services did not become ready within '
            . (self::ADB_INSTALL_SERVICE_POLLS * self::ADB_INSTALL_SERVICE_POLL_SECONDS) . ' seconds; last adb response: ' . Tools::trim($last));
    }

    public static function transientInstallFailure(string $diagnostic): bool
    {
        $diagnostic = strtolower($diagnostic);
        foreach ([
            'broken pipe', 'connection reset', 'device offline', 'protocol fault', 'failure calling service package',
            "can't find service: package", 'cannot access system provider', 'before system providers are installed',
            'cannot connect to daemon', 'caller has no access to session',
        ] as $message) {
            if (str_contains($diagnostic, $message)) {
                return true;
            }
        }

        return (str_contains($diagnostic, 'installlocationutils') && str_contains($diagnostic, 'storagemanager.getvolumes()') && str_contains($diagnostic, 'null object reference'))
            || (str_contains($diagnostic, 'packagemanagerinternal.freestorage') && str_contains($diagnostic, 'null object reference'));
    }

    public static function transientLaunchFailure(string $diagnostic): bool
    {
        $diagnostic = strtolower($diagnostic);

        return (str_contains($diagnostic, 'error type 3') && str_contains($diagnostic, 'activity class') && str_contains($diagnostic, 'does not exist'))
            || str_contains($diagnostic, 'unable to resolve intent')
            || str_contains($diagnostic, 'failure calling service activity')
            || str_contains($diagnostic, "can't find service: activity")
            || str_contains($diagnostic, 'device offline')
            || str_contains($diagnostic, 'broken pipe')
            || str_contains($diagnostic, 'too early to start activity')
            || (str_contains($diagnostic, 'packagemanagerinternal.issameapp') && str_contains($diagnostic, 'null object reference'));
    }

    public static function logs(string $path): int
    {
        $project = Project::load($path);
        $applicationId = $project->debugApplicationId();
        echo 'Streaming Android logs for ' . $applicationId . ". Press Ctrl+C to stop.\n";
        $output = self::adb(['shell', 'pidof', $applicationId]);
        if (is_string($output)) {
            throw new Failure('cannot query ' . $applicationId . ': ' . $output);
        }
        $pid = Tools::trim(Rust::lossy($output['stdout']));
        if ($output['status'] !== 0 || $pid === '') {
            throw new Failure($applicationId . ' is not running on the connected Android device');
        }
        $status = Process::status('adb', ['logcat', '--pid=' . $pid]);
        if (is_string($status)) {
            throw new Failure('cannot start adb logcat: ' . $status);
        }

        return $status === 0 ? 0 : 1;
    }

    public static function devices(string $path): int
    {
        Project::load($path);
        echo "Android devices\n";
        self::commandStatus('adb', ['devices', '-l']);
        if (PHP_OS_FAMILY === 'Darwin') {
            echo "\niOS simulators\n";
            self::commandStatus('xcrun', ['simctl', 'list', 'devices', 'available']);
        }

        return 0;
    }

    /** `parse_screenshot_options`. @return array{project: string, output: string, force: bool} */
    public static function parseScreenshot(array $arguments, string $defaultName): array
    {
        $project = '.';
        $output = 'artifacts/screenshots/' . $defaultName;
        $positional = false;
        $force = false;
        $arguments = array_values($arguments);
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            $text = Rust::lossy($argument);
            if ($text === '--output') {
                if (!isset($arguments[$index + 1])) {
                    throw new Failure('--output requires a project-relative PNG path');
                }
                $output = $arguments[++$index];
            } elseif ($text === '--force') {
                $force = true;
            } elseif (str_starts_with($text, '-')) {
                throw new Failure('unknown screenshot option ' . $text);
            } elseif (!$positional) {
                $project = $argument;
                $positional = true;
            } else {
                throw new Failure('screenshot accepts at most one project directory');
            }
        }
        $unsafe = str_starts_with($output, '/') || Fs::extension($output) !== 'png';
        foreach (Fs::components($output) as [$kind]) {
            $unsafe = $unsafe || $kind === 'parent' || $kind === 'root';
        }
        if ($unsafe) {
            throw new Failure('screenshot output must be a project-relative .png path without `..`');
        }

        return ['project' => $project, 'output' => $output, 'force' => $force];
    }

    public static function screenshot(array $options): int
    {
        $project = Project::load($options['project']);
        $output = Process::output('adb', ['exec-out', 'screencap', '-p']);
        if (is_string($output)) {
            throw new Failure('cannot capture Android screenshot: ' . $output);
        }
        if ($output['status'] !== 0) {
            throw new Failure('Android screenshot failed: ' . Tools::trim(Rust::lossy($output['stderr'])));
        }
        $path = self::writeScreenshot($project->root, $options['output'], $output['stdout'], $options['force']);
        echo 'Captured Android screenshot at ' . Fs::display($path) . "\n";

        return 0;
    }

    /** `write_screenshot`: a new PNG inside the project. */
    public static function writeScreenshot(string $projectRoot, string $relative, string $bytes, bool $force): string
    {
        if (strlen($bytes) < 24 || !str_starts_with($bytes, "\x89PNG\r\n\x1a\n") || substr($bytes, 12, 4) !== 'IHDR') {
            throw new Failure('captured image is not a valid PNG');
        }
        $destination = Fs::join($projectRoot, $relative);
        $parent = self::parent($destination);
        $error = Fs::makeDirAll($parent);
        if ($error !== null) {
            throw new Failure('cannot create ' . Fs::display($parent) . ': ' . $error);
        }
        $canonical = Fs::canonicalize($parent, $error);
        if ($canonical === null) {
            throw new Failure('cannot resolve ' . Fs::display($parent) . ': ' . $error);
        }
        if (!Fs::startsWith($canonical, $projectRoot)) {
            throw new Failure('screenshot output escapes the project through a symbolic link');
        }
        clearstatcache();
        if (file_exists($destination) || is_link($destination)) {
            if (!$force) {
                throw new Failure('screenshot already exists at ' . Fs::display($destination) . '; pass --force to replace it');
            }
            if (!is_link($destination) && is_dir($destination)) {
                throw new Failure('screenshot output is a directory: ' . Fs::display($destination));
            }
            $error = Fs::removeFile($destination);
            if ($error !== null) {
                throw new Failure('cannot replace ' . Fs::display($destination) . ': ' . $error);
            }
        }
        error_clear_last();
        $handle = @fopen($destination, 'x');
        if ($handle === false) {
            throw new Failure('cannot create ' . Fs::display($destination) . ': ' . Fs::lastError($destination));
        }
        $written = fwrite($handle, $bytes) === strlen($bytes) && fflush($handle) && fsync($handle);
        fclose($handle);
        if (!$written) {
            throw new Failure('cannot write ' . Fs::display($destination) . ': ' . Fs::lastError($destination));
        }

        return $destination;
    }

    /** Rust `Path::parent()` of a joined path (never the root here). */
    private static function parent(string $path): string
    {
        $trimmed = rtrim($path, '/');
        $slash = strrpos($trimmed, '/');

        return $slash === false ? '' : ($slash === 0 ? '/' : rtrim(substr($trimmed, 0, $slash), '/'));
    }

    public static function devtools(string $path): int
    {
        [$root, $manifest] = Project::loadManifest($path);
        $applicationId = Project::debugApplicationIdFor($root, $manifest);
        $running = self::adb(['shell', 'pidof', $applicationId]);
        if (is_string($running)) {
            throw new Failure('cannot query Android device: ' . $running);
        }
        if ($running['status'] !== 0 || $running['stdout'] === '') {
            throw new Failure($applicationId . ' is not running; start it with `pam mobile dev ' . Fs::display($root) . '` first');
        }
        self::commandStatus('adb', ['shell', 'am', 'broadcast', '-a', 'dev.pam.nativeapp.action.TOGGLE_DEVTOOLS', '-p', $applicationId]);
        echo 'Toggled Pam Native DevTools in ' . $applicationId . "\n";

        return 0;
    }

    /** `parse_native_diagnostics_options`. @return array{project: string, device: ?string} */
    public static function parseDiagnostics(array $arguments): array
    {
        $project = '.';
        $positional = false;
        $device = null;
        $arguments = array_values($arguments);
        $usage = 'usage: pam mobile diagnostics [project] [--device ANDROID_SERIAL]';
        for ($index = 0; $index < count($arguments); $index++) {
            $argument = $arguments[$index];
            $utf8 = preg_match('//u', $argument) === 1;
            if ($utf8 && $argument === '--device' && $device === null) {
                if (!isset($arguments[$index + 1])) {
                    throw new Failure('--device requires an Android device serial');
                }
                $serial = $arguments[++$index];
                if (preg_match('//u', $serial) !== 1) {
                    throw new Failure('Android device serial must be valid UTF-8');
                }
                if ($serial === '' || strlen($serial) > 128 || preg_match('/^[A-Za-z0-9.:_-]+$/D', $serial) !== 1) {
                    throw new Failure('Android device serial must contain 1 to 128 ASCII letters, digits, dots, colons, underscores, or hyphens');
                }
                $device = $serial;
            } elseif ($utf8 && !str_starts_with($argument, '-') && !$positional) {
                $project = $argument;
                $positional = true;
            } else {
                throw new Failure($usage);
            }
        }

        return ['project' => $project, 'device' => $device];
    }

    /** `capture_native_diagnostics`: Android unless only an iOS simulator can answer. */
    public static function diagnostics(array $options): int
    {
        [$root, $manifest] = Project::loadManifest($options['project']);
        $applicationId = Project::debugApplicationIdFor($root, $manifest);
        $running = self::adb(['shell', 'pidof', $applicationId], $options['device']);
        $androidRunning = !is_string($running) && $running['status'] === 0 && $running['stdout'] !== '';
        if ($options['device'] !== null || $androidRunning || PHP_OS_FAMILY !== 'Darwin') {
            return self::androidDiagnostics(['project' => $root, 'device' => $options['device']]);
        }

        return Apple::diagnostics($root);
    }

    public static function androidDiagnostics(array $options): int
    {
        [$root, $manifest] = Project::loadManifest($options['project']);
        $device = $options['device'];
        $applicationId = Project::debugApplicationIdFor($root, $manifest);
        $running = self::adb(['shell', 'pidof', $applicationId], $device);
        if (is_string($running)) {
            throw new Failure('cannot query Android device: ' . $running);
        }
        if ($running['status'] !== 0 || $running['stdout'] === '') {
            throw new Failure($applicationId . ' is not running; start it with `pam dev` first');
        }
        $requestId = self::diagnosticRequestId($root);
        $file = 'cache/pam-diagnostics-' . $requestId . '.json';
        $broadcast = Process::status('adb', [...($device === null ? [] : ['-s', $device]), 'shell', 'am', 'broadcast', '-a', 'dev.pam.nativeapp.action.CAPTURE_DIAGNOSTICS', '-p', $applicationId, '--es', 'requestId', $requestId]);
        if (is_string($broadcast)) {
            throw new Failure('cannot request Native diagnostics through adb: ' . $broadcast);
        }
        if ($broadcast !== 0) {
            throw new Failure('adb could not request Native diagnostics from the selected device');
        }
        $snapshot = null;
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $output = self::adb(['exec-out', 'run-as', $applicationId, 'cat', $file], $device);
            if (is_string($output)) {
                throw new Failure('cannot read Native diagnostics through adb: ' . $output);
            }
            if ($output['status'] === 0 && $output['stdout'] !== '') {
                $snapshot = $output['stdout'];
                break;
            }
            usleep(50_000);
        }
        Process::status('adb', [...($device === null ? [] : ['-s', $device]), 'shell', 'run-as', $applicationId, 'rm', '-f', $file]);
        if ($snapshot === null) {
            throw new Failure('Native diagnostic snapshot was not published; restart the debug app and retry');
        }
        if (strlen($snapshot) > 64 * 1024) {
            throw new Failure('Native diagnostic snapshot exceeds 64 KiB');
        }
        echo Writer::pretty(self::decodeSnapshot($snapshot)) . "\n";

        return 0;
    }

    /** The snapshot JSON, checked against the DevTools schema 1 envelope. */
    public static function decodeSnapshot(string $snapshot): mixed
    {
        try {
            $value = \Pam\Native\Cli\Json\Deserializer::fromSlice($snapshot, \Pam\Native\Cli\Json\Type::value());
        } catch (\Pam\Native\Cli\Json\JsonError $error) {
            throw new Failure('Native diagnostic snapshot is invalid JSON: ' . $error->getMessage());
        }
        $timeline = $value instanceof JsonObject ? $value->get('timeline') : null;
        if (!$value instanceof JsonObject
            || self::asU64($value->get('schemaVersion')) !== 1
            || self::asU64($value->get('surfaceCode')) !== 2
            || self::asU64($value->get('capturedAtUnixMs')) === null
            || !is_array($timeline) || ($timeline !== [] && !array_is_list($timeline)) || count($timeline) > 8) {
            throw new Failure('Native diagnostic snapshot violates the DevTools schema 1 envelope');
        }

        return $value;
    }

    /** `Value::as_u64`. */
    public static function asU64(mixed $value): int|string|null
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if ($value instanceof \Pam\Native\Cli\Json\U64) {
            return $value->digits;
        }

        return null;
    }

    /** `diagnostic_request_id`: 32 hex digits of sha256(pid:nanos:root). */
    public static function diagnosticRequestId(string $root): string
    {
        $nanos = (string) (int) (microtime(true) * 1e6) . sprintf('%03d', hrtime(true) % 1000);

        return substr(hash('sha256', getmypid() . ':' . $nanos . ':' . Fs::display($root)), 0, 32);
    }

    public static function benchmark(string $path): int
    {
        return self::performanceSuite($path, 'dev.pam.nativeapp.benchmark.PamNativeBenchmark', 'Benchmark');
    }

    public static function profile(string $path): int
    {
        return self::performanceSuite($path, 'dev.pam.nativeapp.benchmark.BaselineProfileGenerator', 'Baseline Profile');
    }

    private static function performanceSuite(string $path, string $testClass, string $label): int
    {
        $project = Project::load($path);
        $nativeHome = Runtime::nativeHome();
        $runtime = Runtime::resolve($project->manifest, Runtime::pamHome());
        $abi = self::connectedAbi();
        $workspace = Android::prepareWorkspace($project, $nativeHome, [$abi]);
        if (!Runtime::readyAt($runtime->root, $abi[0])) {
            throw new Failure('verified PHP ' . $runtime->release['php_version'] . ' Android runtime is missing for ' . $abi[0]
                . '; expected ' . Fs::display(Fs::join($runtime->root, $abi[0])));
        }
        self::requireEngineSources($nativeHome);
        $status = Process::status(Fs::join($workspace, 'gradlew'), [
            ':macrobenchmark:connectedBenchmarkAndroidTest',
            '-Pandroid.testInstrumentationRunnerArguments.class=' . $testClass,
            '--stacktrace', '--no-configuration-cache',
        ], false, $workspace, ['GRADLE_USER_HOME' => self::gradleUserHome($project->root)]);
        if (is_string($status)) {
            throw new Failure('cannot start the Android benchmark: ' . $status);
        }
        if ($status !== 0) {
            throw new Failure($label . ' collection exited with status ' . Rust::exitStatus($status));
        }
        echo $label . ' complete. Android Studio and CI results are in '
            . Fs::display(Fs::join($workspace, 'macrobenchmark/build/outputs/connected_android_test_additional_output')) . "\n";

        return 0;
    }

    // Update bundles.

    /** `update:bundle [project] [output]`. @return array{0: string, 1: string} */
    public static function parseUpdateBundle(array $arguments): array
    {
        if (isset($arguments[2])) {
            throw new Failure('unexpected update bundle argument ' . Rust::lossy($arguments[2]));
        }

        return [$arguments[0] ?? '.', $arguments[1] ?? 'artifacts/pam-update.pna'];
    }

    /** `build_update_bundle`: the strict release bundle as a `PNA1` archive. */
    public static function updateBundle(array $options): int
    {
        [$path, $output] = $options;
        $project = Project::load($path);
        $base = getenv('TMPDIR');
        $base = is_string($base) && $base !== '' ? $base : '/tmp';
        $staging = Fs::join($base, 'pam-native-update-' . getmypid() . '-' . hrtime(true));
        // Update bundles reach installed (release) apps, which run strict.
        Bundle::$releaseStaging = true;
        $failure = null;
        try {
            Bundle::stageAt($project, $staging, true);
            $bundle = self::encodeBundle($staging, self::MAX_UPDATE_BUNDLE_BYTES, 'update');
            $destination = str_starts_with($output, '/') ? $output : Fs::join($project->root, $output);
            Fs::writeAtomic($destination, $bundle);
            echo "PAM Native update bundle\nPath   " . Fs::display($destination) . "\nSHA256 " . hash('sha256', $bundle) . "\nBytes  " . strlen($bundle) . "\n";
        } catch (Failure $caught) {
            $failure = $caught;
        }
        clearstatcache();
        if (is_dir($staging)) {
            $error = Fs::removeDirAll($staging);
            if ($error !== null) {
                throw new Failure('cannot clean update staging ' . Fs::display($staging) . ': ' . $error);
            }
        }
        if ($failure !== null) {
            throw $failure;
        }

        return 0;
    }

    /**
     * `encode_bundle`: `PNA1`, the u32 file count, then per file the u16 path
     * length, the path, the u32 size and the bytes (little-endian).
     */
    public static function encodeBundle(string $root, int $maximumBytes, string $purpose): string
    {
        $files = Bundle::filesIn($root);
        if ($files === [] || count($files) > self::MAX_PROJECT_FILES) {
            throw new Failure($purpose . ' bundle must contain between 1 and 10,000 files');
        }
        if (!is_file(Fs::join($root, 'index.php'))) {
            throw new Failure($purpose . ' bundle must contain index.php');
        }
        $bytes = 'PNA1' . pack('V', count($files));
        $prefix = strlen(rtrim($root, '/')) + 1;
        foreach ($files as $file) {
            $relative = self::bundlePath(substr($file, $prefix));
            clearstatcache();
            if (!file_exists($file) && !is_link($file)) {
                throw new Failure('cannot inspect ' . Fs::display($file) . ': ' . Fs::errorText($file));
            }
            if (is_link($file) || !is_file($file)) {
                throw new Failure('hot reload input must be a regular file: ' . Fs::display($file));
            }
            if (filesize($file) > self::MAX_FILE_BYTES) {
                throw new Failure('hot reload file exceeds 8 MiB: ' . Fs::display($file));
            }
            $contents = Fs::read($file, $error);
            if ($contents === null) {
                throw new Failure('cannot read ' . Fs::display($file) . ': ' . $error);
            }
            $bytes .= pack('v', strlen($relative)) . $relative . pack('V', strlen($contents)) . $contents;
            if (strlen($bytes) > $maximumBytes) {
                throw new Failure($purpose . ' bundle exceeds ' . $maximumBytes . ' bytes');
            }
        }

        return $bytes;
    }

    /** `dev_bundle_path`: `/`-joined ASCII-safe components. */
    public static function bundlePath(string $path): string
    {
        // Common case: already a clean path of safe names, returned as is.
        if (strlen($path) <= 65535 && preg_match('#^[A-Za-z0-9._-]{1,255}(?:/[A-Za-z0-9._-]{1,255})*$#D', $path) === 1
            && preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path) !== 1) {
            return $path;
        }
        $error = Validate::relativePath($path);
        if ($error !== null) {
            throw new Failure($error);
        }
        $parts = [];
        foreach (Fs::components($path) as [$kind, $value]) {
            if ($kind !== 'normal') {
                throw new Failure('unsafe hot reload path ' . Fs::display($path));
            }
            if (preg_match('//u', $value) !== 1) {
                throw new Failure('hot reload path is not UTF-8: ' . Fs::display($path));
            }
            if ($value === '' || strlen($value) > 255 || preg_match('/^[A-Za-z0-9._-]+$/D', $value) !== 1) {
                throw new Failure('unsafe hot reload path ' . Fs::display($path));
            }
            $parts[] = $value;
        }
        $relative = implode('/', $parts);
        if (strlen($relative) > 65535) {
            throw new Failure('hot reload path is too long');
        }

        return $relative;
    }
}
