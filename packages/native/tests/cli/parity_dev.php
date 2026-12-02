<?php

declare(strict_types=1);

/*
 * Development sessions in the CLI parity harness (stage 4.6): `dev`,
 * `dev:serve` and `ios:dev` run in the background while a scripted device
 * client talks to the hot reload server, changes files between frames and
 * finally ends the session without a signal: it creates an unreadable
 * directory in the project, so the change detector fails and the CLI exits
 * with that error after its teardown (app stop and `adb reverse` removal
 * through the adb stub) and its build cleanup.
 *
 * The client waits for each effect it caused (a new version, an event on
 * stderr, a line on stdout) before the next step, so both CLIs see the same
 * frames in the same order; timings and session ids are masked, not waited
 * for. The client's view (status lines and bodies) is compared as one more
 * output.
 */

final class ParityDevClient
{
    private const float TIMEOUT = 60.0;

    public string $transcript = '';
    private ?int $exitStatus = null;
    /** @var list<string> */
    private array $locked = [];

    /** @param resource $process */
    public function __construct(public readonly int $port, public readonly string $work, private $process)
    {
    }

    /** The raw response to a raw request, recorded in the transcript. */
    public function raw(string $request, string $label): string
    {
        $socket = $this->connect();
        fwrite($socket, $request);
        $response = (string) stream_get_contents($socket);
        fclose($socket);
        $this->record($label, $response);

        return $response;
    }

    public function get(string $target): string
    {
        return self::body($this->raw("GET {$target} HTTP/1.1\r\nHost: device\r\n\r\n", 'GET ' . $target));
    }

    public function post(string $target, string $body = ''): string
    {
        return self::body($this->raw("POST {$target} HTTP/1.1\r\nHost: device\r\nContent-Length: " . strlen($body) . "\r\n\r\n{$body}", 'POST ' . $target));
    }

    /** The first full sync of a device: version, manifest, every object and the report. */
    public function fullSync(): string
    {
        $version = $this->get('/status');
        $manifest = $this->get('/manifest?version=' . $version);
        $digests = [];
        foreach (array_slice(explode("\n", trim($manifest)), 1) as $line) {
            $digests[] = substr($line, 0, 64);
        }
        $digests = array_values(array_unique($digests));
        $this->post('/objects', implode("\n", $digests) . "\n");
        $this->waitFor('stdout', ' sync: sent ', 1);
        $this->post('/reloaded?version=' . $version . '&outcome=1&ms=12&bytes=' . strlen($manifest) . '&files=' . count($digests));

        return $version;
    }

    /**
     * After a change: the long poll that reports the new version, the
     * server's change log, then the one-round-trip delta and the report.
     */
    public function followChange(string $known, int $succeeded, bool $events = true): string
    {
        $version = $this->get('/status?version=' . $known . '&wait=1');
        if ($events) {
            $this->waitFor('stderr', '"eventCode":5,', $succeeded);
        } else {
            $this->waitFor('stdout', ' change ' . substr($version, 0, 12) . ':', 1);
        }
        $sent = substr_count($this->output('stdout'), ' sync: sent ');
        $sync = $this->get('/status?version=' . $known . '&delta=1');
        if (str_starts_with($sync, 'PNS1 ') && str_contains($sync, "\n+ ")) {
            $this->waitFor('stdout', ' sync: sent ', $sent + 1);
        }
        $this->post('/reloaded?version=' . $version . '&outcome=1&ms=7&bytes=3&files=1');

        return $version;
    }

    public function write(string $path, string $contents): void
    {
        // Written outside the project and renamed in: one change, never a
        // half-written file.
        @mkdir(dirname($this->work . '/' . $path), 0755, true);
        file_put_contents($this->work . '/tmp/parity-write', $contents);
        rename($this->work . '/tmp/parity-write', $this->work . '/' . $path);
    }

    public function remove(string $path): void
    {
        unlink($this->work . '/' . $path);
    }

    /** Ends the session: the change detector cannot read this directory. */
    public function stop(string $directory = 'app/zz-stop'): void
    {
        mkdir($this->work . '/' . $directory, 0000);
        $this->locked[] = $this->work . '/' . $directory;
    }

    /** Waits until `$needle` occurs `$count` times in the CLI's stdout or stderr. */
    public function waitFor(string $stream, string $needle, int $count): void
    {
        $deadline = microtime(true) + self::TIMEOUT;
        while (substr_count($this->output($stream), $needle) < $count) {
            if (microtime(true) > $deadline || !$this->running()) {
                throw new RuntimeException("timed out waiting for {$count} x {$needle} on {$stream}");
            }
            usleep(20_000);
        }
    }

    public function output(string $stream): string
    {
        return (string) @file_get_contents($this->work . '/.' . $stream);
    }

    public function note(string $text): void
    {
        $this->transcript .= $text . "\n";
    }

    /** Waits for the CLI to exit (after the client stopped it); its status. */
    public function finish(): int
    {
        $status = parity_wait_process($this->process, 90.0, $this->exitStatus);
        if ($status === -2) {
            $this->note('session did not end');
        }
        foreach ($this->locked as $directory) {
            chmod($directory, 0755);
            rmdir($directory);
        }

        return $status;
    }

    private function running(): bool
    {
        if ($this->exitStatus !== null) {
            return false;
        }
        $status = proc_get_status($this->process);
        if (!$status['running']) {
            $this->exitStatus = $status['exitcode'];
            return false;
        }

        return true;
    }

