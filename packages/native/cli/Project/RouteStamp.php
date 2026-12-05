<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

/**
 * Skips the route compiler subprocess when none of its inputs changed.
 *
 * The compiler lists the files it loaded (`--deps`): routes.php, the screens
 * and every class or Composer file it autoloaded. The stamp records their
 * size and modification time, the listing of `src/` (the route checks read
 * every PHP file there and component discovery every `.pam` file), the
 * generated files and the command line. A file modified in or after the
 * second the compilation started is never trusted, so edits made during a
 * compilation, or within the same second as it, recompile next time (the
 * files the compiler itself writes, its output and `.pam-native/` caches,
 * only have to match). `PAM_NATIVE_ROUTES_CACHE=0` always recompiles.
 */
final class RouteStamp
{
    private const int VERSION = 2;
    private const string PATH = '.pam-native/routes.stamp.json';

    public readonly string $depsPath;
    private readonly string $path;
    private readonly int $started;
    /** The validated route manifest of the current stamp. */
    public ?array $manifestData = null;

    private function __construct(
        private readonly string $root,
        private readonly string $key,
        private readonly string $output,
        private readonly string $manifest,
    ) {
        $this->path = $root . '/' . self::PATH;
        $this->depsPath = $root . '/.pam-native/routes.deps.json';
        $this->started = time();
    }

    /** @param list<string> $arguments */
    public static function forCompile(string $root, string $program, array $arguments, string $output, string $manifest): self
    {
        $resolved = str_contains($program, '/') ? $program : (self::which($program) ?? $program);
        $key = hash('sha256', json_encode([self::VERSION, PHP_OS_FAMILY, $resolved, self::stat($resolved), $arguments,
            getenv('PHP_INI_SCAN_DIR'), getenv('PHPRC')], JSON_THROW_ON_ERROR));

        return new self($root, $key, rtrim($output, '/') . '/', $manifest);
    }

    /** True when the last successful compilation still applies. */
    public function current(): bool
    {
        if (getenv('PAM_NATIVE_ROUTES_CACHE') === '0') {
            return false;
        }
        $contents = @file_get_contents($this->path);
        $stamp = is_string($contents) ? json_decode($contents, true) : null;
        if (!is_array($stamp) || ($stamp['key'] ?? null) !== $this->key || !is_int($stamp['started'] ?? null)
            || !is_array($stamp['inputs'] ?? null) || !is_array($stamp['tree'] ?? null)) {
            return false;
        }
        $started = $stamp['started'];
        foreach ($stamp['inputs'] as $file => $recorded) {
            if (!$this->unchanged((string) $file, $recorded, $started)) {
                return false;
            }
        }

        if ($this->tree() !== $stamp['tree'] || !self::trusted($stamp['tree'], $started, $this->generated())) {
            return false;
        }
        $this->manifestData = is_array($stamp['manifest'] ?? null) ? $stamp['manifest'] : null;

        return true;
    }

    /**
     * Stores the stamp of the compilation that just succeeded, with the
     * manifest it produced (already validated by Routes::readManifest).
     */
    public function record(array $manifest): void
    {
        clearstatcache();
        $deps = @file_get_contents($this->depsPath);
        @unlink($this->depsPath);
        $files = is_string($deps) ? json_decode($deps, true) : null;
        if (!is_array($files) || !array_is_list($files)) {
            $this->forget(); // an older compiler: no dependency list, no cache
            return;
        }
        $inputs = [];
        foreach ([...$files, $this->manifest] as $file) {
            if (!is_string($file)) {
                continue;
            }
            if (str_starts_with($file, 'phpvfscomposer://')) {
                $file = substr($file, strlen('phpvfscomposer://'));
            }
            $stat = self::stat($file);
            if ($stat === null) {
                $this->forget();
                return;
            }
            $inputs[$file] = $stat;
        }
        $stamp = ['key' => $this->key, 'started' => $this->started, 'inputs' => $inputs, 'tree' => $this->tree(), 'manifest' => $manifest];
        try {
            $json = json_encode($stamp, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->forget();
            return;
        }
        $temporary = $this->path . '.tmp-' . getmypid();
        if (@file_put_contents($temporary, $json) === false
            || !@rename($temporary, $this->path)) {
            @unlink($temporary);
        }
    }

    public function forget(): void
    {
        @unlink($this->path);
        @unlink($this->depsPath);
    }

    /** @param mixed $recorded */
    private function unchanged(string $file, mixed $recorded, int $started): bool
    {
        $stat = self::stat($file);

        return $stat !== null && $stat === $recorded
            && ($stat[1] < $started || $file === $this->manifest || str_starts_with($file, $this->output)
                || str_starts_with($file, $this->root . '/.pam-native/'));
    }

    /** @param array<string, array{0: int, 1: int}> $tree */
    private static function trusted(array $tree, int $started, string $generated): bool
    {
        foreach ($tree as $file => $stat) {
            if ($stat[1] >= $started && !str_starts_with((string) $file, $generated)) {
                return false;
            }
        }

        return true;
    }

    private function generated(): string
    {
        $source = $this->root . '/src/';

        return str_starts_with($this->output, $source) ? substr($this->output, strlen($source)) : "\0";
    }

    /**
     * Every file under `src/`, relative path => [size, mtime], in a stable order.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private function tree(): array
    {
        $tree = [];
        $pending = [''];
        $base = $this->root . '/src/';
        while ($pending !== []) {
            $relative = array_pop($pending);
            $entries = @scandir($base . $relative);
            if ($entries === false) {
                continue;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $relative . $entry;
                $stat = @lstat($base . $path);
                if ($stat === false) {
                    continue;
                }
                if (($stat['mode'] & 0170000) === 0040000) {
                    $pending[] = $path . '/';
                } else {
                    $tree[$path] = [$stat['size'], $stat['mtime']];
                }
            }
        }
        ksort($tree, SORT_STRING);

        return $tree;
    }

    /** @return array{0: int, 1: int}|null */
    private static function stat(string $file): ?array
    {
        $stat = @stat($file);

        return $stat === false ? null : [$stat['size'], $stat['mtime']];
    }

    private static function which(string $program): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_file($directory . '/' . $program) && is_executable($directory . '/' . $program)) {
                return $directory . '/' . $program;
            }
        }

        return null;
    }
}
