<?php

declare(strict_types=1);

namespace Pam\Native\Internal;

use Closure;
use JsonException;
use Pam\Native\BuildConfiguration;
use Pam\Native\LanguageVersion;
use Pam\Native\UI\Ir\UiIr;
use ReflectionClass;
use RuntimeException;

use function array_key_exists;
use function count;
use function is_array;
use function is_int;
use function is_string;
use function strlen;

/**
 * The components a bundle precompiled at build time (PamPhpCompiler::prebuild),
 * read without the compiler. A release or benchmark launch registers its
 * components from the pack listing and writes a component's files on first
 * use; PamPhpCompiler (220 KB of opcode cache on a device) loads only when a
 * component is missing from the pack and has to compile on the device.
 *
 * @internal
 */
final class PrebuiltComponents
{
    /** Bundle-relative directory of the pack. */
    public const DIRECTORY = 'pam-prebuilt/components';

    /**
     * One file holding every prebuilt component of a bundle: `PNC1`, a
     * little-endian u32 index length, the JSON index
     * (`{"components": {key: {"metadata", "class": [offset, length],
     * "template": [offset, length]}}, "sources": [...]}`), then the class and
     * template sources. A bundle installs it as one file instead of hundreds.
     */
    public const PACK = 'components.pack';

    public const PACK_MAGIC = 'PNC1';

    /** Format of compiled component files; PamPhpCompiler writes this version. */
    public const CACHE_VERSION = 6;

    public const MAX_COMPONENTS = 10_000;

    /** Written by the CLI at the root of every staged application bundle. */
    public const BUNDLE_MANIFEST = 'manifest.sha256';

    private const PACK_MAX_INDEX_BYTES = 64 * 1024 * 1024;

    /** @var array<string, ?string> project root per component directory */
    private static array $projectRoots = [];

    /** @var array<string, bool> */
    private static array $directories = [];

    /** @var array<string, string> staged bundle root per project root (see bundleRoot()) */
    private static array $bundleRoots = [];

    /** @var array<string, array{path: string, files: string, data: int, size: int, components: array<array-key, mixed>, sources: array<array-key, mixed>|null}|false> */
    private static array $packs = [];

    /** @var array<string, array{0: string, 1: int, 2: int<1, max>}> file => [pack, offset, length] */
    private static array $pending = [];

    private function __construct()
    {
    }

    /**
     * Every component under $sourcePath from the bundle's pack, or null when
     * the bundle has no pack listing for that directory or one of its
     * components is not served by the pack (PamPhpCompiler then handles the
     * directory, compiling what is missing).
     *
     * @return list<PamPhpComponent>|null
     */
    public static function directory(string $sourcePath): ?array
    {
        $sourceRoot = realpath($sourcePath);
        if ($sourceRoot === false || !is_dir($sourceRoot)) {
            return null;
        }
        $sources = self::sources($sourceRoot);
        if ($sources === null) {
            return null;
        }
        $components = [];
        foreach ($sources as $source) {
            $component = self::component($source);
            if ($component === null) {
                return null;
            }
            $components[] = $component;
        }

        return $components;
    }

    /**
     * The component sources under $sourceRoot that the bundle's pack lists,
     * sorted, or null without a bundle manifest, a readable pack or a listed
     * source under that directory.
     *
     * @return list<string>|null
     */
    public static function sources(string $sourceRoot): ?array
    {
        $root = self::bundleRoot($sourceRoot.DIRECTORY_SEPARATOR.'.');
        if ($root === null || !is_file($root.DIRECTORY_SEPARATOR.self::BUNDLE_MANIFEST)) {
            return null;
        }
        $pack = self::pack($root.DIRECTORY_SEPARATOR.self::DIRECTORY);
        if ($pack === false || !is_array($pack['sources'] ?? null)) {
            return null;
        }
        $prefix = self::relativeTo($root, $sourceRoot);
        if ($prefix === null) {
            return null;
        }
        $prefix = str_replace(DIRECTORY_SEPARATOR, '/', $prefix).'/';
        $sources = [];
        foreach ($pack['sources'] as $relative) {
            if (
                !is_string($relative)
                || str_contains($relative, "\0")
                || str_contains('/'.$relative.'/', '/../')
                || !self::isComponentFile(basename($relative))
            ) {
                return null;
            }
            if (str_starts_with($relative, $prefix)) {
                $sources[] = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
            }
        }
        if ($sources === [] || count($sources) > self::MAX_COMPONENTS) {
            return null;
        }
        sort($sources, SORT_STRING);

        return $sources;
    }