    /** @return resource */
    private function connect()
    {
        $deadline = microtime(true) + self::TIMEOUT;
        while (true) {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $error, 2.0);
            if ($socket !== false) {
                stream_set_timeout($socket, 30);
                return $socket;
            }
            if (microtime(true) > $deadline || !$this->running()) {
                throw new RuntimeException('cannot connect to the hot reload server: ' . $error);
            }
            usleep(50_000);
        }
    }

    private function record(string $label, string $response): void
    {
        $split = strpos($response, "\r\n\r\n");
        $head = $split === false ? $response : substr($response, 0, $split);
        $body = $split === false ? '' : substr($response, $split + 4);
        $status = strtok($head, "\r\n") ?: '(no response)';
        if (preg_match('/^[\x20-\x7e\n]*$/D', $body) === 1) {
            $shown = $body;
        } else {
            // Binary object streams: the text part (PNS1 header and delta)
            // and a digest of the objects.
            $objects = strpos($body, 'PNO1');
            $text = $objects === false ? '' : substr($body, 0, $objects);
            $shown = $text . 'objects ' . strlen($body) . ' bytes sha256 ' . hash('sha256', $body);
        }
        $this->transcript .= "> {$label}\n< {$status}\n{$shown}\n";
    }

    private static function body(string $response): string
    {
        $split = strpos($response, "\r\n\r\n");

        return $split === false ? '' : substr($response, $split + 4);
    }
}

/**
 * Waits up to `$timeout` seconds for a process this harness started and
 * closes it; its exit status, or -2 after stopping it: SIGTERM to the exact
 * process ids of the wrapper and of the CLI binary it started, nothing else.
 *
 * @param resource $process
 */
function parity_wait_process($process, float $timeout, ?int $known = null): int
{
    $deadline = microtime(true) + $timeout;
    $status = $known;
    while ($status === null) {
        $state = proc_get_status($process);
        if (!$state['running']) {
            $status = $state['exitcode'];
            break;
        }
        if (microtime(true) > $deadline) {
            $pid = $state['pid'];
            foreach (preg_split('/\s+/', trim((string) @file_get_contents("/proc/{$pid}/task/{$pid}/children"))) ?: [] as $child) {
                // The CLI binary a wrapper started, not a teardown watcher:
                // that one runs the teardown (against the adb stub) once its
                // CLI is gone.
                if (ctype_digit($child) && trim((string) @file_get_contents("/proc/{$child}/comm")) !== 'sh') {
                    parity_kill_exact((int) $child);
                }
            }
            proc_terminate($process);
            usleep(500_000);
            $status = -2;
            break;
        }
        usleep(20_000);
    }
    proc_close($process);

    return $status;
}

/** SIGTERM to one exact process id (no group, no pattern). */
function parity_kill_exact(int $pid): void
{
    if ($pid > 1) {
        exec('kill -TERM ' . $pid . ' 2>/dev/null');
    }
}

/**
 * Runs one session command: the CLI in the background, the scripted client
 * in the foreground. @return array{status: int, transcript: string}
 */
function parity_run_session(array $command, array $env, array $arguments, string $work, string $package, string $cwd): array
{
    $port = (int) ($command['port'] ?? $env['PAM_NATIVE_ANDROID_DEV_PORT'] ?? 0);
    $occupied = null;
    if ($port > 0) {
        $probe = @stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $error);
        if ($probe === false) {
            fwrite(STDERR, "parity: port {$port} is busy ({$error}); refusing to run\n");
            exit(3);
        }
        if ($command['occupy'] ?? false) {
            $occupied = $probe;
        } else {
            fclose($probe);
        }
    }
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-n', $package . '/bin/pam-native', ...$arguments],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $work . '/.stdout', 'w'], 2 => ['file', $work . '/.stderr', 'w']],
        $pipes,
        $cwd,
        $env,
    );
    if (!is_resource($process)) {
        return ['status' => -1, 'transcript' => "cannot start\n"];
    }
    $client = new ParityDevClient($port, $work, $process);
    if (isset($command['session'])) {
        try {
            $command['session']($client);
        } catch (Throwable $error) {
            $client->note('client: ' . $error->getMessage());
        }
    }
    $status = $client->finish();
    if ($occupied !== null) {
        fclose($occupied);
    }

    return ['status' => $status, 'transcript' => $client->transcript];
}

/** Timings of development sessions (event clocks and ids: normalize_transient). */
function parity_normalize_dev(string $text): string
{
    return (string) preg_replace('/\b\d+ ms\b/', 'N ms', $text);
}

/**
 * The adb stub log without the keep-alive checks of a session that was idle
 * for 3 s (`adb reverse --list` with nothing to add), whose number depends
 * on timing; the listings that precede an add or a removal, and the
 * teardown's, stay.
 */
function parity_normalize_adb_log(string $log): string
{
    $lines = explode("\n", $log);
    $kept = [];
    foreach ($lines as $index => $line) {
        if (preg_match('/^adb -s \S+ reverse --list$/', $line) === 1) {
            $next = $lines[$index + 1] ?? '';
            $previous = $lines[$index - 1] ?? '';
            if (!str_contains($next, ' reverse --no-rebind ') && !str_contains($next, ' reverse --remove ')
                && !str_contains($previous, ' shell am force-stop ')) {
                continue;
            }
        }
        $kept[] = $line;
    }

    return implode("\n", $kept);
}
