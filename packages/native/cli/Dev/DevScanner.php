<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Dev;

use Pam\Native\Cli\Commands\AndroidBuild;
use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Project\Bundle;
use Pam\Native\Cli\Project\Project;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Rust;

/**
 * The development index of the files a bundle would stage (same exclusions
 * and limits as `Bundle::stageAt`), without copying them, and the change
 * detector polled every 100 ms.
 *
 * PHP sees modification times in whole seconds (Rust in nanoseconds), so a
 * file is only trusted unread when it was last modified before the second
 * in which it was hashed ("racy" entries are hashed again), and the change
 * detector also hashes the files of the most recent modification second.
 * Edits within one second are therefore detected like in Rust; only a
 * `touch` that keeps the second and the bytes goes unnoticed (Rust reports
 * a change, finds the same manifest and publishes nothing).
 */
final class DevScanner
{
    private const int MAX_PROJECT_FILES = 10_000;
    private const int MAX_FILE_BYTES = 8 * 1024 * 1024;
    private const int MAX_PROJECT_BYTES = 128 * 1024 * 1024;
    /** The index kept between sessions, in the user cache (one per project). */
    private const int CACHE_FORMAT = 1;

    /**
     * path => size, mtime, digest, second hashed, ctime. A digest is reused
     * only while size, mtime and ctime are unchanged and both times are
     * older than the second it was hashed in; ctime cannot be set back by
     * tools that restore mtimes, so this also holds between sessions.
     *
     * @var array<string, array{0: int, 1: int, 2: string, 3: int, 4: int}>
     */
    private array $hashes = [];
    private ?string $cacheFile = null;
    private bool $cacheDirty = false;
    /** @var array<string, array{0: int, 1: int, 2: string, 3: int}> the change detector's content hashes */
    private array $contents = [];
    /** @var array<string, true> */
    private array $contentsUsed = [];
    /**
     * `Bundle::ignored` and `AndroidBuild::bundlePath` per relative path, from
     * the previous scan: both depend only on the path, and recomputing them
     * for every file was most of the time of a rescan after one edit.
     *
     * @var array<string, bool>
     */
    private array $ignored = [];
    /** @var array<string, string> */
    private array $bundlePaths = [];
    /** @var array<string, bool> */
    private array $nextIgnored = [];
    /** @var array<string, string> */
    private array $nextBundlePaths = [];

    public function manifest(Project $project): Manifest
    {
        return $this->manifestAt($project->root, $project->manifest['entry']);
    }

    public function manifestAt(string $root, string $entry): Manifest
    {
        clearstatcache();
        if ($this->cacheFile === null) {
            $this->load($root);
        }
        $exclusions = Bundle::readExclusions($root);
        $entries = [];
        $budget = ['files' => 0, 'bytes' => 0];
        $seen = [];
        $this->nextIgnored = [];
        $this->nextBundlePaths = [];
        $this->visit($root, $root, [], 0, $exclusions, $budget, $entries, $seen);
        $kept = array_intersect_key($this->hashes, $seen);
        if (count($kept) !== count($this->hashes) || count($this->nextIgnored) !== count($this->ignored)) {
            $this->cacheDirty = true;
        }
        $this->hashes = $kept;
        $this->ignored = $this->nextIgnored;
        $this->bundlePaths = $this->nextBundlePaths;
        $this->nextIgnored = $this->nextBundlePaths = [];
        if (!Fs::same($entry, 'index.php')) {
            $entry = str_replace('\\', '/', Rust::lossy($entry));
            if (str_contains($entry, "'")) {
                throw new Failure('mobile entry cannot contain a single quote');
            }
            $entries = array_values(array_filter($entries, static fn (array $candidate): bool => $candidate['path'] !== 'index.php'));
            $entries[] = Manifest::memoryEntry('index.php', "<?php\n\ndeclare(strict_types=1);\n\nrequire __DIR__.'/{$entry}';\n");
        }

        return Manifest::create($entries);
    }

    /**
     * `dev_fingerprint`: application sources (vendor excluded) plus
     * Composer's installed list, so a `composer update` republishes the
     * vendor files it changed. Errors reading the tree end the session.
     */
    public function fingerprint(string $root): string
    {
        clearstatcache();
        $this->contentsUsed = [];
        $state = ['count' => 0, 'latest' => 0, 'recent' => []];
        $this->watch($root, $root, $state);
        // Composer path repositories symlink a local package into vendor/:
        // watch those sources too, so editing them hot-reloads like app code.
        foreach (self::linkedVendorPackages($root) as $package) {
            $this->watch($package, $package, $state);
        }
        $recent = '';
        foreach ($state['recent'] as [$path, $size]) {
            $recent .= $path . "\0" . $size . "\0" . $this->contentHash($path, $size, $state['latest']) . "\n";
        }
        $installed = Fs::join($root, 'vendor/composer/installed.json');
        $vendor = @stat($installed);
        $vendorPart = $vendor === false ? '0' : $vendor['mtime'] . ':' . $vendor['size'] . ':' . $this->contentHash($installed, $vendor['size'], $vendor['mtime']);

        $this->contents = array_intersect_key($this->contents, $this->contentsUsed);

        return $state['count'] . '|' . $state['latest'] . '|' . hash('sha256', $recent) . '|' . $vendorPart;
    }

