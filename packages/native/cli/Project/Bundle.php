<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Dev\DevScanner;
use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/**
 * The application bundle staged into the Android host (`stage_project_at`,
 * `copy_project_files`, `write_bundle_pack` and the build-time PHP steps).
 */
final class Bundle
{
    private const int MAX_PROJECT_FILES = 10_000;
    private const int MAX_FILE_BYTES = 8 * 1024 * 1024;
    private const int MAX_PROJECT_BYTES = 128 * 1024 * 1024;
    public const string ANDROID_PACK = 'pam-bundle.pnb';
    private const int PACK_CHUNK_BYTES = 512 * 1024;

    private const string PREBUILD = "require 'vendor/autoload.php';\n"
        . "\$compiler = 'Pam\\\\Native\\\\Internal\\\\PamPhpCompiler';\n"
        . "if (!class_exists(\$compiler) || !method_exists(\$compiler, 'prebuild')) { exit(0); }\n"
        . "\$count = \$compiler::prebuild(getcwd(), getcwd().'/src');\n"
        . "fwrite(STDOUT, \"Precompiled {\$count} PAM components\\n\");\n";
    private const string RUNTIME_EXTENSION_AUDIT = "require 'vendor/autoload.php';\n"
        . "\$audit = 'Pam\\\\Native\\\\Tooling\\\\MobileRuntimeAudit';\n"
        . "if (!class_exists(\$audit)) { exit(0); }\n"
        . "exit(\$audit::run(getcwd(), (string) getenv('PAM_NATIVE_RUNTIME_EXTENSIONS')));\n";
    private const string TV_AUDIT = "require 'vendor/autoload.php';\n"
        . "\$audit = 'Pam\\\\Native\\\\Tooling\\\\TvAudit';\n"
        . "if (!class_exists(\$audit)) { exit(0); }\n"
        . "exit(\$audit::run(getcwd()));\n";

    /** Release and benchmark bundles compile components strictly on device. */
    public static bool $releaseStaging = false;

    /**
     * `stage_android_bundle`: the bundle tree under `assets/pam`, then its
     * PHP code moved into the `PNB1` pack the Android host installs from.
     */
    /**
     * @param ?list<string> $runtimeNotices the runtime's THIRD-PARTY-NOTICES of each
     *        ABI the app builds (null: the app gets no third-party notices input)
     */
    public static function stageAndroid(Project $project, string $workspace, bool $precompile, ?array $runtimeNotices = null): void
    {
        $assets = Fs::join($workspace, 'app/src/main/assets');
        $destination = Fs::join($assets, 'pam');
        self::stageAt($project, $destination, $precompile, android: true);
        if ($runtimeNotices !== null) {
            // Before the pack: it removes the directories that only held PHP.
            Notices::writeAndroidInput($project, $destination, $runtimeNotices, Fs::join($workspace, Notices::ANDROID_INPUT));
        }
        // 1.14 hosts installed from a per-file listing; the pack replaces it.
        $legacy = Fs::join($assets, 'pam-files.txt');
        if (file_exists($legacy)) {
            $error = Fs::removeFile($legacy);
            if ($error !== null) {
                throw new Failure('cannot remove ' . Fs::display($legacy) . ': ' . $error);
            }
        }
        self::writePack($destination, Fs::join($assets, self::ANDROID_PACK));
    }

