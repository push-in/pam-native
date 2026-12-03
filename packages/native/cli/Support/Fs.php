<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Support;

/**
 * File system calls with Rust's error texts (`No such file or directory
 * (os error 2)`), since the messages are part of the CLI output.
 */
final class Fs
{
    private const array ERRORS = [
        2 => 'No such file or directory',
        13 => 'Permission denied',
        17 => 'File exists',
        20 => 'Not a directory',
        21 => 'Is a directory',
        36 => 'File name too long',
        40 => 'Too many levels of symbolic links',
        98 => 'Address already in use',
        99 => 'Cannot assign requested address',
    ];

    public static function osError(int $code): string
    {
        return (self::ERRORS[$code] ?? 'Unknown error ' . $code) . ' (os error ' . $code . ')';
    }

    /** The errno a failed open/stat/realpath of `$path` reports. */
    public static function errno(string $path): int
    {
        if ($path === '') {
            return 2;
        }
        $absolute = str_starts_with($path, '/');
        $parts = explode('/', $path);
        $current = $absolute ? '/' : '';
        $last = count($parts) - 1;
        foreach ($parts as $index => $part) {
            if ($part === '' && $index !== $last) {
                continue;
            }
            $current = $current === '' ? $part : rtrim($current, '/') . '/' . $part;
            if ($part === '' && $index === $last) {
                // A trailing slash requires a directory.
                return is_dir($current) ? 0 : (file_exists($current) ? 20 : 2);
            }
            if (strlen($part) > 255) {
                return 36;
            }
            if (is_link($current) && !file_exists($current)) {
                $target = @readlink($current);
                return $target !== false && self::isLoop($current) ? 40 : 2;
            }
            if (!file_exists($current)) {
                $parent = dirname($current);
                if ($parent !== $current && is_dir($parent) && !is_executable($parent)) {
                    return 13;
                }
                return 2;
            }
            if ($index !== $last && !is_dir($current)) {
                return 20;
            }
        }

        return 13;
    }

    private static function isLoop(string $link): bool
    {
        $seen = [];
        $current = $link;
        for ($depth = 0; $depth < 41 && is_link($current); $depth++) {
            if (isset($seen[$current])) {
                return true;
            }
            $seen[$current] = true;
            $target = readlink($current);
            if ($target === false) {
                return false;
            }
            $current = str_starts_with($target, '/') ? $target : dirname($current) . '/' . $target;
        }

        return $depth >= 41;
    }

    public static function errorText(string $path): string
    {
        return self::osError(self::errno($path));
    }

    /**
     * The io error of the PHP file call that just failed, from its warning
     * (`mkdir(): Permission denied`), else diagnosed from `$path`.
     */
    public static function lastError(string $path): string
    {
        $message = error_get_last()['message'] ?? '';
        foreach (self::ERRORS as $code => $text) {
            if (str_ends_with($message, ': ' . $text)) {
                return self::osError($code);
            }
        }

        return self::errorText($path);
    }

    /** `fs::canonicalize`, or the io error text. */
    public static function canonicalize(string $path, ?string &$error = null): ?string
    {
        clearstatcache();
        $resolved = $path === '' ? false : realpath($path);
        if ($resolved === false) {
            $error = self::errorText($path);
            return null;
        }

        return $resolved;
    }

    /** `fs::read`, or the io error text. */
    public static function read(string $path, ?string &$error = null): ?string
    {
        if (is_dir($path)) {
            $error = self::osError(21);
            return null;
        }
        $contents = is_file($path) && is_readable($path) ? @file_get_contents($path) : false;
        if ($contents === false) {
            $error = self::errorText($path);
            return null;
        }

        return $contents;
    }

    /** `fs::read_to_string`, or the io error text. */
    public static function readToString(string $path, ?string &$error = null): ?string
    {
        $contents = self::read($path, $error);
        if ($contents !== null && preg_match('//u', $contents) !== 1) {
            $error = 'stream did not contain valid UTF-8';
            return null;
        }

        return $contents;
    }

    /** Rust `Path::display()`. */
    public static function display(string $path): string
    {
        return Rust::lossy($path);
    }

