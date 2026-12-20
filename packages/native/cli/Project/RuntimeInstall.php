<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/**
 * Verified release downloads of the Android PHP runtime (`repair_android`,
 * `install_android_runtime_bundle`). Downloads go through `curl` on PATH and
 * archives through `tar`. The engine is not downloaded: CMake compiles it
 * from `engine/src` with the app.
 */
final class RuntimeInstall
{
    private const int MAX_ARCHIVE_BYTES = 1024 * 1024 * 1024;
    private const int MAX_CHECKSUM_BYTES = 4 * 1024;
    private const string RUNTIME_ASSET = 'pam-android-runtime.tar.gz';

    /**
     * Installs the verified PHP runtime that `$abis` need when it is missing,
     * then locks the runtime.
     *
     * @param list<array{0: string, 1: string}> $abis [android ABI, Rust target]
     */
    public static function repairAndroid(string $projectPath, array $abis): void
    {
        $project = Project::load($projectPath);
        $pamHome = Runtime::pamHome();
        $runtime = Runtime::resolve($project->manifest, $pamHome);
        $missing = self::missingAbis($runtime->root, $abis);
        if ($missing !== []) {
            try {
                $offered = self::installRuntimeBundle($project, $pamHome, $runtime, $abis);
            } catch (Failure $failure) {
                throw new Failure($failure->getMessage() . '; ' . self::missingMessage($runtime->release['php_version'], $missing[0], ''));
            }
            if ($offered !== null) {
                throw new Failure(self::mismatchMessage($pamHome, $runtime, $offered));
            }
            // The archive held the release, so every ABI is in place now; a
            // copy that left one out must not end in "installed".
            $missing = self::missingAbis($runtime->root, $abis);
            if ($missing !== []) {
                throw new Failure(self::missingMessage(
                    $runtime->release['php_version'],
                    $missing[0],
                    ' after installing the downloaded Android runtime (expected ' . Fs::display(Fs::join($runtime->root, $missing[0][0])) . ')',
                ));
            }
        }
        self::writeLock($project, $runtime);
    }

    /**
     * The downloaded runtime release carries another build of the PHP series
     * than this PAM's catalog pins (a PAM CLI older or newer than the release
     * the download came from).
     */
    private static function mismatchMessage(string $pamHome, Runtime $wanted, Runtime $offered): string
    {
        $series = $offered->release['php_version'] . ' (' . $offered->id . ')';
        $message = 'the PAM at ' . Fs::display($pamHome) . ' pins PHP ' . $wanted->release['php_version'] . ' (' . $wanted->id
            . ') for Android, but the downloaded PAM runtime release ships PHP ' . $series . ' instead';

        return $message . (self::newer($offered, $wanted)
            ? '; run `pam self-update` to get the PAM that ships PHP ' . $series . ', then `pam mobile runtime:install`'
            : '; set PAM_RELEASE_BASE_URL to the release of this PAM, or ' . self::buildAdvice($pamHome, $wanted->release['php_version'], 'all'));
    }

    private static function newer(Runtime $left, Runtime $right): bool
    {
        $order = version_compare($left->release['php_version'], $right->release['php_version']);

        return $order !== 0 ? $order > 0 : $left->release['runtime_revision'] > $right->release['runtime_revision'];
    }

    /**
     * How to get a runtime that is not installed. `runtime-builder/` exists
     * only in a PAM checkout; an installed PAM gets runtimes from its release.
     */
    public static function buildAdvice(string $pamHome, string $php, string $abi): string
    {
        $script = Fs::join($pamHome, 'runtime-builder/android/build.sh');
        if (is_file($script)) {
            return 'build it with `' . Fs::display($script) . ' --php ' . $php . ' ' . $abi . '`';
        }

        return 'run `pam self-update`, then `pam mobile runtime:install`';
    }

    /** `.pam-native/runtime.lock.json`. */
    public static function writeLock(Project $project, Runtime $runtime): void
    {
        $release = $runtime->release;
        Fs::writeAtomic(Fs::join($project->root, '.pam-native/runtime.lock.json'), \Pam\Native\Cli\Json\Writer::pretty([
            'schemaVersion' => 1,
            'runtimeId' => $runtime->id,
            'phpVersion' => $release['php_version'],
            'runtimeRevision' => $release['runtime_revision'],
            'channel' => $project->manifest['runtime']['channel'],
            'sourceSha256' => $release['source_sha256'],
            'androidApi' => $release['android_api'],
            'ndkVersion' => $release['ndk_version'],
            'extensions' => $release['extensions'],
        ]) . "\n");
    }