    /**
     * `stage_project_at`.
     *
     * @param bool $android a release Android bundle: the Composer metadata keeps
     *        only what the device reads (DevPackages::slimInstalledJson(),
     *        DevPackages::markPamNativeManifests()); iOS and update bundles keep
     *        the release metadata as before
     */
    public static function stageAt(Project $project, string $destination, bool $precompile, bool $android = false): void
    {
        if (file_exists($destination)) {
            $error = Fs::removeDirAll($destination);
            if ($error !== null) {
                throw new Failure('cannot clean ' . Fs::display($destination) . ': ' . $error);
            }
        }
        $error = Fs::makeDirAll($destination);
        if ($error !== null) {
            throw new Failure('cannot create ' . Fs::display($destination) . ': ' . $error);
        }
        $budget = ['files' => 0, 'bytes' => 0];
        $exclusions = self::readExclusions($project->root);
        if (self::$releaseStaging) {
            $exclusions = [...$exclusions, ...DevPackages::exclusions($project->root)];
        }
        $seeds = DevScanner::collecting() ? [] : null;
        self::copyProjectFiles($project->root, $project->root, $destination, $budget, $exclusions, $seeds);
        if ($seeds !== null) {
            DevScanner::seed($project->root, $seeds);
        }
        if (self::$releaseStaging) {
            DevPackages::dumpProductionAutoload($project->root, $destination);
            DevPackages::pruneLaunchers($destination);
        }
        $entry = $project->manifest['entry'];
        if (!Fs::same($entry, 'index.php')) {
            $entry = str_replace('\\', '/', Rust::lossy($entry));
            if (str_contains($entry, "'")) {
                throw new Failure('mobile entry cannot contain a single quote');
            }
            Fs::writeAtomic(Fs::join($destination, 'index.php'), "<?php\n\ndeclare(strict_types=1);\n\nrequire __DIR__.'/{$entry}';\n");
        }
        if ($precompile) {
            self::prebuildComponents($destination);
            self::auditRuntimeExtensions($project, $destination);
            if (in_array('android-tv', $project->manifest['targets'], true)) {
                self::auditTvReachability($destination);
            }
        }
        self::pruneBuildTooling($destination);
        if (self::$releaseStaging) {
            if ($android) {
                DevPackages::markPamNativeManifests($destination);
            }
            DevPackages::slimInstalledJson($destination, $android);
        }
        Fs::writeAtomic(Fs::join($destination, 'manifest.sha256'), self::directoryDigest($destination) . "\n");
    }