    /**
     * A bundle-precompiled component, or null.
     *
     * @param (Closure(array<array-key, mixed>, string): bool)|null $fresh
     *        null: a source listed by its own pack (see sources()), whose
     *        sources and stylesheets were compiled together and are not
     *        fingerprinted again. Otherwise the caller's check that the source
     *        and its stylesheets still match the metadata (given the metadata
     *        and the project root); it also allows the per-component metadata
     *        files of bundles prebuilt by 1.14.
     */
    public static function component(string $source, ?Closure $fresh = null): ?PamPhpComponent
    {
        $root = self::bundleRoot($source);
        if ($root === null) {
            return null;
        }
        $directory = $root.DIRECTORY_SEPARATOR.self::DIRECTORY;
        if (!(self::$directories[$directory] ??= is_dir($directory))) {
            return null;
        }
        $relative = self::relativeTo($root, $source);
        if ($relative === null) {
            return null;
        }
        $key = hash('sha256', str_replace(DIRECTORY_SEPARATOR, '/', $relative));
        $base = $directory.DIRECTORY_SEPARATOR.$key;
        $pack = self::pack($directory);
        if ($pack !== false) {
            $entry = $pack['components'][$key] ?? null;
            $metadata = is_array($entry) ? ($entry['metadata'] ?? null) : null;
        } elseif ($fresh === null) {
            return null;
        } else {
            // Bundles prebuilt by 1.14: one metadata file per component.
            $entry = null;
            $metadata = self::legacyMetadata($base.'.json');
        }
        if (
            !is_array($metadata)
            || ($metadata['version'] ?? null) !== self::CACHE_VERSION
            || ($metadata['relocatable'] ?? null) !== true
            || !self::strictnessFits($metadata['strict'] ?? null)
            || !is_string($metadata['class'] ?? null)
            || !is_string($metadata['tag'] ?? null)
            || !is_int($metadata['language'] ?? null)
            || !is_array($metadata['dependencies'] ?? null)
            || !array_key_exists('appStyle', $metadata)
        ) {
            return null;
        }
        $language = LanguageVersion::tryFrom($metadata['language']);
        if ($language === null || ($metadata['uiIr'] ?? null) !== UiIr::manifest($language)) {
            return null;
        }
        if ($fresh !== null && !$fresh($metadata, $root)) {
            return null;
        }
        if ($pack !== false) {
            $class = is_array($entry) ? ($entry['class'] ?? null) : null;
            $template = is_array($entry) ? ($entry['template'] ?? null) : null;
            if (!self::validSlice($class, $pack['size']) || !self::validSlice($template, $pack['size'])) {
                return null;
            }
            // Written from the pack the first time they are needed (class on
            // autoload, template on first render), never all at boot.
            $target = $pack['files'].DIRECTORY_SEPARATOR.$key;
            $classFile = $target.'.class.php';
            $templateFile = $target.'.template.php';
            self::$pending[$classFile] = [$pack['path'], $pack['data'] + $class[0], $class[1]];
            self::$pending[$templateFile] = [$pack['path'], $pack['data'] + $template[0], $template[1]];

            return new PamPhpComponent(
                className: $metadata['class'],
                tag: $metadata['tag'],
                source: $source,
                classFile: $classFile,
                template: self::lazyTemplate($templateFile, $source),
                language: $language,
            );
        }
        $classFile = $base.'.class.php';
        $templateFile = $base.'.template.json';
        if (!is_file($classFile) || !is_file($templateFile)) {
            return null;
        }

        return new PamPhpComponent(
            className: $metadata['class'],
            tag: $metadata['tag'],
            source: $source,
            classFile: $classFile,
            template: PamPhpCompiler::relocatedTemplate($templateFile, $source),
            language: $language,
        );
    }

