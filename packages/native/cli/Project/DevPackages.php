<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;

/**
 * What a release bundle leaves out of the app's Composer install: the
 * packages of `require-dev` (Composer's own `dev-package-names` list), the
 * `vendor/bin` proxies, `composer.lock`, the root PHPUnit configuration and
 * the test directories it and `autoload-dev` name, the root agent guides
 * (`AGENTS.md`, `CLAUDE.md`), and PAM Native's CLI launchers and editor
 * schemas. The autoloader of the staged copy is then regenerated without
 * them and without `autoload-dev`, as `composer install --no-dev` would have
 * left it, and `installed.json` keeps only what the device reads. The
 * project's own `vendor/` is never touched.
 */
final class DevPackages
{
    /** Root files only a test run reads. */
    private const array TEST_CONFIGURATION = ['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml'];

    /**
     * Files the device never reads: the lock file, the guides for coding
     * agents that `pam init` writes at the root, the command-line proxies
     * (the device runs no `vendor/bin` script) and the JSON schemas and
     * editor data of the SDK (`resources/`, under the repository layout of
     * the Packagist package and under a path repository of packages/native).
     */
    private const array BUILD_ONLY = [
        'composer.lock',
        'AGENTS.md',
        'CLAUDE.md',
        'vendor/bin',
        'vendor/pushinbr/pam-native/packages/native/resources',
        'vendor/pushinbr/pam-native/resources',
    ];

    /**
     * The SDK's CLI launchers, in both layouts. The device runs no SDK CLI,
     * but `pam composer` resolves its command through them in a PAM Native
     * project, so they are staged and only removed once the release
     * autoloader is written (pruneLaunchers()).
     */
    private const array SDK_LAUNCHERS = [
        'vendor/pushinbr/pam-native/packages/native/bin',
        'vendor/pushinbr/pam-native/bin',
    ];

    /**
     * Project-relative paths to leave out, in the `.pamignore` form
     * (`Fs::startsWith` matches whole components).
     *
     * @return list<string>
     */
    public static function exclusions(string $root): array
    {
        $exclusions = [...self::TEST_CONFIGURATION, ...self::BUILD_ONLY, ...self::testPaths($root)];
        $installed = self::installed($root);
        if ($installed === null) {
            return $exclusions;
        }
        $dev = array_flip($installed['dev-package-names']);
        foreach ($installed['packages'] as $package) {
            if (isset($dev[$package['name']])) {
                $exclusions[] = $package['path'];
            }
        }

        return array_values(array_unique($exclusions));
    }

    /**
     * The app's test directories, as the project declares them: the paths of
     * the root `autoload-dev` and the `<directory>`/`<file>` entries of the
     * root PHPUnit configuration's test suites. A path that holds or sits in
     * a production `autoload` path, `vendor/` or the entry is kept.
     *
     * @return list<string>
     */
    public static function testPaths(string $root): array
    {
        $composer = is_file(Fs::join($root, 'composer.json'))
            ? json_decode((string) file_get_contents(Fs::join($root, 'composer.json')), true)
            : null;
        $composer = is_array($composer) ? $composer : [];
        $candidates = self::autoloadPaths($composer['autoload-dev'] ?? null);
        foreach (self::TEST_CONFIGURATION as $configuration) {
            $file = Fs::join($root, $configuration);
            if (is_file($file)) {
                $candidates = [...$candidates, ...self::phpunitPaths($file)];
                break;
            }
        }
        $kept = [...self::autoloadPaths($composer['autoload'] ?? null), 'vendor', 'index.php'];
        $manifest = json_decode((string) @file_get_contents(Fs::join($root, 'pam-native.json')), true);
        if (is_array($manifest) && is_string($manifest['entry'] ?? null)) {
            $kept[] = $manifest['entry'];
        }
        $paths = [];
        foreach ($candidates as $candidate) {
            $path = self::normalized($candidate);
            if ($path === null) {
                continue;
            }
            foreach ($kept as $production) {
                $production = self::normalized($production);
                if ($production !== null && (Fs::startsWith($path, $production) || Fs::startsWith($production, $path))) {
                    continue 2;
                }
            }
            $paths[] = $path;
        }

        return array_values(array_unique($paths));
    }

