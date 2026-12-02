<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Support\Fs;
use Pam\Native\Protocol;

/** The prebuilt engine archives next to the SDK and their version marker. */
final class Engine
{
    public const string MARKER = 'target/pam-native-engine-version';
    private const string PROTOCOL_SOURCE = 'engine/include/pam_native_keys.h';
    private const array SOURCES = ['engine/include', 'engine/src', 'native/pam_native_engine.h'];

    public static function path(string $nativeHome, string $target): string
    {
        return Fs::join($nativeHome, 'target/' . $target . '/release/libpam_native_engine.a');
    }

    /** A `.git` directory or worktree file: the engine is built locally. */
    public static function isSourceCheckout(string $nativeHome): bool
    {
        return file_exists(Fs::join($nativeHome, '.git'));
    }

    public static function readyAt(string $nativeHome, string $target): bool
    {
        if (!is_file(self::path($nativeHome, $target))) {
            return false;
        }
        if (self::isSourceCheckout($nativeHome)) {
            return true;
        }
        $marker = Fs::readToString(Fs::join($nativeHome, self::MARKER));

        return $marker !== null && self::markerMatches($marker, $nativeHome, false);
    }

    public static function protocolFingerprint(string $nativeHome): ?string
    {
        $source = Fs::read(Fs::join($nativeHome, self::PROTOCOL_SOURCE));

        return $source === null ? null : substr(hash('sha256', $source), 0, 16);
    }

    /** sha256 of the sorted `sha256sum` listing of the engine sources, 16 hex digits. */
    public static function sourceFingerprint(string $nativeHome): ?string
    {
        if (!is_dir(Fs::join($nativeHome, 'engine/src'))) {
            return null;
        }
        $files = [];
        foreach (self::SOURCES as $source) {
            $path = Fs::join($nativeHome, $source);
            if (is_dir($path)) {
                $listed = self::filesIn($path);
                if ($listed === null) {
                    return null;
                }
                array_push($files, ...$listed);
            } elseif (is_file($path)) {
                $files[] = $path;
            }
        }
        $relative = [];
        foreach ($files as $file) {
            $relative[] = [substr($file, strlen(rtrim($nativeHome, '/')) + 1), $file];
        }
        usort($relative, static fn (array $left, array $right): int => strcmp($left[0], $right[0]));
        $listing = '';
        foreach ($relative as [$name, $file]) {
            $bytes = Fs::read($file);
            if ($bytes === null) {
                return null;
            }
            $listing .= hash('sha256', $bytes) . '  ' . $name . "\n";
        }

        return substr(hash('sha256', $listing), 0, 16);
    }

    /** @return list<string>|null every non-directory entry below `$root` */
    private static function filesIn(string $root): ?array
    {
        $entries = @scandir($root);
        if ($entries === false) {
            return null;
        }
        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $root . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $nested = self::filesIn($path);
                if ($nested === null) {
                    return null;
                }
                array_push($files, ...$nested);
            } else {
                $files[] = $path;
            }
        }

        return $files;
    }

    /** `engine_marker_for`: version, protocol and, with the sources, their fingerprint. */
    public static function markerFor(string $nativeHome, string $version, string $protocol): string
    {
        $marker = $version . "\nprotocol=" . $protocol . "\n";
        $engine = self::sourceFingerprint($nativeHome);

        return $engine === null ? $marker : $marker . 'engine=' . $engine . "\n";
    }

    /** Rust `str::split_whitespace`. @return list<string> */
    public static function whitespaceSplit(string $text): array
    {
        $space = '[\x{9}-\x{d}\x{20}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]+';

        return preg_split('/' . $space . '/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public static function markerMatches(string $marker, string $nativeHome, bool $requireSource): bool
    {
        $lines = array_map(Tools::trim(...), self::lines($marker));
        if (($lines[0] ?? null) !== Protocol::SDK_VERSION) {
            return false;
        }
        $protocol = self::protocolFingerprint($nativeHome);
        if ($protocol !== null && !in_array('protocol=' . $protocol, $lines, true)) {
            return false;
        }
        $expected = self::sourceFingerprint($nativeHome);
        if ($expected === null) {
            return true;
        }
        foreach ($lines as $line) {
            if (str_starts_with($line, 'engine=')) {
                return substr($line, strlen('engine=')) === $expected;
            }
        }

        return !$requireSource;
    }

    /**
     * Rust `str::lines`: split on `\n`, drop one trailing `\r` per line and
     * the empty piece after a final newline.
     *
     * @return list<string>
     */
    public static function lines(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $lines = explode("\n", $text);
        if (end($lines) === '') {
            array_pop($lines);
        }

        return array_map(static fn (string $line): string => str_ends_with($line, "\r") ? substr($line, 0, -1) : $line, $lines);
    }
}
