<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/** Probes of external tools (`command_exists`, `tool_version`, `check`). */
final class Tools
{
    /** `<command> --version` exits successfully. */
    public static function commandExists(string $command): bool
    {
        return Process::status($command, ['--version'], true) === 0;
    }

    /** `<command> --quiet-probe` with a custom argument list. */
    public static function succeeds(string $command, array $arguments): bool
    {
        return Process::status($command, $arguments, true) === 0;
    }

    /** Trimmed stdout, else trimmed stderr, else the io error text. */
    public static function version(string $command, array $arguments): string
    {
        $output = Process::output($command, $arguments);
        if (is_string($output)) {
            return $output;
        }
        $stdout = Rust::lossy($output['stdout']);
        $stderr = Rust::lossy($output['stderr']);

        return self::trim($stdout) === '' ? self::trim($stderr) : self::trim($stdout);
    }

    /** Rust `str::trim` (Unicode White_Space). */
    public static function trim(string $text): string
    {
        $space = '[\x{9}-\x{d}\x{20}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]';

        return (string) preg_replace('/^' . $space . '+|' . $space . '+$/Du', '', $text);
    }

    /** `[ok] label  detail` (first line of the detail). */
    public static function check(string $label, bool $okay, string $detail): void
    {
        $lines = preg_split('/\r?\n/', $detail);
        $first = $detail === '' ? '' : (string) ($lines[0] ?? '');
        echo '[' . ($okay ? 'ok' : 'missing') . '] ' . Rust::padRight($label, 28) . ' ' . $first . "\n";
    }

    /**
     * `[auto] label  detail`: not there yet, but the build installs it, so it
     * does not block (the PHP runtime that `pam mobile build` downloads).
     */
    public static function auto(string $label, string $detail): void
    {
        echo '[auto] ' . Rust::padRight($label, 28) . ' ' . $detail . "\n";
    }

    /**
     * The `java` the Android build runs, found the way Gradle finds it:
     * `$JAVA_HOME/bin/java` when JAVA_HOME names a JDK, else `java` on the
     * PATH. `invalid` is a JAVA_HOME that is set but has no executable
     * `bin/java` (Gradle refuses it; the PATH is tried for the report).
     *
     * @return array{command: string, source: 'JAVA_HOME'|'PATH', invalid: ?string}
     */
    public static function java(): array
    {
        $home = getenv('JAVA_HOME');
        if (!is_string($home) || $home === '') {
            return ['command' => 'java', 'source' => 'PATH', 'invalid' => null];
        }
        $java = rtrim($home, '/') . '/bin/java';
        if (is_file($java) && is_executable($java)) {
            return ['command' => $java, 'source' => 'JAVA_HOME', 'invalid' => null];
        }

        return ['command' => 'java', 'source' => 'PATH', 'invalid' => $home];
    }

    /** `[warn] label  detail`: does not block, but the build may not agree. */
    public static function warn(string $label, string $detail): void
    {
        echo '[warn] ' . Rust::padRight($label, 28) . ' ' . $detail . "\n";
    }

    /** `java -version` output to its major version. */
    public static function javaMajorVersion(string $output): ?int
    {
        $marker = strpos($output, 'version "');
        if ($marker === false) {
            return null;
        }
        $rest = substr($output, $marker + strlen('version "'));
        $version = explode('"', $rest)[0];
        $parts = explode('.', $version);
        $first = \Pam\Native\Cli\Project\Validate::u32($parts[0]);
        if ($first === null) {
            return null;
        }
        if ($first === 1) {
            return isset($parts[1]) ? \Pam\Native\Cli\Project\Validate::u32($parts[1]) : null;
        }

        return $first;
    }
}
