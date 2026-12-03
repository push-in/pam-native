<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Support\Fs;

/**
 * Which files of a Composer SDK package stay out of app bundles
 * (`bundle_paths.rs`). The Composer SDK includes host tooling beside PHP;
 * devices only need the PHP SDK. Scoped to our own packages so application
 * resources and third-party packages survive untouched.
 */
final class BundlePaths
{
    /**
     * `cli` is the developer CLI when a Composer path repository installs
     * packages/native itself as the package root.
     */
    private const array CORE_HOST_DIRECTORIES = ['certification', 'crates', 'editors', 'engine', 'ios-host', 'native', 'runtime', 'cli'];
    private const array PLUGIN_HOST_DIRECTORIES = ['android', 'ios', 'tests', 'docs', 'benchmarks', 'scripts', 'examples'];
    private const array HOST_ONLY_EXTENSIONS = ['md', 'kt', 'kts', 'swift', 'py', 'sh', 'patch', 'neon', 'gradle', 'entitlements', 'stub'];

    /** `is_sdk_host_material` for a project-relative path. */
    public static function isSdkHostMaterial(string $path): bool
    {
        return self::isSdkHostMaterialParts(self::parts($path));
    }

    /**
     * `isSdkHostMaterial` for a path already split like `parts()` (lets a
     * directory walk extend its directory's parts instead of re-splitting).
     *
     * @param list<string> $parts
     */
    public static function isSdkHostMaterialParts(array $parts): bool
    {
        if (count($parts) < 2 || $parts[0] !== 'vendor' || $parts[1] !== 'pushinbr') {
            return false;
        }
        $parts = array_slice($parts, 2);
        if (count($parts) < 2) {
            return false;
        }
        $package = array_shift($parts);
        $name = array_pop($parts);
        $directories = $parts;
        if ($package === 'pam-native' && self::isCoreHostDirectory($directories, $name)) {
            return true;
        }
        // Plugin native sources are compiled from the project's vendor tree
        // (`sourceDirs`/`resourceDirs` point there), never from the bundle.
        return ($directories !== [] && in_array($directories[0], self::PLUGIN_HOST_DIRECTORIES, true))
            || self::isHostOnlyFile($name);
    }

    /** @param list<string> $directories */
    /**
     * The directory half of isSdkHostMaterialParts() for a directory walk:
     * true when every child of the directory `$parts` is SDK host material,
     * whatever its name.
     *
     * @param list<string> $parts
     */
    public static function isHostDirectory(array $parts): bool
    {
        if (count($parts) < 4 || $parts[0] !== 'vendor' || $parts[1] !== 'pushinbr') {
            return false;
        }
        $directories = array_slice($parts, 3);

        return ($parts[2] === 'pam-native' && self::isCoreHostDirectory($directories, ''))
            || in_array($directories[0], self::PLUGIN_HOST_DIRECTORIES, true);
    }

    /**
     * The name half: whether `$name` is host material inside the directory
     * `$parts` (vendor/pushinbr/<package>/...) that isHostDirectory()
     * rejected.
     *
     * @param list<string> $parts
     */
    public static function isHostChild(array $parts, string $name): bool
    {
        if ($parts[2] === 'pam-native' && ($name === 'Cargo.lock' || $name === 'Cargo.toml'
            || (count($parts) === 3 && in_array($name, self::CORE_HOST_DIRECTORIES, true)))) {
            return true;
        }

        return self::isHostOnlyFile($name);
    }

    private static function isCoreHostDirectory(array $directories, string $name): bool
    {
        $first = $directories[0] ?? $name;
        if (in_array($first, self::CORE_HOST_DIRECTORIES, true)) {
            return true;
        }
        $prefix = static fn (string ...$expected): bool => array_slice($directories, 0, count($expected)) === $expected;

        // The web/TV compiler is not autoloaded on Android or iOS; the
        // developer CLI runs on the build host only. bin/ stays: the PAM
        // toolchain resolves the package's Composer scripts there.
        return $prefix('packages', 'web')
            || $prefix('packages', 'native', 'cli')
            || $prefix('packages', 'native', 'tests')
            || $prefix('packages', 'native', 'benchmarks')
            || $name === 'Cargo.lock'
            || $name === 'Cargo.toml';
    }

    /** Documentation, licences, lock files and build/tooling sources. */
    private static function isHostOnlyFile(string $name): bool
    {
        $upper = strtoupper($name);

        return str_starts_with($upper, 'LICENSE')
            || str_starts_with($upper, 'LICENCE')
            || $name === 'composer.lock'
            || str_starts_with($name, 'phpstan')
            || in_array(self::nameExtension($name), self::HOST_ONLY_EXTENSIONS, true);
    }

    /** Fs::extension() of one path component (no separator, not `.` or `..`). */
    public static function nameExtension(string $name): ?string
    {
        $dot = strrpos($name, '.');

        return $dot === false || $dot === 0 ? null : substr($name, $dot + 1);
    }

    /**
     * `Path::iter()` of a relative path as UTF-8 strings (`""` for a
     * component that is not valid UTF-8).
     *
     * @return list<string>
     */
    private static function parts(string $path): array
    {
        if (preg_match('//u', $path) === 1) {
            return array_column(Fs::components($path), 1);
        }
        $parts = [];
        foreach (Fs::components($path) as [, $value]) {
            $parts[] = preg_match('//u', $value) === 1 ? $value : '';
        }

        return $parts;
    }
}
