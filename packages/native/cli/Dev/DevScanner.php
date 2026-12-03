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

    /** @var array<string, array{0: int, 1: int, 2: string, 3: int}> path => size, mtime, digest, second hashed */
    private array $hashes = [];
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
        $exclusions = Bundle::readExclusions($root);
        $entries = [];
        $budget = ['files' => 0, 'bytes' => 0];
        $seen = [];
        $this->nextIgnored = [];
        $this->nextBundlePaths = [];
        $this->visit($root, $root, $exclusions, $budget, $entries, $seen);
        $this->hashes = array_intersect_key($this->hashes, $seen);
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
        $names = Fs::readDir($directory, $error);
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
    private function visit(string $root, string $current, array $exclusions, array &$budget, array &$entries, array &$seen): void
    {
        $names = Fs::readDir($current, $error);
        if ($names === null) {
            throw new Failure('cannot read ' . Fs::display($current) . ': ' . $error);
        }
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            $path = Fs::join($current, $name);
            $relative = substr($path, strlen(rtrim($root, '/')) + 1);
            $ignored = $this->nextIgnored[$relative] = $this->ignored[$relative] ?? Bundle::ignored($relative);
            if ($ignored) {
                continue;
            }
            foreach ($exclusions as $excluded) {
                if (Fs::startsWith($relative, $excluded)) {
                    continue 2;
                }
            }
            $metadata = @lstat($path);
            if ($metadata === false) {
                throw new Failure('cannot inspect ' . Fs::display($path) . ': ' . Fs::errorText($path));
            }
            $type = $metadata['mode'] & 0170000;
            if ($type === 0120000) {
                throw new Failure('mobile application bundles cannot contain symlinks: ' . Fs::display($relative));
            }
            if ($type === 0040000) {
                $this->visit($root, $path, $exclusions, $budget, $entries, $seen);
                continue;
            }
            if ($type !== 0100000) {
                continue;
            }
            $size = $metadata['size'];
            $budget['files']++;
            $budget['bytes'] += $size;
            if ($size > self::MAX_FILE_BYTES) {
                throw new Failure('hot reload file exceeds 8 MiB: ' . Fs::display($relative));
            }
            if ($budget['files'] > self::MAX_PROJECT_FILES || $budget['bytes'] > self::MAX_PROJECT_BYTES) {
                throw new Failure('mobile application exceeds the safe bundle file or size limits');
            }
            $bundlePath = $this->nextBundlePaths[$relative] = $this->bundlePaths[$relative] ?? AndroidBuild::bundlePath($relative);
            $mtime = $metadata['mtime'];
            $cached = $this->hashes[$relative] ?? null;
            if ($cached !== null && $cached[0] === $size && $cached[1] === $mtime && $mtime < $cached[3]) {
                $digest = $cached[2];
            } else {
                $now = time();
                $bytes = Fs::read($path, $error);
                if ($bytes === null) {
                    throw new Failure('cannot read ' . Fs::display($path) . ': ' . $error);
                }
                if (strlen($bytes) !== $size) {
                    // Written while scanning: the next poll sees the final file.
                    throw new Failure(Fs::display($relative) . ' changed while it was indexed');
                }
                $digest = hash('sha256', $bytes, true);
                $this->hashes[$relative] = [$size, $mtime, $digest, $now];
            }
            $seen[$relative] = true;
            $entries[] = ['path' => $bundlePath, 'sha256' => $digest, 'size' => $size, 'file' => $path, 'memory' => null];
        }
    }
}
