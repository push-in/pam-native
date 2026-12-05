<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Support\Fs;

/** PAM's PHP runtime catalog and the SDK/PAM home directories. */
final class Runtime
{
    public const array ABIS = [
        ['arm64-v8a', 'aarch64-linux-android'],
        ['armeabi-v7a', 'armv7-linux-androideabi'],
        ['x86', 'i686-linux-android'],
        ['x86_64', 'x86_64-linux-android'],
    ];

    /** @param array<string, mixed> $release */
    private function __construct(
        public readonly string $id,
        public readonly array $release,
        public readonly string $root,
        public readonly string $iosRoot,
        public readonly string $tvosRoot,
    ) {
    }

    /**
     * The configured directory, canonicalized, when it holds the marker file
     * (`native_home`/`pam_home`; bin/pam-native sets both variables).
     */
    private static function home(string $variable, string $marker): ?string
    {
        $configured = getenv($variable);
        $resolved = is_string($configured) ? Fs::canonicalize($configured) : null;

        return $resolved !== null && is_file(Fs::join($resolved, $marker)) ? $resolved : null;
    }

    public static function nativeHome(): string
    {
        return self::home('PAM_NATIVE_HOME', 'android/settings.gradle.kts')
            ?? throw new Failure('Pam Native SDK was not found; set PAM_NATIVE_HOME to its verified installation');
    }

    public static function pamHome(): string
    {
        return self::home('PAM_HOME', 'runtime/catalog.json')
            ?? throw new Failure('PAM runtime catalog was not found; set PAM_HOME');
    }

    public static function catalog(string $pamHome): array
    {
        $path = Fs::join($pamHome, 'runtime/catalog.json');
        $contents = Fs::readToString($path, $error);
        if ($contents === null) {
            throw new Failure('cannot read runtime catalog ' . Fs::display($path) . ': ' . $error);
        }
        try {
            $catalog = Deserializer::fromStr($contents, Schema::runtimeCatalog());
        } catch (JsonError $error) {
            throw new Failure('invalid runtime catalog ' . Fs::display($path) . ': ' . $error->getMessage());
        }
        if ($catalog['schema_version'] !== 1) {
            throw new Failure('unsupported runtime catalog schema ' . $catalog['schema_version'] . '; expected 1');
        }
        if (self::lookup($catalog['channels'], $catalog['default']) === null) {
            throw new Failure('runtime catalog default does not name a channel');
        }

        return $catalog;
    }

    /** Value of a decoded map (sorted `[key, value]` pairs). */
    public static function lookup(array $map, string $key): mixed
    {
        foreach ($map as [$name, $value]) {
            if ($name === $key) {
                return $value;
            }
        }

        return null;
    }

    public static function resolve(array $manifest, string $pamHome): self
    {
        $catalog = self::catalog($pamHome);
        $id = self::lookup($catalog['channels'], $manifest['runtime']['php'])
            ?? throw new Failure('PHP ' . $manifest['runtime']['php'] . ' has no ' . $manifest['runtime']['channel'] . ' runtime in this Pam Native SDK');
        $release = self::lookup($catalog['releases'], $id)
            ?? throw new Failure('runtime catalog points to missing release ' . $id);

        return new self(
            $id,
            $release,
            Fs::join(Fs::join($pamHome, 'runtime/android'), $id),
            Fs::join(Fs::join($pamHome, 'runtime/ios'), $id),
            Fs::join(Fs::join($pamHome, 'runtime/tvos'), $id),
        );
    }

    public static function readyAt(string $runtimeRoot, string $abi): bool
    {
        $root = Fs::join($runtimeRoot, $abi);

        return is_file($root . '/lib/libphp.a')
            && is_file($root . '/include/php/main/php.h')
            && is_file($root . '/include/php/sapi/embed/php_embed.h');
    }
}
