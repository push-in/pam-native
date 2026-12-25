<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;

/**
 * The third-party notices an app carries: the license texts of the PHP
 * runtime it links (PHP and the libraries PHP bundles, from the runtime's
 * own THIRD-PARTY-NOTICES, written by PAM's runtime builder) and of every
 * Composer package its bundle holds. Sections use the layout of PAM's
 * THIRD-PARTY-NOTICES, so the runtime's sections are copied as they are.
 */
final class Notices
{
    private const string RULE = '==============================================================================';

    /** PHP License 3.01, clause 6: every redistribution keeps this acknowledgment. */
    private const string PHP_ACKNOWLEDGMENT = "This product includes PHP software, freely available from\n<http://www.php.net/software/>.";

    /** A license file at the top of a package: LICENSE, LICENCE.md, COPYING, NOTICE, LICENSE-MIT... */
    private const string LICENSE_FILE = '/^(?:licen[cs]e|copying|notice)(?:[-._][a-z0-9._-]*)?$/i';

    private const int MAX_LICENSE_FILE_BYTES = 1024 * 1024;

    /** What PAM's runtime builder writes next to each ABI's libphp. */
    public const string RUNTIME_FILE = 'THIRD-PARTY-NOTICES';

    /**
     * The runtime and Composer part of an Android app's notices, outside the
     * assets: the host's Gradle build appends the Maven modules and writes the
     * `pam/NOTICES` asset (ADR 0043).
     */
    public const string ANDROID_INPUT = 'app/pam-notices/bundle.txt';

    /** The asset the notices become, relative to the staged bundle. */
    public const string ASSET = 'NOTICES';

    /**
     * Writes the Android notices input for a staged bundle. A runtime built
     * before PAM shipped THIRD-PARTY-NOTICES gets a warning and a section that
     * says so, never a failed build.
     *
     * @param list<string> $runtimeFiles
     */
    public static function writeAndroidInput(Project $project, string $staged, array $runtimeFiles, string $target): void
    {
        if (file_exists(Fs::join($staged, self::ASSET))) {
            throw new Failure('the app ships a file named ' . self::ASSET . ' at its root; the third-party notices asset uses that name, so rename the file');
        }
        $present = array_values(array_filter($runtimeFiles, is_file(...)));
        $missing = array_values(array_diff($runtimeFiles, $present));
        if ($missing !== []) {
            // One runtime directory per build, one subdirectory per ABI.
            $abis = array_map(static fn (string $file): string => basename(dirname($file)), $missing);
            fwrite(STDERR, 'PAM Native warning: the PHP runtime in ' . Fs::display(dirname($missing[0], 2)) . ' ships no ' . self::RUNTIME_FILE
                . ' for ' . implode(', ', $abis) . "; the app's notices name PHP without the license texts of the libraries the runtime bundles."
                . " A runtime from a newer PAM release ships them.\n");
        }
        $runtime = self::runtimeSections($present);
        if ($runtime === []) {
            $runtime[] = [
                'title' => 'PHP ' . $project->manifest['runtime']['php'],
                'license' => 'PHP-3.01, with the licenses of the libraries PHP bundles',
                'text' => "The PHP runtime this app was built with does not include its license texts.\nSee https://www.php.net/license/ and the PHP source distribution.",
            ];
        }
        $directory = dirname($target);
        $error = Fs::makeDirAll($directory);
        if ($error !== null) {
            throw new Failure('cannot create ' . Fs::display($directory) . ': ' . $error);
        }
        Fs::writeAtomic($target, self::render($runtime, self::composerSections($project->root, $staged)));
    }

    /**
     * The sections of the runtime's THIRD-PARTY-NOTICES files (one per ABI
     * the app builds), each section once: the ABIs build the same sources,
     * but a library compiled for one ABI only still gets its section.
     *
     * @param list<string> $files
     * @return list<array{title: string, license: string, text: string}>
     */
    public static function runtimeSections(array $files): array
    {
        $sections = [];
        foreach ($files as $file) {
            $contents = Fs::readToString($file, $error);
            if ($contents === null) {
                throw new Failure('cannot read ' . Fs::display($file) . ': ' . $error);
            }
            foreach (self::parse(str_replace("\r\n", "\n", $contents), $file) as $section) {
                $sections[$section['title'] . "\n" . $section['license']] ??= $section;
            }
        }

        return array_values($sections);
    }

