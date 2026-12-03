<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Support\Process;

/** The host PHP that compiles routes and components (`host_php`). */
final class HostPhp
{
    public static function program(): string
    {
        foreach (['PAM_NATIVE_PHP', 'PAM_PHP'] as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return Tools::commandExists('pam') ? 'pam' : 'php';
    }

    /**
     * PAM runs package executables with `PHP_INI_SCAN_DIR=""`; the host PHP
     * gets its own configuration back.
     *
     * @return array<string, null>|null
     */
    public static function environment(): ?array
    {
        return getenv('PHP_INI_SCAN_DIR') === '' ? ['PHP_INI_SCAN_DIR' => null] : null;
    }

    /**
     * `environment()` plus the OPcache file cache for short build-time PHP
     * runs (the route compiler loads the same screens and Composer classes on
     * every command). The settings come from an extra ini scan directory, so
     * they reach `php` and the PAM runtime alike, and are ignored by a PHP
     * without OPcache. Timestamps are validated on every run and OPcache never
     * caches a file modified in the last two seconds, so edits always count.
     * `PAM_NATIVE_OPCACHE=0` turns it off.
     *
     * @return array<string, string|null>|null
     */
    public static function compilerEnvironment(): ?array
    {
        $environment = self::environment();
        $directory = getenv('PAM_NATIVE_OPCACHE') === '0' ? null : self::opcacheIniDirectory();
        if ($directory === null) {
            return $environment;
        }
        $scan = getenv('PHP_INI_SCAN_DIR');
        $extra = getenv('PAM_PHP_INI_SCAN_DIR');

        return [
            ...($environment ?? []),
            // An empty entry keeps PHP's own scan directory.
            'PHP_INI_SCAN_DIR' => (is_string($scan) ? $scan : '') . PATH_SEPARATOR . $directory,
            // The PAM runtime launcher sets PHP_INI_SCAN_DIR itself and appends this one.
            'PAM_PHP_INI_SCAN_DIR' => (is_string($extra) && $extra !== '' ? $extra . PATH_SEPARATOR : '') . $directory,
        ];
    }

    private static function opcacheIniDirectory(): ?string
    {
        $cache = getenv('XDG_CACHE_HOME');
        if (!is_string($cache) || !str_starts_with($cache, '/')) {
            $home = getenv(PHP_OS_FAMILY === 'Windows' ? 'LOCALAPPDATA' : 'HOME');
            if (!is_string($home) || $home === '') {
                return null;
            }
            $cache = PHP_OS_FAMILY === 'Windows' ? $home : $home . '/.cache';
        }
        $root = $cache . '/pam-native';
        $files = $root . '/opcache';
        $directory = $root . '/php.d';
        $ini = $directory . '/90-pam-native-opcache.ini';
        $contents = "; Written by the PAM Native CLI for its build-time PHP runs.\n"
            . "opcache.enable_cli=1\nopcache.file_cache=\"{$files}\"\nopcache.file_cache_only=1\n"
            . "opcache.validate_timestamps=1\nopcache.revalidate_freq=0\nopcache.file_update_protection=2\n";
        if (@file_get_contents($ini) === $contents) {
            return $directory;
        }
        foreach ([$files, $directory] as $path) {
            if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) {
                return null;
            }
        }
        $temporary = $ini . '.tmp-' . getmypid();
        if (@file_put_contents($temporary, $contents) === false || !@rename($temporary, $ini)) {
            @unlink($temporary);
            return null;
        }

        return $directory;
    }
}