    /**
     * @param array{files: int, bytes: int} $budget @param list<string> $exclusions
     * @param ?array<array-key, array{int, int, string, int, int}> $seeds dev index entries of the copied files (null: not collected)
     */
    private static function copyProjectFiles(string $root, string $current, string $destination, array &$budget, array $exclusions, ?array &$seeds): void
    {
        $names = Fs::readDir($current, $error);
        if ($names === null) {
            throw new Failure('cannot read ' . Fs::display($current) . ': ' . $error);
        }
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            $path = Fs::join($current, $name);
            $relative = substr($path, strlen(rtrim($root, '/')) + 1);
            if (self::ignored($relative)) {
                continue;
            }
            foreach ($exclusions as $exclusion) {
                if (Fs::startsWith($relative, $exclusion)) {
                    continue 2;
                }
            }
            $type = Fs::entryType($path);
            if ($type === 'link') {
                throw new Failure('mobile application bundles cannot contain symlinks: ' . Fs::display($relative));
            }
            $target = Fs::join($destination, $relative);
            if ($type === 'dir') {
                $error = Fs::makeDirAll($target);
                if ($error !== null) {
                    throw new Failure('cannot create ' . Fs::display($target) . ': ' . $error);
                }
                self::copyProjectFiles($root, $path, $destination, $budget, $exclusions, $seeds);
            } elseif ($type === 'file') {
                $bytes = (int) filesize($path);
                $budget['files']++;
                $budget['bytes'] += $bytes;
                if ($budget['files'] > self::MAX_PROJECT_FILES || $bytes > self::MAX_FILE_BYTES || $budget['bytes'] > self::MAX_PROJECT_BYTES) {
                    throw new Failure('mobile application exceeds the safe bundle file or size limits');
                }
                $error = Fs::makeDirAll(dirname($target));
                if ($error !== null) {
                    throw new Failure('cannot create parent for ' . Fs::display($target) . ': ' . $error);
                }
                if ($seeds !== null) {
                    // The source's stat (cached by filesize) and the second
                    // before the copy read it: the dev index's trust rule.
                    $mtime = @filemtime($path);
                    $ctime = @filectime($path);
                    $copiedAt = time();
                }
                $error = Fs::copy($path, $target);
                if ($error !== null) {
                    throw new Failure('cannot copy ' . Fs::display($relative) . ': ' . $error);
                }
                if ($seeds !== null) {
                    $copied = @file_get_contents($target);
                    if ($copied !== false && strlen($copied) === $bytes && $mtime !== false && $ctime !== false) {
                        $seeds[$relative] = [$bytes, $mtime, hash('sha256', $copied, true), $copiedAt, $ctime];
                    }
                }
            }
        }
    }

    /**
     * `.pamignore`: exact project-relative files/directories, deliberately
     * not gitignore globs.
     *
     * @return list<string>
     */
    public static function readExclusions(string $root): array
    {
        $file = Fs::join($root, '.pamignore');
        clearstatcache();
        if (!file_exists($file) && Fs::errno($file) === 2) {
            return [];
        }
        $source = Fs::readToString($file, $error);
        if ($source === null) {
            throw new Failure('cannot read ' . Fs::display($file) . ': ' . $error);
        }

        return self::parseExclusions($source);
    }

    /** @return list<string> */
    public static function parseExclusions(string $source): array
    {
        $paths = [];
        foreach (Engine::lines($source) as $line) {
            $line = Tools::trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $path = rtrim($line, '/');
            $normal = true;
            foreach (Fs::components($path) as [$kind]) {
                if ($kind !== 'normal') {
                    $normal = false;
                }
            }
            if ($path === '' || strpbrk($line, '*?!:\\') !== false || !$normal) {
                throw new Failure('invalid .pamignore path: ' . $line . '; use exact project-relative paths');
            }
            $paths[] = $path;
        }

        return $paths;
    }

    /** `ignored_project_path`: hidden, generated and SDK host-only paths. */
    public static function ignored(string $relative): bool
    {
        $components = [];
        if (preg_match('//u', $relative) === 1) {
            // '/' never occurs inside a UTF-8 sequence: every component is
            // valid, so one check replaces one per component.
            foreach (explode('/', $relative) as $value) {
                if ($value !== '' && $value !== '.' && $value !== '..') {
                    $components[] = $value;
                }
            }
        } else {
            foreach (Fs::components($relative) as [$kind, $value]) {
                if ($kind === 'normal' && preg_match('//u', $value) === 1) {
                    $components[] = $value;
                }
            }
        }
        if ($components === []) {
            return false;
        }
        // SDK host material lives under vendor/pushinbr/ only.
        if (str_contains($relative, 'pushinbr') && BundlePaths::isSdkHostMaterial($relative)) {
            return true;
        }
        foreach ($components as $index => $component) {
            if (self::ignoredComponent($component, $index)) {
                return true;
            }
        }
        $extension = Fs::extension($relative);

        return $extension === 'pyc' || $extension === 'pyo';
    }

    /** How Bundle::ignoredChildByRule() checks the children of a directory. */
    public const int CHILDREN_CHECKED = 0;
    public const int CHILDREN_IGNORED = 1;
    public const int CHILDREN_SDK = 2;

    /**
     * `ignored("$parent/$name")` for a directory walk: `$parent` is a clean
     * relative path (no empty, `.` or `..` component; '' for the root) that
     * is not ignored itself, `$parentParts` its `BundlePaths` parts and
     * `$validParents` how many of them are valid UTF-8. Only the new
     * component and the SDK host rules need checking then.
     *
     * @param list<string> $parentParts
     */
    public static function ignoredChild(array $parentParts, int $validParents, string $name): bool
    {
        return self::ignoredChildByRule(self::childRule($parentParts), $parentParts, $validParents, $name);
    }

    /**
     * The directory half of ignoredChild(), computed once per directory:
     * a CHILDREN_* constant.
     *
     * @param list<string> $parentParts
     */
    public static function childRule(array $parentParts): int
    {
        if (count($parentParts) < 3 || $parentParts[0] !== 'vendor' || $parentParts[1] !== 'pushinbr') {
            return self::CHILDREN_CHECKED;
        }

        return BundlePaths::isHostDirectory($parentParts) ? self::CHILDREN_IGNORED : self::CHILDREN_SDK;
    }

    /**
     * ignoredChild() with the directory's childRule().
     *
     * @param list<string> $parentParts
     */
    public static function ignoredChildByRule(int $rule, array $parentParts, int $validParents, string $name): bool
    {
        if ($rule === self::CHILDREN_IGNORED) {
            return true;
        }
        if (preg_match('//u', $name) === 1) {
            if (self::ignoredComponent($name, $validParents)
                || ($rule === self::CHILDREN_SDK && BundlePaths::isHostChild($parentParts, $name))) {
                return true;
            }
        } elseif ($validParents === 0) {
            return false;
        }
        $extension = BundlePaths::nameExtension($name);

        return $extension === 'pyc' || $extension === 'pyo';
    }

    private static function ignoredComponent(string $component, int $index): bool
    {
        return str_starts_with($component, '.') || $component === '__pycache__'
            || in_array($component, ['node_modules', 'target', 'dist', 'build'], true)
            || ($index > 0 && $component === 'vendor');
    }

    /**
     * Compiles the bundle's `.pam` components on the build host into the
     * relocatable cache the runtime loads at boot (`pam-prebuilt/components`).
     */
    private static function prebuildComponents(string $destination): void
    {
        if (!is_dir(Fs::join($destination, 'src')) || !is_file(Fs::join($destination, 'composer.json'))
            || !is_file(Fs::join($destination, 'vendor/autoload.php'))) {
            return;
        }
        $php = HostPhp::program();
        $strict = self::runPrebuild($php, $destination, true);
        if ($strict === 0) {
            return;
        }
        if (self::$releaseStaging) {
            throw new Failure('precompiling PAM components in strict mode failed (' . Rust::exitStatus($strict) . '); release builds run '
                . 'strict, so these components would abort the app at boot (see the PAM210x errors above)');
        }
        fwrite(STDERR, "PAM Native warning: components fail strict validation (see above). This debug build "
            . "precompiles them leniently; a release build of the same code fails.\n");
        $status = self::runPrebuild($php, $destination, false);
        if ($status !== 0) {
            throw new Failure('precompiling PAM components failed (' . Rust::exitStatus($status) . ')');
        }
    }

    private static function runPrebuild(string $php, string $destination, bool $strict): int
    {
        $status = Process::status($php, ['-r', self::PREBUILD], false, $destination, [
            ...(HostPhp::environment() ?? []),
            'PAM_NATIVE_MODE' => null,
            'PAM_NATIVE_STRICT' => $strict ? '1' : null,
        ]);
        if (is_string($status)) {
            throw new Failure('cannot start ' . $php . ' to precompile PAM components: ' . $status);
        }

        return $status;
    }

    /** Warns about PHP extensions the mobile runtime does not compile. */
    private static function auditRuntimeExtensions(Project $project, string $destination): void
    {
        if (!is_file(Fs::join($destination, 'vendor/autoload.php'))) {
            return;
        }
        try {
            $extensions = implode(',', Runtime::resolve($project->manifest, Runtime::pamHome())->release['extensions']);
        } catch (Failure) {
            $extensions = '';
        }
        $status = Process::status(HostPhp::program(), ['-r', self::RUNTIME_EXTENSION_AUDIT], false, $destination, [
            ...(HostPhp::environment() ?? []),
            'PAM_NATIVE_RUNTIME_EXTENSIONS' => $extensions,
            'PAM_NATIVE_MODE' => null,
            'PAM_NATIVE_STRICT' => null,
        ]);
        if (is_string($status)) {
            fwrite(STDERR, 'PAM Native warning: cannot run the mobile PHP extension audit: ' . $status . "\n");
        } elseif ($status !== 0) {
            fwrite(STDERR, 'PAM Native warning: the mobile PHP extension audit stopped (' . Rust::exitStatus($status) . ")\n");
        }
    }

    /** Warns about elements a TV remote cannot reach (`targets: android-tv`). */
    private static function auditTvReachability(string $destination): void
    {
        if (!is_file(Fs::join($destination, 'vendor/autoload.php'))) {
            return;
        }
        $status = Process::status(HostPhp::program(), ['-r', self::TV_AUDIT], false, $destination, [
            ...(HostPhp::environment() ?? []),
            'PAM_NATIVE_MODE' => null,
            'PAM_NATIVE_STRICT' => null,
        ]);
        if (is_string($status)) {
            fwrite(STDERR, 'PAM Native warning: cannot run the TV reachability audit: ' . $status . "\n");
        } elseif ($status !== 0) {
            fwrite(STDERR, 'PAM Native warning: the TV reachability audit stopped (' . Rust::exitStatus($status) . ")\n");
        }
    }

    /** The SDK's build-time audits leave the bundle once they ran. */
    private static function pruneBuildTooling(string $destination): void
    {
        $tooling = Fs::join($destination, 'vendor/pushinbr/pam-native/packages/native/src/Tooling');
        if (is_dir($tooling)) {
            $error = Fs::removeDirAll($tooling);
            if ($error !== null) {
                throw new Failure('cannot remove ' . Fs::display($tooling) . ': ' . $error);
            }
        }
    }

    /** sha256 over `relative path \0 bytes` of every file but manifest.sha256. */
    public static function directoryDigest(string $root): string
    {
        $context = hash_init('sha256');
        foreach (self::filesIn($root) as $file) {
            if (Fs::fileName($file) === 'manifest.sha256') {
                continue;
            }
            hash_update($context, str_replace('\\', '/', Rust::lossy(substr($file, strlen(rtrim($root, '/')) + 1))) . "\0");
            $error = null;
            $bytes = Fs::read($file, $error);
            if ($bytes === null) {
                throw new Failure('cannot read ' . Fs::display($file) . ': ' . $error);
            }
            hash_update($context, $bytes);
        }

        return hash_final($context);
    }

    /**
     * Every non-directory entry below `$root`, in Rust `Path` order of the
     * relative paths (component by component).
     *
     * @return list<string>
     */
    public static function filesIn(string $root): array
    {
        $files = [];
        $visit = static function (string $directory) use (&$visit, &$files): void {
            $names = Fs::readDir($directory, $error);
            if ($names === null) {
                throw new Failure('cannot read ' . Fs::display($directory) . ': ' . $error);
            }
            foreach ($names as $name) {
                $path = Fs::join($directory, $name);
                if (Fs::entryType($path) === 'dir') {
                    $visit($path);
                } else {
                    $files[] = $path;
                }
            }
        };
        $visit($root);
        $prefix = strlen(rtrim($root, '/')) + 1;
        usort($files, static fn (string $left, string $right): int => Fs::compare(substr($left, $prefix), substr($right, $prefix)));

        return $files;
    }

    /**
     * Writes the `PNB1` pack: `PNB1`, little-endian u32 index length, the
     * UTF-8 index, then raw-deflate chunks. Index lines: `<sha256> <size> a
     * <path>` (plain APK asset), `c <compressed> <uncompressed>` (starts a
     * chunk) and `<sha256> <size> p <path>` (a file of the current chunk).
     * Packed files are removed from `$root`.
     *
     * The chunks are deflated with zlib: valid raw deflate streams of the same
     * bytes as the Rust CLI's miniz_oxide output, not the same compressed bytes.
     */
    public static function writePack(string $root, string $target): void
    {
        $plain = '';
        $chunks = '';
        $data = '';
        $chunkIndex = '';
        $chunk = '';
        $packed = [];
        $flush = static function () use (&$chunk, &$chunkIndex, &$chunks, &$data): void {
            if ($chunk === '') {
                return;
            }
            $compressed = (string) gzdeflate($chunk, 9, ZLIB_ENCODING_RAW);
            $chunks .= 'c ' . strlen($compressed) . ' ' . strlen($chunk) . "\n" . $chunkIndex;
            $data .= $compressed;
            $chunk = '';
            $chunkIndex = '';
        };
        $prefix = strlen(rtrim($root, '/')) + 1;
        foreach (self::filesIn($root) as $file) {
            $relative = str_replace('\\', '/', Rust::lossy(substr($file, $prefix)));
            $contents = Fs::read($file, $error);
            if ($contents === null) {
                throw new Failure('cannot read ' . Fs::display($file) . ': ' . $error);
            }
            $digest = hash('sha256', $contents);
            if (self::packed($relative)) {
                $chunkIndex .= $digest . ' ' . strlen($contents) . ' p ' . $relative . "\n";
                $chunk .= $contents;
                $packed[] = $file;
                if (strlen($chunk) >= self::PACK_CHUNK_BYTES) {
                    $flush();
                }
            } else {
                $plain .= $digest . ' ' . strlen($contents) . ' a ' . $relative . "\n";
            }
        }
        $flush();
        $index = $plain . $chunks;
        Fs::writeAtomic($target, 'PNB1' . pack('V', strlen($index)) . $index . $data);
        foreach ($packed as $file) {
            $error = Fs::removeFile($file);
            if ($error !== null) {
                throw new Failure('cannot remove ' . Fs::display($file) . ': ' . $error);
            }
        }
        self::removeEmptyDirectories($root);
    }

    /** PHP code and the prebuilt component cache go into the pack. */
    public static function packed(string $relative): bool
    {
        return str_starts_with($relative, 'pam-prebuilt/') || str_ends_with($relative, '.php') || str_ends_with($relative, '.pam');
    }

    private static function removeEmptyDirectories(string $directory): void
    {
        $names = Fs::readDir($directory, $error);
        if ($names === null) {
            throw new Failure('cannot read ' . Fs::display($directory) . ': ' . $error);
        }
        foreach ($names as $name) {
            $path = Fs::join($directory, $name);
            if (Fs::entryType($path) !== 'dir') {
                continue;
            }
            self::removeEmptyDirectories($path);
            $children = Fs::readDir($path, $error);
            if ($children === null) {
                throw new Failure((string) $error);
            }
            if ($children === []) {
                error_clear_last();
                if (!@rmdir($path)) {
                    throw new Failure('cannot remove ' . Fs::display($path) . ': ' . Fs::lastError($path));
                }
            }
        }
    }
}