    /**
     * The paths of a Composer `autoload`/`autoload-dev` section.
     *
     * @return list<string>
     */
    private static function autoloadPaths(mixed $section): array
    {
        if (!is_array($section)) {
            return [];
        }
        $paths = [];
        foreach (['psr-4', 'psr-0'] as $standard) {
            foreach (is_array($section[$standard] ?? null) ? $section[$standard] : [] as $directories) {
                foreach (is_array($directories) ? $directories : [$directories] as $directory) {
                    if (is_string($directory)) {
                        $paths[] = $directory;
                    }
                }
            }
        }
        foreach (['classmap', 'files'] as $list) {
            foreach (is_array($section[$list] ?? null) ? $section[$list] : [] as $path) {
                if (is_string($path)) {
                    $paths[] = $path;
                }
            }
        }

        return $paths;
    }

    /**
     * `<testsuite>` `<directory>` and `<file>` entries of a PHPUnit
     * configuration (none when it cannot be read).
     *
     * @return list<string>
     */
    private static function phpunitPaths(string $file): array
    {
        if (!class_exists(\DOMDocument::class)) {
            return [];
        }
        $document = new \DOMDocument();
        $source = (string) file_get_contents($file);
        if ($source === '' || !@$document->loadXML($source, LIBXML_NONET)) {
            return [];
        }
        $paths = [];
        foreach ($document->getElementsByTagName('testsuite') as $suite) {
            foreach ($suite->childNodes as $node) {
                if ($node instanceof \DOMElement && in_array($node->tagName, ['directory', 'file'], true)) {
                    $paths[] = trim($node->textContent);
                }
            }
        }

        return $paths;
    }

    /** A clean project-relative path, or null for anything else (absolute, `..`, globs, the root itself). */
    private static function normalized(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', $path));
        if ($path === '' || str_starts_with($path, '/') || strpbrk($path, '*?[') !== false) {
            return null;
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                return null;
            }
            $parts[] = $part;
        }

