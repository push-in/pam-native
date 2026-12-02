<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Support;

/**
 * Child processes started like Rust's `std::process::Command`: the program
 * is looked up on PATH first so a missing tool fails with the same io error
 * (`No such file or directory (os error 2)`) instead of a shell message.
 */
final class Process
{
    /** The executable `$program` resolves to, or the io error text. */
    public static function resolve(string $program, ?string &$error = null): ?string
    {
        if (str_contains($program, '/')) {
            if (is_file($program) && is_executable($program)) {
                return $program;
            }
            $error = is_file($program) ? Fs::osError(13) : Fs::errorText($program);
            return null;
        }
        $path = getenv('PATH');
        $directories = explode(':', is_string($path) ? $path : '/bin:/usr/bin');
        $denied = false;
        foreach ($directories as $directory) {
            $candidate = ($directory === '' ? '.' : rtrim($directory, '/')) . '/' . $program;
            if (is_file($candidate)) {
                if (is_executable($candidate)) {
                    return $candidate;
                }
                $denied = true;
            }
        }
        $error = Fs::osError($denied ? 13 : 2);

        return null;
    }

    /**
     * `Command::output()`: captured stdout and stderr, stdin closed.
     *
     * @param list<string> $arguments
     * @param array<string, string|null>|null $environment changes (null removes)
     * @return array{status: int, stdout: string, stderr: string}|string the result or the io error text
     */
    public static function output(string $program, array $arguments, ?string $directory = null, ?array $environment = null): array|string
    {
        $executable = self::resolve($program, $error);
        if ($executable === null) {
            return (string) $error;
        }
        $pipes = [];
        $process = proc_open(
            [$executable, ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $directory,
            self::environment($environment),
        );
        if (!is_resource($process)) {
            return Fs::osError(2);
        }
        $stdout = '';
        $stderr = '';
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        while (!feof($pipes[1]) || !feof($pipes[2])) {
            $read = array_values(array_filter([$pipes[1], $pipes[2]], static fn ($pipe): bool => !feof($pipe)));
            $write = null;
            $except = null;
            if ($read === [] || stream_select($read, $write, $except, 5) === false) {
                break;
            }
            foreach ($read as $pipe) {
                $chunk = (string) fread($pipe, 65536);
                if ($pipe === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }
        }
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['status' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /**
     * `Command::status()`: inherited stdio, or `/dev/null` for stdout and
     * stderr when `$quiet`.
     *
     * @param list<string> $arguments
     * @param array<string, string|null>|null $environment
     * @return int|string the exit status or the io error text
     */
    public static function status(string $program, array $arguments, bool $quiet = false, ?string $directory = null, ?array $environment = null): int|string
    {
        $executable = self::resolve($program, $error);
        if ($executable === null) {
            return (string) $error;
        }
        // Inherited descriptors are left to the child as they are: passing the
        // STDOUT/STDERR streams would make proc_open seek the shared file
        // offset back to PHP's own stream position, so output written by an
        // earlier child into a redirected file would be overwritten.
        $descriptors = $quiet ? [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']] : [];
        $pipes = [];
        $process = proc_open([$executable, ...$arguments], $descriptors, $pipes, $directory, self::environment($environment));
        if (!is_resource($process)) {
            return Fs::osError(2);
        }

        return proc_close($process);
    }

    /** @param array<string, string|null>|null $changes */
    private static function environment(?array $changes): ?array
    {
        if ($changes === null) {
            return null;
        }
        $environment = getenv();
        foreach ($changes as $name => $value) {
            if ($value === null) {
                unset($environment[$name]);
            } else {
                $environment[$name] = $value;
            }
        }

        return $environment;
    }
}
