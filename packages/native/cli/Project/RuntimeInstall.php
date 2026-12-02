<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;
use Pam\Native\Protocol;

/**
 * Verified release downloads of the Android PHP runtime and the prebuilt
 * engines (`repair_android`, `install_android_runtime_bundle`,
 * `install_android_renderer_bundle`). Downloads go through `curl` on PATH
 * and archives through `tar`, like the Rust CLI.
 */
final class RuntimeInstall
{
    private const int MAX_ARCHIVE_BYTES = 1024 * 1024 * 1024;
    private const int MAX_CHECKSUM_BYTES = 4 * 1024;
    private const string RUNTIME_ASSET = 'pam-android-runtime.tar.gz';
    private const string PROTOCOL_SOURCE = 'engine/include/pam_native_keys.h';

    /**
     * Installs the verified PHP runtime and the prebuilt engines that `$abis`
     * need and are missing, then locks the runtime.
     *
     * @param list<array{0: string, 1: string}> $abis [android ABI, Rust target]
     */
    public static function repairAndroid(string $projectPath, array $abis): void
    {
        $project = Project::load($projectPath);
        $pamHome = Runtime::pamHome();
        $nativeHome = Runtime::nativeHome();
        $runtime = Runtime::resolve($project->manifest, $pamHome);
        $missing = self::missingAbis($runtime->root, $abis);
        if ($missing !== []) {
            try {
                self::installRuntimeBundle($project, $pamHome, $abis);
            } catch (Failure $failure) {
                throw new Failure($failure->getMessage() . '; ' . self::missingMessage($runtime->release['php_version'], $missing[0], ''));
            }
        }
        foreach ($abis as [, $target]) {
            if (!Engine::readyAt($nativeHome, $target)) {
                self::installRendererBundle($nativeHome);
                break;
            }
        }
        self::writeLock($project, $runtime);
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
    private static function missingMessage(string $phpVersion, array $abi, string $detail): string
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

    /** @param list<array{0: string, 1: string}> $abis */
    private static function installRuntimeBundle(Project $project, string $pamHome, array $abis): void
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
            $runtime = Runtime::resolve($project->manifest, $extracted);
            $missing = self::missingAbis($runtime->root, $abis);
            if ($missing !== []) {
                throw new Failure(self::missingMessage($runtime->release['php_version'], $missing[0], ' in the downloaded Android runtime archive'));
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
    }

    private static function installRendererBundle(string $nativeHome): void
    {
        $version = Protocol::SDK_VERSION;
        $asset = 'pam-native-android-renderer-' . $version . '.tar.gz';
        $base = 'https://github.com/push-in/pam-native/releases/download/v' . $version;
        $temporary = self::temporary('pam-native-renderer');
        try {
            $archive = Fs::join($temporary, $asset);
            $checksum = $archive . '.sha256';
            self::download($base . '/' . $asset, $archive, self::MAX_ARCHIVE_BYTES);
            self::download($base . '/' . $asset . '.sha256', $checksum, self::MAX_CHECKSUM_BYTES);
            self::verifyChecksum($archive, $checksum, $asset);
            $root = 'pam-native-android-renderer-' . $version;
            $paths = array_map(static fn (array $abi): string => $root . '/target/' . $abi[1] . '/release/libpam_native_engine.a', Runtime::ABIS);
            $paths[] = $root . '/' . self::PROTOCOL_SOURCE;
            $archiveMarker = $root . '/' . Engine::MARKER;
            $listing = Process::output('tar', ['-tzf', $archive]);
            if (is_string($listing)) {
                throw new Failure('cannot inspect Native renderer archive: ' . $listing);
            }
            if ($listing['status'] !== 0) {
                throw new Failure('Native renderer archive inspection failed: ' . Rust::exitStatus($listing['status']));
            }
            foreach (Engine::lines(Rust::lossy($listing['stdout'])) as $line) {
                if (!self::safeRendererPath($line, $root)) {
                    throw new Failure('unsafe Native renderer archive path: ' . $line);
                }
                // Archives since 1.45.0 carry the engine marker they were built with.
                if ($line === $archiveMarker) {
                    $paths[] = $archiveMarker;
                }
            }
            $extracted = Fs::join($temporary, 'extracted');
            self::createDirectory($extracted);
            $status = Process::status('tar', ['-xzf', $archive, '-C', $extracted, ...$paths]);
            if (is_string($status)) {
                throw new Failure('cannot extract Native renderer engines: ' . $status);
            }
            if ($status !== 0) {
                throw new Failure('Native renderer engine extraction failed: ' . Rust::exitStatus($status));
            }
            $source = Fs::read(Fs::join(Fs::join($extracted, $root), self::PROTOCOL_SOURCE), $error);
            if ($source === null) {
                throw new Failure('Native renderer archive has no protocol source: ' . $error);
            }
            $archiveProtocol = substr(hash('sha256', $source), 0, 16);
            $local = Engine::protocolFingerprint($nativeHome);
            if ($local !== null && $local !== $archiveProtocol) {
                // These sources are not the release the archive was built
                // from: the engine is compiled from source instead.
                fwrite(STDERR, "Pam Native {$version} release engine has protocol {$archiveProtocol}, these sources have {$local}; building the engine from source.\n");
                self::cleanUpRenderer($temporary);
                return;
            }
            $marker = Fs::readToString(Fs::join(Fs::join($extracted, $root), Engine::MARKER));
            $archiveEngine = $marker === null ? null : self::recordedEngineFingerprint($marker);
            $localEngine = Engine::sourceFingerprint($nativeHome);
            if ($archiveEngine !== null && $localEngine !== null && $archiveEngine !== $localEngine) {
                // Same protocol, different engine sources: compile these.
                fwrite(STDERR, "Pam Native {$version} release engine was built from engine sources {$archiveEngine}, these sources are {$localEngine}; building the engine from source.\n");
                self::cleanUpRenderer($temporary);
                return;
            }
            foreach (Runtime::ABIS as [, $target]) {
                $relative = 'target/' . $target . '/release/libpam_native_engine.a';
                $file = Fs::join(Fs::join($extracted, $root), $relative);
                clearstatcache();
                if (!file_exists($file) && !is_link($file)) {
                    throw new Failure('cannot inspect ' . Fs::display($file) . ': ' . Fs::errorText($file));
                }
                if (is_link($file) || !is_file($file) || filesize($file) === 0) {
                    throw new Failure('Native renderer engine is not a regular file: ' . Fs::display($file));
                }
                $destination = Fs::join($nativeHome, $relative);
                $error = Fs::makeDirAll(dirname($destination));
                if ($error !== null) {
                    throw new Failure('cannot create engine directory: ' . $error);
                }
                $staged = substr($destination, 0, -strlen('.a')) . '.a.tmp-' . getmypid();
                $error = Fs::copy($file, $staged);
                if ($error !== null) {
                    throw new Failure('cannot stage ' . Fs::display($destination) . ': ' . $error);
                }
                error_clear_last();
                if (!@rename($staged, $destination)) {
                    throw new Failure('cannot activate ' . Fs::display($destination) . ': ' . Fs::lastError($destination));
                }
            }
            $engineMarker = $version . "\nprotocol=" . $archiveProtocol . "\n" . ($archiveEngine === null ? '' : 'engine=' . $archiveEngine . "\n");
            Fs::writeAtomic(Fs::join($nativeHome, Engine::MARKER), $engineMarker);
        } catch (Failure $failure) {
            Fs::removeDirAll($temporary);
            throw $failure;
        }
        self::cleanUpRenderer($temporary);
    }

    private static function cleanUpRenderer(string $temporary): void
    {
        $error = Fs::removeDirAll($temporary);
        if ($error !== null) {
            throw new Failure('Native renderer installed, but temporary files remain: ' . $error);
        }
    }

    private static function createDirectory(string $path): void
    {
        error_clear_last();
        if (!@mkdir($path, 0777)) {
            throw new Failure('cannot create ' . Fs::display($path) . ': ' . Fs::lastError($path));
        }
    }

    /** The `engine=` fingerprint a marker records, when it has one. */
    private static function recordedEngineFingerprint(string $marker): ?string
    {
        foreach (Engine::lines($marker) as $line) {
            $line = Tools::trim($line);
            if (str_starts_with($line, 'engine=')) {
                $engine = substr($line, strlen('engine='));
                return $engine === '' ? null : $engine;
            }
        }

        return null;
    }

    /** `download_release_asset`: curl from PATH, bounded. */
    private static function download(string $url, string $destination, int $maximumBytes): void
    {
        if (str_starts_with($url, 'https://')) {
            $arguments = ['--proto', '=https', '--tlsv1.2', '--fail', '--silent', '--show-error', '--location'];
        } elseif (getenv('PAM_RELEASE_BASE_URL') !== false) {
            $arguments = ['--fail', '--silent', '--show-error', '--location'];
        } else {
            throw new Failure('refusing a non-HTTPS Android runtime asset');
        }
        $status = Process::status('curl', [...$arguments, '--max-filesize', (string) $maximumBytes, '--output', $destination, $url]);
        if (is_string($status)) {
            throw new Failure('cannot download ' . $url . ': ' . $status);
        }
        if ($status !== 0) {
            throw new Failure('download of ' . $url . ' failed with ' . Rust::exitStatus($status));
        }
    }

    /** `verify_release_checksum`: `<sha256>  <asset>` and a matching archive. */
    private static function verifyChecksum(string $archive, string $checksum, string $asset): void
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

    /** Renderer archive entries stay under its exact release root. */
    public static function safeRendererPath(string $path, string $root): bool
    {
        return Fs::startsWith($path, $root) && self::normalOnly($path);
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