    /** Rust `Path::join` for a relative or absolute second path. */
    public static function join(string $base, string $path): string
    {
        if ($path === '') {
            return str_ends_with($base, '/') ? $base : $base . '/';
        }
        if (str_starts_with($path, '/') || $base === '') {
            return $path;
        }

        return str_ends_with($base, '/') ? $base . $path : $base . '/' . $path;
    }

    /**
     * Rust `Path::components()`: `RootDir`, `CurDir` (only leading), `ParentDir`
     * and `Normal` parts.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function components(string $path): array
    {
        $components = [];
        if (str_starts_with($path, '/')) {
            $components[] = ['root', '/'];
        }
        $parts = explode('/', $path);
        foreach ($parts as $index => $part) {
            if ($part === '') {
                continue;
            }
            if ($part === '.') {
                if ($index === 0 && $components === []) {
                    $components[] = ['cur', '.'];
                }
                continue;
            }
            $components[] = [$part === '..' ? 'parent' : 'normal', $part];
        }

        return $components;
    }

    /** Rust `Path::extension()`. */
    public static function extension(string $path): ?string
    {
        $components = self::components($path);
        $last = end($components);
        if ($last === false || $last[0] !== 'normal') {
            return null;
        }
        $name = $last[1];
        $dot = strrpos($name, '.');
        if ($dot === false || $dot === 0) {
            return null;
        }

        return substr($name, $dot + 1);
    }

    /** Rust `Path::file_name()`. */
    public static function fileName(string $path): ?string
    {
        $components = self::components($path);
        $last = end($components);

        return $last !== false && $last[0] === 'normal' ? $last[1] : null;
    }

    /** Rust `Path::starts_with` (whole components). */
    public static function startsWith(string $path, string $base): bool
    {
        $left = self::components($path);
        $right = self::components($base);
        if (count($right) > count($left)) {
            return false;
        }
        foreach ($right as $index => $component) {
            if ($left[$index] !== $component) {
                return false;
            }
        }

        return true;
    }

    /** Path equality by components (`PathBuf == PathBuf`). */
    public static function same(string $left, string $right): bool
    {
        return self::components($left) === self::components($right);
    }

    /** `write_atomic`: unchanged files are left alone. */
    public static function writeAtomic(string $path, string $contents): void
    {
        clearstatcache(true, $path);
        if (is_file($path) && filesize($path) === strlen($contents) && @file_get_contents($path) === $contents) {
            return;
        }
        $parent = dirname($path);
        self::createDirAll($parent);
        $temporary = $parent . '/.' . Rust::lossy(basename($path)) . '.pam-tmp-' . getmypid();
        error_clear_last();
        if (@file_put_contents($temporary, $contents) === false) {
            throw new \Pam\Native\Cli\Failure('cannot write ' . self::display($temporary) . ': ' . self::lastError($temporary));
        }
        if (!@rename($temporary, $path)) {
            throw new \Pam\Native\Cli\Failure('cannot activate ' . self::display($path) . ': ' . self::lastError($path));
        }
    }

    /**
     * `fs::read_dir`: entry names in directory order (not sorted, without
     * `.` and `..`), or null with the io error text.
     *
     * @return list<string>|null
     */
    public static function readDir(string $path, ?string &$error = null): ?array
    {
        clearstatcache();
        if (!is_dir($path)) {
            $error = file_exists($path) ? self::osError(20) : self::errorText($path);
            return null;
        }
        error_clear_last();
        $handle = @opendir($path);
        if ($handle === false) {
            $error = self::lastError($path);
            return null;
        }
        $names = [];
        while (($name = readdir($handle)) !== false) {
            if ($name !== '.' && $name !== '..') {
                $names[] = $name;
            }
        }
        closedir($handle);

        return $names;
    }

    /** `DirEntry::file_type()` (lstat): `link`, `dir`, `file` or `other`. */
    public static function entryType(string $path): string
    {
        if (is_link($path)) {
            return 'link';
        }
        if (is_dir($path)) {
            return 'dir';
        }

        return is_file($path) ? 'file' : 'other';
    }

