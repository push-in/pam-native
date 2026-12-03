<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;

/**
 * Typed routes from `routes.php`: runs the PHP route compiler and derives
 * Android app links and iOS associated domains/URL schemes from the paths.
 */
final class Routes
{
    public const string MANIFEST_PATH = '.pam-native/routes.manifest.json';

    /** `/chat/{id}` -> `/chat/`, `/settings` -> `/settings`, `/` and `/{slug}` -> null. */
    public static function pathPrefix(string $path): ?string
    {
        $brace = strpos($path, '{');
        $cut = $brace === false ? $path : substr($path, 0, $brace);

        return $cut === '' || $cut === '/' || !str_starts_with($cut, '/') ? null : $cut;
    }

    /**
     * Android links for the configured schemes and hosts, sorted like the
     * Rust `BTreeSet<DerivedLink>`.
     *
     * @return list<array{scheme: string, host: ?string, path_prefix: ?string, auto_verify: bool}>
     */
    public static function deriveLinks(array $options, array $manifest): array
    {
        $links = [];
        foreach ($options['schemes'] as $scheme) {
            $links[] = ['scheme' => $scheme, 'host' => null, 'path_prefix' => null, 'auto_verify' => false];
        }
        $prefixes = [];
        foreach ($manifest['routes'] as $route) {
            if (!$route['linkable']) {
                continue;
            }
            foreach ([...($route['path'] === null ? [] : [$route['path']]), ...$route['aliases']] as $path) {
                $prefix = self::pathPrefix($path);
                if ($prefix !== null) {
                    $prefixes[$prefix] = true;
                }
            }
        }
        $prefixes = array_map('strval', array_keys($prefixes));
        usort($prefixes, strcmp(...));
        foreach ($options['hosts'] as $host) {
            foreach ($prefixes as $prefix) {
                $links[] = ['scheme' => 'https', 'host' => $host, 'path_prefix' => $prefix, 'auto_verify' => $options['auto_verify']];
            }
        }
        usort($links, self::compareLinks(...));
        $unique = [];
        foreach ($links as $link) {
            if ($unique === [] || self::compareLinks(end($unique), $link) !== 0) {
                $unique[] = $link;
            }
        }

        return $unique;
    }

    private static function compareLinks(array $left, array $right): int
    {
        $option = static fn (?string $a, ?string $b): int => $a === null ? ($b === null ? 0 : -1) : ($b === null ? 1 : strcmp($a, $b));

        return strcmp($left['scheme'], $right['scheme'])
            ?: $option($left['host'], $right['host'])
            ?: $option($left['path_prefix'], $right['path_prefix'])
            ?: ((int) $left['auto_verify'] <=> (int) $right['auto_verify']);
    }

    /** @return list<string> */
    public static function associatedDomains(array $options): array
    {
        return array_map(static fn (string $host): string => 'applinks:' . $host, $options['hosts']);
    }

    /** Appends values, skipping case-insensitive (ASCII) duplicates. */
    public static function mergeUnique(array $existing, array $additions): array
    {
        foreach ($additions as $value) {
            $duplicate = false;
            foreach ($existing as $current) {
                if (strcasecmp($current, $value) === 0) {
                    $duplicate = true;
                    break;
                }
            }
            if (!$duplicate) {
                $existing[] = $value;
            }
        }

        return $existing;
    }

    public static function readManifest(string $path): array
    {
        $contents = Fs::readToString($path, $error);
        if ($contents === null) {
            throw new Failure('cannot read route manifest ' . Fs::display($path) . ': ' . $error);
        }
        try {
            $manifest = Deserializer::fromStr($contents, Schema::routeManifest());
        } catch (JsonError $error) {
            throw new Failure('invalid route manifest ' . Fs::display($path) . ': ' . $error->getMessage());
        }
        if ($manifest['version'] !== 1) {
            throw new Failure('unsupported route manifest version ' . $manifest['version'] . ' in ' . Fs::display($path));
        }

        return $manifest;
    }

    /**
     * Compiles `routes.php` (typed helpers, manifest and literal navigation
     * checks). Null for apps without routes.php.
     */
    public static function compile(string $root, array $options): ?array
    {
        $file = Fs::join($root, $options['file']);
        if (!is_file($file)) {
            return null;
        }
        $manifestPath = Fs::join($root, self::MANIFEST_PATH);
        if (getenv('PAM_NATIVE_SKIP_ROUTES') !== false) {
            return is_file($manifestPath) ? self::readManifest($manifestPath) : null;
        }
        $compiler = Fs::join($root, 'vendor/bin/pam-native-routes');
        if (!is_file($compiler)) {
            throw new Failure(Fs::display($file) . ' exists but ' . Fs::display($compiler) . ' is missing; run `pam composer install`');
        }
        $program = HostPhp::program();
        $arguments = [
            $compiler,
            $file,
            Fs::join($root, $options['output']),
            '--namespace=' . $options['namespace'],
            '--manifest=' . Fs::display($manifestPath),
        ];
        $stamp = RouteStamp::forCompile($root, $program, $arguments, Fs::join($root, $options['output']), $manifestPath);
        if ($stamp->current()) {
            return $stamp->manifestData ?? self::readManifest($manifestPath);
        }
        $output = Process::output($program, [...$arguments, '--deps=' . $stamp->depsPath], $root, HostPhp::compilerEnvironment());
        if (is_string($output)) {
            throw new Failure('cannot start the route compiler: ' . $output);
        }
        if ($output['status'] !== 0) {
            $stamp->forget();
            throw new Failure("route compilation failed:\n" . \Pam\Native\Cli\Support\Rust::lossy($output['stdout'])
                . \Pam\Native\Cli\Support\Rust::lossy($output['stderr']));
        }
        $manifest = self::readManifest($manifestPath);
        $stamp->record($manifest);

        return $manifest;
    }
}