    private function watch(string $projectRoot, string $directory, array &$state): void
    {
        $names = self::names($directory, $error);
        if ($names === null) {
            throw new Failure((string) $error);
        }
        foreach ($names as $name) {
            $path = Fs::join($directory, $name);
            $relative = Fs::startsWith($path, $projectRoot) ? ltrim(substr($path, strlen(rtrim($projectRoot, '/'))), '/') : $path;
            if (($this->ignored[$relative] ?? Bundle::ignored($relative)) || Fs::extension($path) === 'log') {
                continue;
            }
            foreach (Fs::components($relative) as [, $component]) {
                if ($component === 'vendor') {
                    continue 2;
                }
            }
            $metadata = @lstat($path);
            if ($metadata === false) {
                throw new Failure(Fs::errorText($path));
            }
            $type = $metadata['mode'] & 0170000;
            if ($type === 0040000) {
                $this->watch($projectRoot, $path, $state);
            } elseif ($type === 0100000) {
                $state['count'] += $metadata['size'] + 1;
                if ($metadata['mtime'] > $state['latest']) {
                    $state['latest'] = $metadata['mtime'];
                    $state['recent'] = [];
                }
                if ($metadata['mtime'] === $state['latest']) {
                    $state['recent'][] = [$path, $metadata['size']];
                }
            }
        }
    }