    /**
     * @param list<array{0: string, 1: string}> $abis
     * @return list<array{0: string, 1: string}>
     */
    private static function missingAbis(string $runtimeRoot, array $abis): array
    {
        return array_values(array_filter($abis, static fn (array $abi): bool => !Runtime::readyAt($runtimeRoot, $abi[0])));
    }

    /** @param array{0: string, 1: string} $abi */
    public static function missingMessage(string $phpVersion, array $abi, string $detail): string
    {
        $hint = in_array($abi[0], ['armeabi-v7a', 'x86'], true)
            ? '; 32-bit runtimes ship with PAM releases after v2.2.20 (run `pam self-update`), or build with --abi arm64-v8a --abi x86_64'
            : '';

        return 'verified PHP ' . $phpVersion . ' Android runtime is missing for ' . $abi[0] . $detail . $hint;
    }

    /** `std::env::temp_dir()` joined with a process- and clock-unique name. */
    private static function temporary(string $prefix): string
    {
        $base = getenv('TMPDIR');
        $base = is_string($base) && $base !== '' ? $base : '/tmp';
        $directory = Fs::join($base, $prefix . '-' . getmypid() . '-' . hrtime(true));
        error_clear_last();
        if (!@mkdir($directory, 0777)) {
            throw new Failure('cannot create ' . Fs::display($directory) . ': ' . Fs::lastError($directory));
        }

        return $directory;
    }

    /**
     * Downloads the runtime release and installs it when it holds `$wanted`.
     * Returns the runtime the release offers for the project's PHP series
     * instead, installing nothing, when it does not hold `$wanted`.
     *
     * @param list<array{0: string, 1: string}> $abis
     */
    private static function installRuntimeBundle(Project $project, string $pamHome, Runtime $wanted, array $abis): ?Runtime
    {
        $configured = getenv('PAM_RELEASE_BASE_URL');
        $base = rtrim(is_string($configured) ? $configured : 'https://github.com/push-in/pam/releases/latest/download', '/');
        if (!str_starts_with($base, 'https://') && !is_string($configured)) {
            throw new Failure('refusing a non-HTTPS Android runtime release URL');
        }
        $temporary = self::temporary('pam-android-runtime');
        try {
            $archive = Fs::join($temporary, self::RUNTIME_ASSET);
            $checksum = $archive . '.sha256';
            self::download($base . '/' . self::RUNTIME_ASSET, $archive, self::MAX_ARCHIVE_BYTES);
            self::download($base . '/' . self::RUNTIME_ASSET . '.sha256', $checksum, self::MAX_CHECKSUM_BYTES);
            self::verifyChecksum($archive, $checksum, self::RUNTIME_ASSET);
            $listing = Process::output('tar', ['-tzf', $archive]);
            if (is_string($listing)) {
                throw new Failure('cannot inspect Android runtime archive: ' . $listing);
            }
            if ($listing['status'] !== 0) {
                throw new Failure('cannot inspect Android runtime archive: ' . Rust::exitStatus($listing['status']));
            }
            foreach (Engine::lines(Rust::lossy($listing['stdout'])) as $line) {
                if (!self::safeRuntimePath($line)) {
                    throw new Failure('unsafe Android runtime archive path: ' . $line);
                }
            }
            $extracted = Fs::join($temporary, 'extracted');
            self::createDirectory($extracted);
            $status = Process::status('tar', ['-xzf', $archive, '-C', $extracted]);
            if (is_string($status)) {
                throw new Failure('cannot extract Android runtime archive: ' . $status);
            }
            if ($status !== 0) {
                throw new Failure('Android runtime extraction failed with ' . Rust::exitStatus($status));
            }
            $offered = Runtime::resolve($project->manifest, $extracted);
            $holdsWanted = $offered->id === $wanted->id
                || is_dir(Fs::join(Fs::join($extracted, 'runtime/android'), $wanted->id));
            if (!$holdsWanted) {
                Fs::removeDirAll($temporary);

                return $offered;
            }
            $missing = self::missingAbis(Fs::join(Fs::join($extracted, 'runtime/android'), $wanted->id), $abis);
            if ($missing !== []) {
                throw new Failure(self::missingMessage($wanted->release['php_version'], $missing[0], ' in the downloaded Android runtime archive'));
            }
            AndroidHost::copyTree(Fs::join($extracted, 'runtime/android'), Fs::join($pamHome, 'runtime/android'), []);
        } catch (Failure $failure) {
            Fs::removeDirAll($temporary);
            throw $failure;
        }
        $error = Fs::removeDirAll($temporary);
        if ($error !== null) {
            throw new Failure('Android runtime installed, but temporary files could not be removed: ' . $error);
        }

        return null;
    }