        return $parts === [] ? null : implode('/', $parts);
    }

    /**
     * Rewrites the staged `vendor/composer/installed.json` with what the
     * device reads (PluginManager: name, install-path and extra; the app root
     * is the directory holding the file): the runtime packages only, without
     * descriptions, authors, dist, source and support data. Composer's own
     * runtime API reads `installed.php`, which the dump wrote.
     */
    public static function slimInstalledJson(string $destination, bool $android = false): void
    {
        $file = Fs::join($destination, 'vendor/composer/installed.json');
        if (!is_file($file)) {
            return;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || !is_array($data['packages'] ?? null) || !is_array($data['dev-package-names'] ?? null)) {
            return;
        }
        $dev = array_flip(array_filter($data['dev-package-names'], is_string(...)));
        $packages = [];
        foreach ($data['packages'] as $package) {
            if (!is_array($package) || !is_string($package['name'] ?? null) || isset($dev[$package['name']])) {
                continue;
            }
            $kept = array_intersect_key($package, array_flip(self::INSTALLED_FIELDS));
            if ($android && is_array($kept['extra'] ?? null)) {
                // `extra.pam` registers commands of the `pam` CLI, which the device never runs.
                unset($kept['extra']['pam']);
            }
            $packages[] = $kept;
        }
        $slim = ['packages' => $packages, 'dev' => false, 'dev-package-names' => []];
        Fs::writeAtomic($file, json_encode($slim, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * Replaces each `composer.json` inside the staged PAM Native packages (the
     * SDK and the plugins: `extra.pam-native` in `installed.json`) with a marker
     * that holds only the package name. On the device these files are only
     * looked at, never read: the nearest `composer.json` above a component is
     * the boundary of its package (prebuilt cache root, `src/app.css` lookup),
     * so each file stays, without the CLI commands, scripts and schemas a full
     * manifest carries (16 KB per copy). Other packages keep theirs: a library
     * may read its own manifest.
     */
    public static function markPamNativeManifests(string $destination): void
    {
        $file = Fs::join($destination, 'vendor/composer/installed.json');
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $packages = is_array($data) && is_array($data['packages'] ?? null) ? $data['packages'] : [];
        foreach ($packages as $package) {
            if (!is_array($package) || !is_string($package['name'] ?? null) || !is_array($package['extra']['pam-native'] ?? null)) {
                continue;
            }
            $path = self::packagePath($package['name'], $package['install-path'] ?? null);
            if ($path === null || !is_dir(Fs::join($destination, $path))) {
                continue;
            }
            foreach (Bundle::filesIn(Fs::join($destination, $path)) as $manifest) {
                if (basename($manifest) !== 'composer.json' || Fs::entryType($manifest) !== 'file') {
                    continue;
                }
                $name = json_decode((string) file_get_contents($manifest), true)['name'] ?? null;
                $marker = json_encode(is_string($name) ? ['name' => $name] : new \stdClass(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                Fs::writeAtomic($manifest, $marker);
            }
        }
    }

    /** The package fields a release `installed.json` keeps. */
    private const array INSTALLED_FIELDS = ['name', 'version', 'version_normalized', 'type', 'install-path', 'extra'];

    /** What `dump-autoload` reads from the project besides the installed packages' own files. */
    private const array DUMP_INPUTS = ['composer.json', 'vendor/composer/installed.json'];

    /**
     * Regenerates the staged copy's autoloader without the dev packages and
     * `autoload-dev`, with the Composer PAM ships (`pam composer`), or a
     * `composer` on the PATH. Scripts never run: nothing of the app executes
     * while it is packaged.
     *
     * A `.pamignore` may leave `composer.json` or `installed.json` out of the
     * bundle: the project's copies are then staged just for the dump, and
     * every file the dump adds to the staged copy is removed again, so the
     * bundle holds what the `.pamignore` allows and an autoloader that names
     * only what is in it.
     */
    public static function dumpProductionAutoload(string $root, string $destination): void
    {
        // No autoloader staged (vendor/ is ignored, or there is none): nothing names a dev package.
        if (!is_file(Fs::join($destination, 'vendor/autoload.php'))) {
            return;
        }
        if (!is_file(Fs::join($root, 'vendor/composer/installed.json'))) {
            return;
        }
        if (!is_file(Fs::join($root, 'composer.json'))) {
            throw new Failure('a release bundle leaves the require-dev packages out and rewrites the autoloader from composer.json, '
                . 'but the project has vendor/composer/installed.json and no composer.json');
        }
        $before = self::autoloaderFiles($destination);
        try {
            foreach (self::DUMP_INPUTS as $input) {
                $staged = Fs::join($destination, $input);
                if (!is_file($staged)) {
                    $error = Fs::copy(Fs::join($root, $input), $staged);
                    if ($error !== null) {
                        throw new Failure('cannot stage ' . $input . ' to write the release autoloader: ' . $error);
                    }
                }
            }
            self::dump($destination);
        } finally {
            foreach (array_diff(self::autoloaderFiles($destination), $before) as $added) {
                Fs::removeFile(Fs::join($destination, $added));
            }
        }
    }

    private static function dump(string $destination): void
    {
        [$program, $prefix] = self::composer();
        $arguments = [...$prefix, 'dump-autoload', '--no-dev', '--no-scripts', '--no-interaction', '--no-plugins'];
        $status = Process::status($program, $arguments, false, $destination, [
            // The staged copy is the project: never another composer.json.
            'COMPOSER' => null,
            'COMPOSER_VENDOR_DIR' => null,
        ], true);
        if (is_string($status)) {
            throw new Failure('cannot start ' . $program . ' to write the release autoloader: ' . $status);
        }
        if ($status !== 0) {
            throw new Failure('writing the release autoloader without the dev packages failed (' . $program . ' '
                . implode(' ', $arguments) . ': exit ' . $status . ')');
        }
    }

    /** Removes the SDK_LAUNCHERS of a staged release once its autoloader is written. */
    public static function pruneLaunchers(string $destination): void
    {
        foreach (self::SDK_LAUNCHERS as $launchers) {
            $directory = Fs::join($destination, $launchers);
            if (Fs::entryType($directory) !== 'dir') {
                continue;
            }
            $error = Fs::removeDirAll($directory);
            if ($error !== null) {
                throw new Failure('cannot remove ' . Fs::display($directory) . ': ' . $error);
            }
        }
    }

    /**
     * The staged files a dump reads or writes: the root `composer.json`,
     * `vendor/autoload.php` and the files of `vendor/composer`.
     *
     * @return list<string>
     */
    private static function autoloaderFiles(string $destination): array
    {
        $files = [];
        foreach (['composer.json', 'vendor/autoload.php'] as $file) {
            if (is_file(Fs::join($destination, $file))) {
                $files[] = $file;
            }
        }
        foreach (Fs::readDir(Fs::join($destination, 'vendor/composer')) ?? [] as $name) {
            if (Fs::entryType(Fs::join($destination, 'vendor/composer/' . $name)) === 'file') {
                $files[] = 'vendor/composer/' . $name;
            }
        }

        return $files;
    }

    /** @return array{string, list<string>} */
    private static function composer(): array
    {
        // PAM_COMPOSER names a composer.phar for `pam composer`, not a program.
        $override = getenv('PAM_NATIVE_COMPOSER');
        if (is_string($override) && $override !== '') {
            return [$override, []];
        }
        if (Tools::commandExists('pam')) {
            return ['pam', ['composer']];
        }
        if (Tools::commandExists('composer')) {
            return ['composer', []];
        }
        throw new Failure('a release bundle leaves the require-dev packages out and needs Composer to write its autoloader: '
            . 'install PAM (pam composer) or Composer, or point PAM_NATIVE_COMPOSER at it');
    }

    /**
     * `vendor/composer/installed.json` (Composer 2): the packages with the
     * project-relative directory each one is installed in.
     *
     * @return array{packages: list<array{name: string, path: string, bin: list<string>}>, dev-package-names: list<string>}|null
     */
    private static function installed(string $root): ?array
    {
        $file = Fs::join($root, 'vendor/composer/installed.json');
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        // Composer 1 wrote a bare list, without dev-package-names.
        if (!is_array($data) || !is_array($data['packages'] ?? null) || !is_array($data['dev-package-names'] ?? null)) {
            return null;
        }
        $names = array_values(array_filter($data['dev-package-names'], is_string(...)));
        $packages = [];
        foreach ($data['packages'] as $package) {
            if (!is_array($package) || !is_string($package['name'] ?? null)) {
                continue;
            }
            $path = self::packagePath($package['name'], $package['install-path'] ?? null);
            if ($path === null) {
                continue;
            }
            $bin = is_array($package['bin'] ?? null) ? array_values(array_filter($package['bin'], is_string(...))) : [];
            $packages[] = ['name' => $package['name'], 'path' => $path, 'bin' => $bin];
        }

        return ['packages' => $packages, 'dev-package-names' => $names];
    }

    /**
     * The package's directory relative to the project: Composer records it
     * relative to `vendor/composer`. Only a directory inside `vendor/`, and
     * never `vendor/composer` or `vendor/bin` themselves, is left out; a path
     * repository installed elsewhere (`../package`) stays.
     */
    public static function packagePath(string $name, mixed $installPath): ?string
    {
        $relative = is_string($installPath) && $installPath !== '' ? 'vendor/composer/' . $installPath : 'vendor/' . $name;
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $relative)) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if (array_pop($parts) === null) {
                    return null;
                }
                continue;
            }
            $parts[] = $part;
        }
        if (count($parts) < 2 || $parts[0] !== 'vendor' || in_array($parts[1], ['composer', 'bin', 'autoload.php'], true)) {
            return null;
        }

        return implode('/', $parts);
    }
}
