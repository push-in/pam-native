<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Support\Fs;

/** The CLI's identifier and value checks (one function per Rust validator). */
final class Validate
{
    public static function applicationId(string $value): bool
    {
        $parts = explode('.', $value);

        return count($parts) >= 2 && self::all($parts, static fn (string $part): bool => preg_match('/^[A-Za-z][A-Za-z0-9_]*$/D', $part) === 1);
    }

    public static function moduleName(string $value): bool
    {
        return $value !== '' && strlen($value) <= 64 && preg_match('/^[a-z0-9._-]+$/D', $value) === 1;
    }

    public static function className(string $value): bool
    {
        $parts = explode('.', $value);

        return count($parts) >= 2 && self::all($parts, static fn (string $part): bool => preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $part) === 1);
    }

    public static function swiftClassName(string $value): bool
    {
        return $value !== '' && strlen($value) <= 240
            && self::all(explode('.', $value), static fn (string $part): bool => preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $part) === 1);
    }

    /** @return array{0: int, 1: int}|null */
    public static function iosVersion(string $value): ?array
    {
        $parts = explode('.', $value);
        if (count($parts) !== 2) {
            return null;
        }
        $major = self::u32($parts[0]);
        $minor = self::u32($parts[1]);

        return $major === null || $minor === null ? null : [$major, $minor];
    }

    /** Rust `str::parse::<u32>()`. */
    public static function u32(string $value): ?int
    {
        if (preg_match('/^\+?[0-9]+$/D', $value) !== 1) {
            return null;
        }
        $digits = ltrim(ltrim($value, '+'), '0');
        if (strlen($digits) > 10 || ($digits !== '' && (int) $digits > 4294967295)) {
            return null;
        }

        return (int) $digits;
    }

    public static function uriScheme(string $value): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9+.-]*$/D', $value) === 1 && strlen($value) <= 64;
    }

    public static function deepLinkHost(string $value): bool
    {
        return $value !== '' && strlen($value) <= 253 && preg_match('/^[A-Za-z0-9.-]+$/D', $value) === 1
            && !str_starts_with($value, '.') && !str_starts_with($value, '-')
            && !str_ends_with($value, '.') && !str_ends_with($value, '-');
    }

    public static function mimeType(string $value): bool
    {
        $slash = strpos($value, '/');
        if ($slash === false) {
            return false;
        }
        $valid = static fn (string $part): bool => $part !== '' && preg_match('/^[A-Za-z0-9!#$&^_.+*-]+$/D', $part) === 1;
        $subtype = substr($value, $slash + 1);

        return $valid(substr($value, 0, $slash)) && ($subtype === '*' || $valid($subtype));
    }

    public static function languageTag(string $value): bool
    {
        $parts = explode('-', $value);
        $language = array_shift($parts);

        return strlen($value) <= 35 && strlen($language) >= 2 && strlen($language) <= 3
            && preg_match('/^[A-Za-z]+$/D', $language) === 1
            && self::all($parts, static fn (string $part): bool => strlen($part) >= 1 && strlen($part) <= 8 && preg_match('/^[A-Za-z0-9]+$/D', $part) === 1);
    }

    public static function bundleIdentifier(string $value): bool
    {
        $parts = explode('.', $value);

        return strlen($value) <= 155 && count($parts) >= 2
            && self::all($parts, static fn (string $part): bool => preg_match('/^[A-Za-z0-9-]+$/D', $part) === 1);
    }

    public static function appleIdentifier(string $value): bool
    {
        return $value !== '' && strlen($value) <= 128 && preg_match('/^[A-Za-z_][A-Za-z0-9_.+-]*$/D', $value) === 1;
    }

    public static function bundleSuffix(string $value): bool
    {
        return $value !== '' && strlen($value) <= 120
            && self::all(explode('.', $value), static fn (string $part): bool => preg_match('/^[a-z0-9-]+$/D', $part) === 1);
    }

    public static function composerPackage(string $value): bool
    {
        $parts = explode('/', $value);

        return count($parts) === 2 && self::composerPart($parts[0]) && self::composerPart($parts[1]);
    }

    private static function composerPart(string $value): bool
    {
        return $value !== '' && strlen($value) <= 96 && preg_match('/^[a-z0-9._-]+$/D', $value) === 1;
    }

    public static function phpClassName(string $value): bool
    {
        return !str_starts_with($value, '\\')
            && self::all(explode('\\', $value), static fn (string $part): bool => preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $part) === 1);
    }

    public static function androidPermission(string $value): bool
    {
        if (!str_starts_with($value, 'android.permission.')) {
            return false;
        }
        $permission = substr($value, strlen('android.permission.'));
        if ($permission === '' || strlen($value) > 160) {
            return false;
        }
        $parts = explode('.', $permission);
        $last = count($parts) - 1;
        foreach ($parts as $index => $part) {
            $pattern = $index === $last ? '/^[A-Z0-9_]+$/D' : '/^[a-z0-9_]+$/D';
            if (preg_match($pattern, $part) !== 1) {
                return false;
            }
        }

        return true;
    }

    public static function mavenCoordinate(string $value): bool
    {
        $parts = explode(':', $value);

        return count($parts) >= 3 && count($parts) <= 4 && strlen($value) <= 300
            && self::all($parts, static fn (string $part): bool => preg_match('/^[A-Za-z0-9._\-+\[\](),]+$/D', $part) === 1);
    }

    public static function configKey(string $value): bool
    {
        return preg_match('/^[a-z][A-Za-z0-9]*$/D', $value) === 1 && strlen($value) <= 64;
    }

    /** `validate_relative_path`. */
    public static function relativePath(string $path): ?string
    {
        if ($path === '' || str_starts_with($path, '/')) {
            return 'unsafe project-relative path ' . Fs::display($path);
        }
        foreach (Fs::components($path) as [$kind]) {
            if ($kind !== 'normal') {
                return 'unsafe project-relative path ' . Fs::display($path);
            }
        }

        return null;
    }

    /** `validate_composer_install_path`. */
    public static function composerInstallPath(string $path): ?string
    {
        if ($path === '' || str_starts_with($path, '/')) {
            return 'unsafe Composer install path ' . Fs::display($path);
        }

        return null;
    }

    /** `parse_release_version`: `(major, minor, patch)` or the error. */
    public static function releaseVersion(string $value, ?string &$error = null): ?array
    {
        $cut = strcspn($value, '-+');
        $release = substr($value, 0, $cut);
        $numbers = [];
        foreach (explode('.', $release) as $part) {
            $number = self::u32($part);
            if ($number === null) {
                $error = \Pam\Native\Cli\Support\Rust::debug($value) . ' is not a semantic release version';
                return null;
            }
            $numbers[] = $number;
        }
        if (count($numbers) !== 3) {
            $error = \Pam\Native\Cli\Support\Rust::debug($value) . ' must contain major.minor.patch';
            return null;
        }

        return $numbers;
    }

    private static function all(array $values, \Closure $test): bool
    {
        foreach ($values as $value) {
            if (!$test((string) $value)) {
                return false;
            }
        }

        return true;
    }
}
