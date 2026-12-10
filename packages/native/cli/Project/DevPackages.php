<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;

/**
 * What a release bundle leaves out of the app's Composer install: the
 * packages of `require-dev` (Composer's own `dev-package-names` list), their
 * `vendor/bin` proxies and the root PHPUnit configuration. The autoloader of
 * the staged copy is then regenerated without them and without
 * `autoload-dev`, as `composer install --no-dev` would have left it. The
 * project's own `vendor/` is never touched.
 */
final class DevPackages
{
    /** Root files only a test run reads. */
    private const array TEST_CONFIGURATION = ['phpunit.xml', 'phpunit.xml.dist', 'phpunit.dist.xml'];

    /**
     * Project-relative paths to leave out, in the `.pamignore` form
     * (`Fs::startsWith` matches whole components).
     *
     * @return list<string>
     */
    public static function exclusions(string $root): array
    {
        $exclusions = self::TEST_CONFIGURATION;
        $installed = self::installed($root);
        if ($installed === null) {
            return $exclusions;
        }
        $dev = array_flip($installed['dev-package-names']);
        foreach ($installed['packages'] as $package) {
            if (!isset($dev[$package['name']])) {
                continue;
            }
            $exclusions[] = $package['path'];
            foreach ($package['bin'] as $bin) {
                $exclusions[] = 'vendor/bin/' . basename($bin);
            }
        }

        return array_values(array_unique($exclusions));
    }

    /**
     * Regenerates the staged copy's autoloader without the dev packages and
     * `autoload-dev`, with the Composer PAM ships (`pam composer`), or a
     * `composer` on the PATH. Scripts never run: nothing of the app executes
     * while it is packaged.
     */
    public static function dumpProductionAutoload(string $destination): void
    {
        if (!is_file(Fs::join($destination, 'composer.json')) || !is_file(Fs::join($destination, 'vendor/composer/installed.json'))) {
            return;
        }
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
    private static function packagePath(string $name, mixed $installPath): ?string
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
