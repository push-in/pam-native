<?php

declare(strict_types=1);

namespace Pam\Native\Tooling;

/**
 * Source paths `pam-native-format` checks when it is given none, in the order
 * `pam format` and `pam lint` use for every other project
 * (`Pam\Cli\Ecosystem\Quality::defaultSources()` in push-in/pam):
 * `sources` in pam.json, else the existing PSR-4 directories of
 * composer.json (`autoload` and `autoload-dev`), else `src/` or `app/`.
 *
 * Paths are relative to the project and stay inside it: absolute paths and
 * `..` components are ignored, and so is `vendor/`.
 */
final class FormatSources
{
    /** @return list<string> */
    public static function forProject(string $root): array
    {
        $sources = [];
        $declared = self::readJson($root, 'pam.json')['sources'] ?? null;
        if (is_array($declared)) {
            foreach ($declared as $path) {
                $path = self::relative($path);
                if ($path !== null && !in_array($path, $sources, true)) {
                    $sources[] = $path;
                }
            }
            if ($sources !== []) {
                return $sources;
            }
        }

        $manifest = self::readJson($root, 'composer.json');
        foreach (['autoload', 'autoload-dev'] as $section) {
            $mappings = $manifest[$section]['psr-4'] ?? null;
            if (!is_array($mappings)) {
                continue;
            }
            foreach ($mappings as $value) {
                foreach (is_array($value) ? $value : [$value] as $path) {
                    $path = self::relative($path);
                    if ($path === null || $path === 'vendor' || str_starts_with($path, 'vendor/')
                        || !is_dir(self::join($root, $path)) || in_array($path, $sources, true)) {
                        continue;
                    }
                    $sources[] = $path;
                }
            }
        }

        if ($sources === []) {
            foreach (['src', 'app'] as $fallback) {
                if (is_dir(self::join($root, $fallback))) {
                    return [$fallback];
                }
            }
        }

        return $sources;
    }

    /** @return array<array-key, mixed>|null */
    private static function readJson(string $root, string $name): ?array
    {
        $source = @file_get_contents(self::join($root, $name));
        $value = $source === false ? null : json_decode($source, true);

        return is_array($value) ? $value : null;
    }

    private static function relative(mixed $path): ?string
    {
        if (!is_string($path)) {
            return null;
        }
        $trimmed = rtrim($path, '/');
        if ($trimmed === '') {
            return '.';
        }
        if ($trimmed[0] === '/' || str_contains($trimmed, "\0")) {
            return null;
        }
        foreach (explode('/', $trimmed) as $component) {
            if ($component === '..') {
                return null;
            }
        }

        return $trimmed;
    }

    private static function join(string $root, string $path): string
    {
        return $path === '.' ? $root : rtrim($root, '/') . '/' . $path;
    }
}