    /**
     * One section per Composer package whose directory the staged bundle
     * holds (a `require-dev` package left out of a release bundle, or a
     * directory a `.pamignore` excludes, ships nothing and needs no notice),
     * in `installed.json` order, with the license files at the top of the
     * installed package.
     *
     * @return list<array{title: string, license: string, text: string}>
     */
    public static function composerSections(string $root, string $staged): array
    {
        $file = Fs::join($root, 'vendor/composer/installed.json');
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        // Composer 2 wraps the list; Composer 1 wrote it bare.
        $packages = is_array($data) && is_array($data['packages'] ?? null) ? $data['packages'] : $data;
        if (!is_array($packages)) {
            throw new Failure('cannot read the installed packages in ' . Fs::display($file));
        }
        $sections = [];
        foreach ($packages as $package) {
            if (!is_array($package) || !is_string($package['name'] ?? null)) {
                continue;
            }
            $path = DevPackages::packagePath($package['name'], $package['install-path'] ?? null);
            if ($path === null || !is_dir(Fs::join($staged, $path))) {
                continue;
            }
            $version = $package['pretty_version'] ?? $package['version'] ?? null;
            $licenses = is_array($package['license'] ?? null) ? array_values(array_filter($package['license'], is_string(...))) : [];
            $sections[] = [
                'title' => $package['name'] . (is_string($version) && $version !== '' ? ' ' . $version : ''),
                'license' => $licenses === [] ? 'not declared by the package' : implode(' OR ', $licenses),
                // From the installed package: staging keeps only what runs (pushinbr/pam-native ships bin/, composer.json and resources/).
                'text' => self::licenseTexts(Fs::join($root, $path)) ?? 'The package ships no license file.',
            ];
        }

        return $sections;
    }

    /**
     * The notices file.
     *
     * @param list<array{title: string, license: string, text: string}> $runtime
     * @param list<array{title: string, license: string, text: string}> $packages
     */
    public static function render(array $runtime, array $packages): string
    {
        $out = "THIRD-PARTY NOTICES\n\nThis application includes third-party software, listed below with its\nlicense terms.\n";
        if ($runtime !== []) {
            $out .= "\n" . self::PHP_ACKNOWLEDGMENT . "\n";
        }
        foreach ([...$runtime, ...$packages] as $section) {
            $out .= "\n" . self::RULE . "\n" . $section['title'] . "\nLicense: " . $section['license'] . "\n" . self::RULE . "\n\n"
                . rtrim($section['text']) . "\n";
        }

        return $out;
    }

    /**
     * @return list<array{title: string, license: string, text: string}>
     */
    private static function parse(string $contents, string $file): array
    {
        $header = '/^' . self::RULE . '\n([^\n]+)\nLicense: ([^\n]+)\n' . self::RULE . '\n/m';
        $parts = preg_split($header, $contents, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false || count($parts) < 4) {
            throw new Failure(Fs::display($file) . ' holds no notice section');
        }
        $sections = [];
        for ($index = 1; $index + 2 < count($parts); $index += 3) {
            $sections[] = ['title' => $parts[$index], 'license' => $parts[$index + 1], 'text' => trim($parts[$index + 2], "\n")];
        }

        return $sections;
    }

    private static function licenseTexts(string $directory): ?string
    {
        $names = Fs::readDir($directory, $error);
        if ($names === null) {
            throw new Failure('cannot read ' . Fs::display($directory) . ': ' . $error);
        }
        sort($names, SORT_STRING);
        $texts = [];
        foreach ($names as $name) {
            $path = Fs::join($directory, $name);
            if (preg_match(self::LICENSE_FILE, $name) !== 1 || Fs::entryType($path) !== 'file') {
                continue;
            }
            if ((int) filesize($path) > self::MAX_LICENSE_FILE_BYTES) {
                throw new Failure(Fs::display($path) . ' is larger than 1 MiB; it is not a license text the notices can carry');
            }
            $text = Fs::readToString($path, $error);
            if ($text === null) {
                throw new Failure('cannot read ' . Fs::display($path) . ': ' . $error);
            }
            $texts[] = trim(str_replace("\r\n", "\n", $text), "\n");
        }

        return $texts === [] ? null : implode("\n\n", $texts);
    }
}
