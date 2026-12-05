<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/**
 * `pam-native-layout` (engine/tools/pam_native_layout.c): the C engine's
 * layout queries for the CLI. PAM_NATIVE_LAYOUT names a built helper;
 * otherwise it is compiled once from the engine sources into the user cache,
 * keyed by their fingerprint.
 */
final class LayoutHelper
{
    private const array FLAGS = [
        '-std=c11', '-O2', '-ffp-contract=off', '-fno-fast-math', '-w',
    ];

    public static function path(): string
    {
        $configured = getenv('PAM_NATIVE_LAYOUT');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        $sources = self::sources();
        $fingerprint = Engine::sourceFingerprint($sources) ?? 'unknown';
        $tool = (string) Fs::read($sources . '/engine/tools/pam_native_layout.c');
        $fingerprint = substr(hash('sha256', $fingerprint . "\n" . $tool), 0, 16);
        $cache = self::cacheRoot() . '/pam-native-layout-' . $fingerprint;
        if (is_file($cache) && is_executable($cache)) {
            return $cache;
        }
        self::build($sources, $cache);

        return $cache;
    }

    /** The SDK checkout that ships the engine sources. */
    private static function sources(): string
    {
        $candidates = [];
        $configured = getenv('PAM_NATIVE_HOME');
        if (is_string($configured) && $configured !== '') {
            $candidates[] = $configured;
        }
        $candidates[] = dirname(__DIR__, 4);
        foreach ($candidates as $candidate) {
            $resolved = Fs::canonicalize($candidate);
            if ($resolved !== null && is_file($resolved . '/engine/src/engine.c') && is_file($resolved . '/engine/tools/pam_native_layout.c')) {
                return $resolved;
            }
        }

        throw new Failure('safe-area-lint needs the engine sources (engine/src); set PAM_NATIVE_HOME to a Pam Native checkout or PAM_NATIVE_LAYOUT to a built pam-native-layout');
    }

    private static function cacheRoot(): string
    {
        $cache = getenv('XDG_CACHE_HOME');
        if (is_string($cache) && str_starts_with($cache, '/')) {
            return $cache . '/pam-native/tools';
        }
        $home = getenv('HOME');
        if (!is_string($home) || $home === '') {
            throw new Failure('HOME is not set; set PAM_NATIVE_LAYOUT');
        }

        return $home . (PHP_OS_FAMILY === 'Darwin' ? '/Library/Caches' : '/.cache') . '/pam-native/tools';
    }

    private static function build(string $sources, string $destination): void
    {
        Fs::createDirAll(dirname($destination));
        $compiler = getenv('CC');
        $compiler = is_string($compiler) && $compiler !== '' ? $compiler : 'cc';
        $files = glob($sources . '/engine/src/*.c') ?: [];
        sort($files, SORT_STRING);
        $temporary = $destination . '.tmp-' . getmypid();
        $output = Process::output($compiler, [
            ...self::FLAGS,
            '-I' . $sources . '/engine/include',
            '-I' . $sources . '/engine/src',
            '-I' . $sources . '/native',
            $sources . '/engine/tools/pam_native_layout.c',
            ...$files,
            '-o', $temporary,
            '-lm', '-lpthread',
        ]);
        if (is_string($output)) {
            throw new Failure('cannot start the C compiler ' . $compiler . ' to build pam-native-layout: ' . $output);
        }
        if ($output['status'] !== 0 || !is_file($temporary)) {
            @unlink($temporary);
            throw new Failure("cannot build pam-native-layout:\n" . Rust::lossy($output['stderr']));
        }
        chmod($temporary, 0755);
        if (!@rename($temporary, $destination)) {
            @unlink($temporary);
            throw new Failure('cannot activate ' . Fs::display($destination) . ': ' . Fs::lastError($destination));
        }
    }
}