    private static function createDirectory(string $path): void
    {
        error_clear_last();
        if (!@mkdir($path, 0777)) {
            throw new Failure('cannot create ' . Fs::display($path) . ': ' . Fs::lastError($path));
        }
    }

    /**
     * `download_release_asset`: curl from PATH, bounded. `$httpStatus` is the
     * status of the last response (0 when none arrived), so a caller can tell
     * a missing asset (404) from a network failure.
     */
    public static function download(string $url, string $destination, int $maximumBytes, int &$httpStatus = 0): void
    {
        $httpStatus = 0;
        if (str_starts_with($url, 'https://')) {
            $arguments = ['--proto', '=https', '--tlsv1.2', '--fail', '--silent', '--show-error', '--location'];
        } elseif (getenv('PAM_RELEASE_BASE_URL') !== false) {
            $arguments = ['--fail', '--silent', '--show-error', '--location'];
        } else {
            throw new Failure('refusing a non-HTTPS Android runtime asset');
        }
        // The body goes to --output, so stdout carries only the status code;
        // curl's own error line is passed on to stderr as before.
        $result = Process::output('curl', [...$arguments, '--write-out', '%{http_code}', '--max-filesize', (string) $maximumBytes, '--output', $destination, $url]);
        if (is_string($result)) {
            throw new Failure('cannot download ' . $url . ': ' . $result);
        }
        if ($result['stderr'] !== '') {
            fwrite(STDERR, $result['stderr']);
        }
        if (preg_match('/^[0-9]{3}$/D', $result['stdout']) === 1) {
            $httpStatus = (int) $result['stdout'];
        }
        if ($result['status'] !== 0) {
            throw new Failure('download of ' . $url . ' failed with ' . Rust::exitStatus($result['status']));
        }
    }

    /** `verify_release_checksum`: `<sha256>  <asset>` and a matching archive. */
    public static function verifyChecksum(string $archive, string $checksum, string $asset): void
    {
        clearstatcache();
        if (!file_exists($checksum) && !is_link($checksum)) {
            throw new Failure('cannot inspect ' . Fs::display($checksum) . ': ' . Fs::errorText($checksum));
        }
        if (is_link($checksum) || !is_file($checksum) || filesize($checksum) > self::MAX_CHECKSUM_BYTES) {
            throw new Failure('Android runtime checksum must be a bounded regular file');
        }
        $line = Fs::readToString($checksum, $error);
        if ($line === null) {
            throw new Failure('cannot read ' . Fs::display($checksum) . ': ' . $error);
        }
        $space = '[\x{9}-\x{d}\x{20}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]+';
        $fields = preg_split('/' . $space . '/u', Tools::trim($line), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $expected = $fields[0] ?? '';
        $name = ltrim($fields[1] ?? '', '*');
        if (strlen($expected) !== 64 || preg_match('/^[0-9A-Fa-f]{64}$/D', $expected) !== 1 || $name !== $asset || isset($fields[2])) {
            throw new Failure('invalid Android runtime checksum manifest');
        }
        clearstatcache();
        if (!file_exists($archive) && !is_link($archive)) {
            throw new Failure('cannot inspect Android runtime archive ' . Fs::display($archive) . ': ' . Fs::errorText($archive));
        }
        if (is_link($archive) || !is_file($archive) || filesize($archive) > self::MAX_ARCHIVE_BYTES) {
            throw new Failure('Android runtime archive must be a regular file no larger than ' . self::MAX_ARCHIVE_BYTES . ' bytes');
        }
        $actual = hash_file('sha256', $archive);
        if ($actual === false) {
            throw new Failure('cannot read ' . Fs::display($archive) . ': ' . Fs::errorText($archive));
        }
        if (strcasecmp($actual, $expected) !== 0) {
            throw new Failure('Android runtime checksum mismatch: expected ' . $expected . ', got ' . $actual);
        }
    }

    /** Runtime archive entries stay under `runtime/` (catalog, android) and `native/target`. */
    public static function safeRuntimePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || !self::normalOnly($path)) {
            return false;
        }

        return Fs::same($path, 'runtime') || Fs::same($path, 'runtime/catalog.json') || Fs::startsWith($path, 'runtime/android')
            || Fs::same($path, 'native') || Fs::same($path, 'native/target') || Fs::startsWith($path, 'native/target');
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
}