    /**
     * `fs::copy`: truncates the target and gives it the source permission
     * bits (mtimes are not kept). Returns the io error text on failure.
     */
    public static function copy(string $source, string $target): ?string
    {
        clearstatcache();
        if (!is_file($source)) {
            return is_dir($source) ? 'the source path is neither a regular file nor a symlink to a regular file' : self::errorText($source);
        }
        if (is_dir($target)) {
            return self::osError(21);
        }
        error_clear_last();
        if (!@copy($source, $target)) {
            return self::lastError($target);
        }
        $mode = fileperms($source);
        if ($mode !== false) {
            @chmod($target, $mode & 07777);
        }

        return null;
    }

    /**
     * `copy()` that leaves a target with the same bytes and permission bits
     * alone, so re-syncing a template rewrites only what changed.
     */
    public static function copyChanged(string $source, string $target): ?string
    {
        clearstatcache();
        $sourceStat = @stat($source);
        $targetStat = @lstat($target);
        if ($sourceStat !== false && $targetStat !== false && ($sourceStat['mode'] & 0170000) === 0100000
            && ($targetStat['mode'] & 0170000) === 0100000 && $sourceStat['size'] === $targetStat['size']
            && ($sourceStat['mode'] & 07777) === ($targetStat['mode'] & 07777)) {
            $expected = @file_get_contents($source);
            if (is_string($expected) && $expected === @file_get_contents($target)) {
                return null;
            }
        }

        return self::copy($source, $target);
    }

    /** `fs::remove_dir_all` (symlinks are removed, not followed); the io error text on failure. */
    public static function removeDirAll(string $path): ?string
    {
        clearstatcache();
        if (is_link($path)) {
            error_clear_last();
            return @unlink($path) ? null : self::lastError($path);
        }
        if (!is_dir($path)) {
            return file_exists($path) ? self::osError(20) : self::errorText($path);
        }

        return self::removeTree($path);
    }

    private static function removeTree(string $path): ?string
    {
        $names = self::readDir($path, $error);
        if ($names === null) {
            return $error;
        }
        foreach ($names as $name) {
            $child = $path . '/' . $name;
            if (!is_link($child) && is_dir($child)) {
                $failure = self::removeTree($child);
                if ($failure !== null) {
                    return $failure;
                }
            } else {
                error_clear_last();
                if (!@unlink($child)) {
                    return self::lastError($child);
                }
            }
        }
        error_clear_last();
        if (!@rmdir($path)) {
            return self::lastError($path);
        }

        return null;
    }

    /** `fs::remove_file`; the io error text on failure. */
    public static function removeFile(string $path): ?string
    {
        clearstatcache();
        if (!is_link($path) && is_dir($path)) {
            return self::osError(21);
        }
        error_clear_last();

        return @unlink($path) ? null : self::lastError($path);
    }

    /** `fs::create_dir_all`; the io error text on failure. */
    public static function makeDirAll(string $path): ?string
    {
        clearstatcache();
        if (is_dir($path)) {
            return null;
        }
        error_clear_last();
        if (!@mkdir($path, 0777, true) && !is_dir($path)) {
            return file_exists($path) ? self::osError(17) : self::lastError($path);
        }

        return null;
    }

    /** Rust `Path::cmp` of two relative paths (component by component). */
    public static function compare(string $left, string $right): int
    {
        $a = array_values(array_map(static fn (array $part): string => $part[1], self::components($left)));
        $b = array_values(array_map(static fn (array $part): string => $part[1], self::components($right)));
        $count = min(count($a), count($b));
        for ($index = 0; $index < $count; $index++) {
            $order = strcmp($a[$index], $b[$index]);
            if ($order !== 0) {
                return $order < 0 ? -1 : 1;
            }
        }

        return count($a) <=> count($b);
    }

    public static function createDirAll(string $path): void
    {
        if (is_dir($path)) {
            return;
        }
        error_clear_last();
        if (!@mkdir($path, 0777, true) && !is_dir($path)) {
            throw new \Pam\Native\Cli\Failure('cannot create ' . self::display($path) . ': ' . self::lastError($path));
        }
    }
}