    /**
     * Reuses a complete prebuilt file or restores it from its bundle pack.
     * An interrupted device write can leave an empty/truncated derived file
     * across launches; validate its size once, never on the render hot path.
     */
    public static function materialize(string $file): void
    {
        $slice = self::$pending[$file] ?? null;
        if ($slice === null) {
            return;
        }
        [$pack, $offset, $length] = $slice;
        clearstatcache(true, $file);
        $cached = is_file($file);
        if ($cached && filesize($file) === $length) {
            unset(self::$pending[$file]);
            return;
        }
        $contents = file_get_contents($pack, false, null, $offset, $length);
        if (!is_string($contents) || strlen($contents) !== $length) {
            throw new RuntimeException("PAM prebuilt component pack {$pack} is truncated.");
        }
        if ($cached) {
            // Recovery is exceptional: use the compiler's unique temporary
            // file and atomic publication, keeping first-install writes lean.
            PamPhpCompiler::replaceFile($file, $contents);
            if (function_exists('opcache_invalidate')) {
                // The empty PHP file may already have been compiled before
                // recovery. Invalidate only this repaired derived file.
                @opcache_invalidate($file, true);
            }
            unset(self::$pending[$file]);
            return;
        }
        // On the first frame's path: a plain write + rename (no tempnam,
        // lock or chmod); the rename still never exposes a partial file.
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0o755, true) && !is_dir($directory)) {
            throw new RuntimeException("Cannot create PAM cache {$directory}.");
        }
        $temporary = $file.'.'.getmypid().'.tmp';
        if (file_put_contents($temporary, $contents) !== $length || !rename($temporary, $file)) {
            @unlink($temporary);
            throw new RuntimeException("Cannot write PAM component cache {$file}.");
        }
        unset(self::$pending[$file]);
    }

    /** Drops what was read from packs (a prebuild just rewrote one). */
    public static function forget(): void
    {
        self::$directories = [];
        self::$bundleRoots = [];
        self::$packs = [];
    }

    /**
     * The staged bundle holding $component: projectRoot(), or, for a plugin
     * whose Composer root is <app>/vendor/<vendor>/<package>, that <app> when
     * it holds a bundle manifest and a prebuilt directory and has the same
     * owner (prebuild() packs plugin component libraries relative to the
     * application root). Nothing above the application is ever consulted.
     */
    public static function bundleRoot(string $component): ?string
    {
        $root = self::projectRoot($component);
        if ($root === null) {
            return null;
        }
        if (array_key_exists($root, self::$bundleRoots)) {
            return self::$bundleRoots[$root];
        }
        $bundle = $root;
        if (!self::isStagedBundle($root)) {
            // Only a plugin's own Composer root (<app>/vendor/<vendor>/<package>)
            // defers to the application above it. Never search further up: a
            // development tree has no manifest, and an ancestor such as a shared
            // temporary directory must not be able to plant a pack for it.
            $marker = DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR;
            $at = strrpos($root, $marker);
            if ($at !== false && $at > 0) {
                $application = substr($root, 0, $at);
                $package = explode(DIRECTORY_SEPARATOR, substr($root, $at + strlen($marker)));
                if (
                    count($package) === 2
                    && $package[0] !== '' && $package[1] !== ''
                    && self::isStagedBundle($application)
                    && @fileowner($application) === @fileowner($root)
                ) {
                    $bundle = $application;
                }
            }
        }
        if (count(self::$bundleRoots) >= 1024) {
            self::$bundleRoots = [];
        }

        return self::$bundleRoots[$root] = $bundle;
    }

    private static function isStagedBundle(string $directory): bool
    {
        $prebuilt = $directory.DIRECTORY_SEPARATOR.self::DIRECTORY;

        return is_file($directory.DIRECTORY_SEPARATOR.self::BUNDLE_MANIFEST)
            && (self::$directories[$prebuilt] ??= is_dir($prebuilt));
    }

    /** The nearest directory above $component holding a composer.json. */
    public static function projectRoot(string $component): ?string
    {
        $directory = dirname($component);
        if (array_key_exists($directory, self::$projectRoots)) {
            return self::$projectRoots[$directory];
        }
        $root = null;
        $cursor = $directory;
        while (true) {
            if (is_file($cursor.DIRECTORY_SEPARATOR.'composer.json')) {
                $root = $cursor;
                break;
            }
            $parent = dirname($cursor);
            if ($parent === $cursor) {
                break;
            }
            $cursor = $parent;
        }
        if (count(self::$projectRoots) >= 1024) {
            self::$projectRoots = [];
        }

        return self::$projectRoots[$directory] = $root;
    }

    public static function relativeTo(string $root, string $path): ?string
    {
        $prefix = rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;

        return str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : null;
    }

    public static function isComponentFile(string $filename): bool
    {
        return str_ends_with($filename, '.pam')
            || str_ends_with($filename, '.pam.php');
    }

    /**
     * The device type a variant file is for: `tv` for `Home.tv.pam.php`
     * (also `phone` and `tablet`), null for an ordinary component.
     */
    public static function variantOf(string $source): ?string
    {
        return preg_match('/\.(tv|phone|tablet)\.pam(?:\.php)?$/D', $source, $match) === 1
            ? $match[1]
            : null;
    }

    public static function strictnessFits(mixed $strict): bool
    {
        return $strict === true || ($strict === false && !BuildConfiguration::strict());
    }

    /** @return array{path: string, files: string, data: int, size: int, components: array<array-key, mixed>, sources: array<array-key, mixed>|null}|false */
    private static function pack(string $directory): array|false
    {
        if (!(self::$directories[$directory] ??= is_dir($directory))) {
            return false;
        }

        return self::$packs[$directory] ??= self::readPack($directory);
    }

    /** @return array{path: string, files: string, data: int, size: int, components: array<array-key, mixed>, sources: array<array-key, mixed>|null}|false */
    private static function readPack(string $directory): array|false
    {
        $file = $directory.DIRECTORY_SEPARATOR.self::PACK;
        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            $header = fread($handle, 8);
            if (!is_string($header) || strlen($header) !== 8 || !str_starts_with($header, self::PACK_MAGIC)) {
                return false;
            }
            $length = unpack('V', substr($header, 4))[1] ?? 0;
            if (!is_int($length) || $length < 2 || $length > self::PACK_MAX_INDEX_BYTES) {
                return false;
            }
            $encoded = stream_get_contents($handle, $length);
            $size = fstat($handle)['size'] ?? 0;
            if (!is_string($encoded) || strlen($encoded) !== $length) {
                return false;
            }
            $index = json_decode($encoded, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        } finally {
            fclose($handle);
        }
        if (!is_array($index) || !is_array($index['components'] ?? null)) {
            return false;
        }

        // The index records every slice and fingerprint: a different pack
        // never reuses files written from another one.
        $id = hash('xxh128', $encoded);

        return [
            'path' => $file,
            'files' => self::filesDirectory($directory, $id),
            'data' => 8 + $length,
            'size' => max(0, $size - 8 - $length),
            'components' => $index['components'],
            'sources' => is_array($index['sources'] ?? null) ? $index['sources'] : null,
        ];
    }

    /**
     * Where a pack's component files are written: beside the pack when the
     * bundle is writable (Android installs it per release, so it is pruned
     * with the release), otherwise (an iOS app bundle is read-only) under the
     * runtime state directory, where files of other packs are dropped the
     * first time this one is used.
     */
    private static function filesDirectory(string $directory, string $id): string
    {
        if (is_writable($directory)) {
            return $directory.DIRECTORY_SEPARATOR.'.'.$id;
        }
        $state = getenv('PAM_NATIVE_STATE_DIR');
        if (!is_string($state) || $state === '' || str_contains($state, "\0")) {
            $state = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pam-native-state';
        }
        $root = rtrim($state, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'prebuilt-components';
        $files = $root.DIRECTORY_SEPARATOR.$id;
        if (!is_dir($files)) {
            foreach (glob($root.DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [] as $stale) {
                PamPhpCompiler::removeDirectory($stale);
            }
        }

        return $files;
    }

    /** @phpstan-assert-if-true array{int<0, max>, int<1, max>} $slice */
    private static function validSlice(mixed $slice, int $size): bool
    {
        return is_array($slice)
            && is_int($slice[0] ?? null)
            && is_int($slice[1] ?? null)
            && $slice[0] >= 0
            && $slice[1] > 0
            && $slice[0] + $slice[1] <= $size;
    }

    /** @return array<array-key, mixed>|null */
    private static function legacyMetadata(string $file): ?array
    {
        $encoded = @file_get_contents($file);
        if ($encoded === false) {
            return null;
        }
        try {
            $metadata = json_decode($encoded, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($metadata) ? $metadata : null;
    }

    private static function lazyTemplate(string $file, string $source): CompiledTemplateNode
    {
        return (new ReflectionClass(CompiledTemplateNode::class))->newLazyProxy(
            static function () use ($file, $source): CompiledTemplateNode {
                self::materialize($file);
                $encoded = TemplateExpressionCatalog::loadBundle($file);
                try {
                    $tree = $encoded === null ? null : CompiledTemplateNode::hydrate(json_decode(
                        $encoded,
                        true,
                        512,
                        JSON_THROW_ON_ERROR,
                    ), $source);
                } catch (JsonException $error) {
                    throw new RuntimeException("PAM component cache for {$source} is corrupt.", previous: $error);
                }
                if ($tree === null) {
                    throw new RuntimeException("PAM component cache for {$source} is corrupt.");
                }

                return $tree;
            },
        );
    }
}