    /**
     * Writes the index for the next session when it changed (atomically;
     * a failure only costs the next session a full index). Called while
     * the session is idle, never between a save and its reload.
     */
    public function persist(): void
    {
        if (!$this->cacheDirty || $this->cacheFile === null || $this->cacheFile === '') {
            return;
        }
        $this->cacheDirty = false;
        $directory = dirname($this->cacheFile);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            return;
        }
        $data = serialize([
            'format' => self::CACHE_FORMAT, 'rules' => self::rulesStamp(),
            'hashes' => $this->hashes, 'ignored' => $this->ignored, 'bundlePaths' => $this->bundlePaths,
        ]);
        $temporary = $this->cacheFile . '.' . getmypid() . '.tmp';
        if (@file_put_contents($temporary, $data) !== strlen($data) || !@rename($temporary, $this->cacheFile)) {
            @unlink($temporary);
        }
    }

    /** Whether bundle staging hands its digests to the dev index (pam dev only). */
    private static bool $collecting = false;

    /** @var array<string, array<array-key, array{int, int, string, int, int}>> project root => seeded entries */
    private static array $seeds = [];

    /**
     * Called by `pam dev` before its build: the bundle staging then hashes
     * every file it copies (Bundle::stageAt) and the session's first index
     * reuses those digests instead of reading and hashing the project again.
     */
    public static function collectSeeds(): void
    {
        self::$collecting = true;
    }

    public static function collecting(): bool
    {
        return self::$collecting;
    }

    /**
     * Digests computed elsewhere for files of `$root`, for the next index in
     * this process. Each tuple is an index entry (size, mtime, digest, second
     * hashed, ctime) and is trusted under the same rule.
     *
     * @param array<array-key, array{int, int, string, int, int}> $hashes
     */
    public static function seed(string $root, array $hashes): void
    {
        self::$seeds[$root] = $hashes + (self::$seeds[$root] ?? []);
    }

    /** Loads the previous session's index, if it is valid for these rules. */
    private function load(string $root): void
    {
        $this->loadSaved($root);
        if (isset(self::$seeds[$root])) {
            foreach (self::$seeds[$root] as $relative => $hash) {
                $this->hashes[$relative] = $hash;
            }
            unset(self::$seeds[$root]);
            $this->cacheDirty = true;
        }
    }

    private function loadSaved(string $root): void
    {
        $this->cacheFile = self::cachePath($root);
        if ($this->cacheFile === '') {
            return;
        }
        $data = @file_get_contents($this->cacheFile);
        if ($data === false) {
            return;
        }
        $value = @unserialize($data, ['allowed_classes' => false, 'max_depth' => 4]);
        if (!is_array($value) || ($value['format'] ?? null) !== self::CACHE_FORMAT || ($value['rules'] ?? null) !== self::rulesStamp()
            || !is_array($value['hashes'] ?? null) || !is_array($value['ignored'] ?? null) || !is_array($value['bundlePaths'] ?? null)) {
            return;
        }
        foreach ($value['hashes'] as $path => $hash) {
            if ((!is_string($path) && !is_int($path)) || !is_array($hash) || count($hash) !== 5 || !is_int($hash[0]) || !is_int($hash[1])
                || !is_string($hash[2]) || strlen($hash[2]) !== 32 || !is_int($hash[3]) || !is_int($hash[4])) {
                return;
            }
        }
        foreach ($value['ignored'] as $path => $ignored) {
            if ((!is_string($path) && !is_int($path)) || !is_bool($ignored)) {
                return;
            }
        }
        foreach ($value['bundlePaths'] as $path => $bundlePath) {
            if ((!is_string($path) && !is_int($path)) || !is_string($bundlePath)) {
                return;
            }
        }
        $this->hashes = $value['hashes'];
        $this->ignored = $value['ignored'];
        $this->bundlePaths = $value['bundlePaths'];
    }

    /** `$XDG_CACHE_HOME/pam-native/dev-index/<project>.cache` ('' without a cache directory). */
    private static function cachePath(string $root): string
    {
        if (getenv('PAM_NATIVE_DEV_INDEX_CACHE') === '0') {
            return '';
        }
        $cache = getenv('XDG_CACHE_HOME');
        if (!is_string($cache) || !str_starts_with($cache, '/')) {
            $home = getenv('HOME');
            if (!is_string($home) || !str_starts_with($home, '/')) {
                return '';
            }
            $cache = Fs::join($home, '.cache');
        }
        $canonical = Fs::canonicalize($root) ?? $root;

        return Fs::join($cache, 'pam-native/dev-index/' . substr(hash('sha256', $canonical), 0, 32) . '.cache');
    }

    /** Changes when the CLI's ignore or bundle path rules may have changed. */
    private static function rulesStamp(): string
    {
        static $stamp = null;
        if ($stamp === null) {
            $stamp = '';
            foreach ([__FILE__, dirname(__DIR__) . '/Project/Bundle.php', dirname(__DIR__) . '/Project/BundlePaths.php', dirname(__DIR__) . '/Commands/AndroidBuild.php'] as $file) {
                $stamp .= $file . ':' . @filesize($file) . ':' . @filemtime($file) . ';';
            }
        }

        return $stamp;
    }

    /**
     * The entry names of a directory in no particular order, like
     * `Fs::readDir` (one `scandir` call; `Fs::readDir` reports the error).
     *
     * @return list<string>|null
     */
    private static function names(string $directory, ?string &$error = null): ?array
    {
        $entries = @scandir($directory, SCANDIR_SORT_NONE);
        if ($entries === false) {
            return Fs::readDir($directory, $error);
        }
        $names = [];
        foreach ($entries as $name) {
            if ($name !== '.' && $name !== '..') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** The SHA-256 of a file, cached while its modification second is over. */
    private function contentHash(string $path, int $size, int $mtime): string
    {
        $this->contentsUsed[$path] = true;
        $cached = $this->contents[$path] ?? null;
        if ($cached !== null && $cached[0] === $size && $cached[1] === $mtime && $mtime < $cached[3]) {
            return $cached[2];
        }
        $now = time();
        $digest = hash_file('sha256', $path);
        $digest = $digest === false ? '' : $digest;
        $this->contents[$path] = [$size, $mtime, $digest, $now];

        return $digest;
    }

    /**
     * `vendor/<vendor>/<package>` entries that are symlinks (Composer path
     * repositories), resolved to their source directories.
     *
     * @return list<string>
     */
    private static function linkedVendorPackages(string $root): array
    {
        $vendor = Fs::join($root, 'vendor');
        $vendors = Fs::readDir($vendor) ?? [];
        $packages = [];
        foreach ($vendors as $name) {
            $directory = Fs::join($vendor, $name);
            if (Fs::entryType($directory) !== 'dir') {
                continue;
            }
            foreach (Fs::readDir($directory) ?? [] as $package) {
                $link = Fs::join($directory, $package);
                if (Fs::entryType($link) === 'link') {
                    $target = Fs::canonicalize($link);
                    if ($target !== null && is_dir($target)) {
                        $packages[] = $target;
                    }
                }
            }
        }
        sort($packages, SORT_STRING);

        return $packages;
    }

    /**
     * @param list<string> $exclusions
     * @param array{files: int, bytes: int} $budget
     * @param list<array> $entries
     * @param array<string, true> $seen
     */
    /**
     * @param list<string> $parts `$current`'s `BundlePaths` parts (relative to the root)
     * @param int $validParts how many of them are valid UTF-8
     */
    private function visit(string $root, string $current, array $parts, int $validParts, array $exclusions, array &$budget, array &$entries, array &$seen): void
    {
        $names = self::names($current, $error);
        if ($names === null) {
            throw new Failure('cannot read ' . Fs::display($current) . ': ' . $error);
        }
        sort($names, SORT_STRING);
        // Fs::join($current, $name) and the root-relative path, hoisted.
        $base = str_ends_with($current, '/') ? $current : $current . '/';
        $rootLength = strlen(rtrim($root, '/')) + 1;
        $rule = Bundle::childRule($parts);
        $previous = $this->ignored;
        $next = &$this->nextIgnored;
        foreach ($names as $name) {
            $path = $base . $name;
            $relative = substr($path, $rootLength);
            $ignored = $previous[$relative] ?? null;
            if ($ignored === null) {
                // `$current` was not ignored (or is the root): checking the
                // new component is enough (Bundle::ignoredChild).
                $ignored = Bundle::ignoredChildByRule($rule, $parts, $validParts, $name);
                $this->cacheDirty = true;
            }
            $next[$relative] = $ignored;
            if ($ignored) {
                continue;
            }
            foreach ($exclusions as $excluded) {
                if (Fs::startsWith($relative, $excluded)) {
                    continue 2;
                }
            }
            // filetype() is an lstat; size and time then come from one stat
            // of the same regular file (cheaper than lstat()'s array).
            $type = @filetype($path);
            if ($type === false) {
                throw new Failure('cannot inspect ' . Fs::display($path) . ': ' . Fs::errorText($path));
            }
            if ($type === 'link') {
                throw new Failure('mobile application bundles cannot contain symlinks: ' . Fs::display($relative));
            }
            if ($type === 'dir') {
                $valid = preg_match('//u', $name) === 1;
                $this->visit($root, $path, [...$parts, $valid ? $name : ''], $validParts + ($valid ? 1 : 0), $exclusions, $budget, $entries, $seen);
                continue;
            }
            if ($type !== 'file') {
                continue;
            }
            $size = @filesize($path);
            $mtime = @filemtime($path);
            $ctime = @filectime($path);
            if ($size === false || $mtime === false || $ctime === false) {
                throw new Failure('cannot inspect ' . Fs::display($path) . ': ' . Fs::errorText($path));
            }
            $budget['files']++;
            $budget['bytes'] += $size;
            if ($size > self::MAX_FILE_BYTES) {
                throw new Failure('hot reload file exceeds 8 MiB: ' . Fs::display($relative));
            }
            if ($budget['files'] > self::MAX_PROJECT_FILES || $budget['bytes'] > self::MAX_PROJECT_BYTES) {
                throw new Failure('mobile application exceeds the safe bundle file or size limits');
            }
            $bundlePath = $this->bundlePaths[$relative] ?? null;
            if ($bundlePath === null) {
                // AndroidBuild::bundlePath's own fast path, without loading
                // that class for the common case.
                $bundlePath = preg_match('#^[A-Za-z0-9._-]{1,255}(?:/[A-Za-z0-9._-]{1,255})*$#D', $relative) === 1
                    && strlen($relative) <= 65535 && preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $relative) !== 1
                    ? $relative : AndroidBuild::bundlePath($relative);
                $this->cacheDirty = true;
            }
            $this->nextBundlePaths[$relative] = $bundlePath;
            $cached = $this->hashes[$relative] ?? null;
            if ($cached !== null && $cached[0] === $size && $cached[1] === $mtime && $cached[4] === $ctime
                && $mtime < $cached[3] && $ctime < $cached[3]) {
                $digest = $cached[2];
            } else {
                $now = time();
                // A regular file (lstat above): read it directly, and ask
                // Fs::read only for the error text when that fails.
                $bytes = @file_get_contents($path);
                if ($bytes === false) {
                    $bytes = Fs::read($path, $error);
                }
                if ($bytes === null) {
                    throw new Failure('cannot read ' . Fs::display($path) . ': ' . $error);
                }
                if (strlen($bytes) !== $size) {
                    // Written while scanning: the next poll sees the final file.
                    throw new Failure(Fs::display($relative) . ' changed while it was indexed');
                }
                $digest = hash('sha256', $bytes, true);
                $this->hashes[$relative] = [$size, $mtime, $digest, $now, $ctime];
                $this->cacheDirty = true;
            }
            $seen[$relative] = true;
            $entries[] = ['path' => $bundlePath, 'sha256' => $digest, 'size' => $size, 'file' => $path, 'memory' => null];
        }
    }
}
