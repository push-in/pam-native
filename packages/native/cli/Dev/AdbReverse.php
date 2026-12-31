<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Dev;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Process;

/**
 * Keeps this session's `adb reverse` alive while the device is silent: a USB
 * replug, an adb server restart or a Wi-Fi reconnect drops reverse
 * mappings, and the device client keeps retrying until the mapping is back.
 * Every call names the device (`-s`), a mapping is only ever added (never
 * rebound), and the teardown watcher armed with the first mapping stops the
 * app before removing it when `pam dev` ends.
 *
 * The watcher is a `sh` fed by a pipe from `pam dev`: an error exit,
 * Ctrl+C, SIGTERM, a crash or SIGKILL all close the pipe, and the watcher
 * then runs {@see AndroidDevAdb::TEARDOWN_SCRIPT}. It ignores the terminal's
 * signals (Ctrl+C reaches `pam dev`, not the watcher), so it outlives
 * `pam dev` to run the teardown.
 */
final class AdbReverse
{
    private const float CHECK_INTERVAL = 3.0;

    private float $lastCheck;
    private bool $unreachable = false;
    private bool $foreign = false;
    /** @var array{0: resource, 1: resource}|null the watcher process and its stdin */
    private ?array $watcher = null;
    private bool $armed = false;

    private bool $tokenDelivered = false;
    private ?string $tokenError = null;

    public function __construct(private ?string $serial, private readonly string $package, private readonly int $devicePort, private readonly int $hostPort, private readonly ?DevToken $token = null)
    {
        $this->lastCheck = microtime(true);
    }

    /** Adds the mapping (unless it is already there) and arms the teardown. */
    public function establish(): void
    {
        $this->serial ??= AndroidDevAdb::resolveSerial();
        AndroidDevAdb::ensureReverse($this->serial, $this->devicePort, $this->hostPort);
        if (!$this->armed) {
            $this->armed = true;
            $this->arm($this->serial);
        }
    }

    /**
     * Hands this session's token to the debug app (once per session; again
     * from {@see keepAlive} until it works, e.g. before the first install).
     */
    public function deliverToken(): void
    {
        if ($this->token === null || $this->tokenDelivered || $this->serial === null) {
            return;
        }
        $error = $this->token->deliverToAndroid($this->serial, $this->package);
        if ($error === null) {
            $this->tokenDelivered = true;
            if ($this->tokenError !== null) {
                echo "Android sync: session token delivered to the app\n";
            }
            $this->tokenError = null;
        } elseif ($error !== $this->tokenError) {
            echo 'Android sync: cannot hand the session token to ' . $this->package . ': ' . $error . "; retrying every 3 s\n";
            $this->tokenError = $error;
        }
    }

    public function keepAlive(float $idle): void
    {
        // A connected device long-polls at least every 20 s; a recent
        // request proves the mapping works.
        if ($idle < self::CHECK_INTERVAL || microtime(true) - $this->lastCheck < self::CHECK_INTERVAL) {
            return;
        }
        $this->lastCheck = microtime(true);
        try {
            $this->establish();
            $this->deliverToken();
            if ($this->unreachable || $this->foreign) {
                echo 'Android sync: adb reverse tcp:' . $this->devicePort . ' tcp:' . $this->hostPort . " is in place\n";
            }
            $this->unreachable = false;
            $this->foreign = false;
        } catch (Failure $error) {
            if (str_contains($error->getMessage(), 'another session')) {
                if (!$this->foreign) {
                    echo 'Android sync: ' . $error->getMessage() . "\n";
                    $this->foreign = true;
                }
            } elseif (!$this->unreachable) {
                echo "Android sync: device not reachable through adb; retrying every 3 s\n";
                $this->unreachable = true;
            }
        }
    }

    /**
     * Closing the pipe starts the teardown; waits up to 15 s for it so the
     * shell prompt comes back with the device already clean.
     */
    public function finish(): void
    {
        if ($this->watcher === null) {
            return;
        }
        [$process, $stdin] = $this->watcher;
        $this->watcher = null;
        fclose($stdin);
        $deadline = microtime(true) + 15.0;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                return;
            }
            usleep(50_000);
        }
    }

    private function arm(string $serial): void
    {
        $shell = Process::resolve('sh');
        $pipes = [];
        $process = $shell === null ? false : @proc_open(
            [$shell, '-c', "trap '' INT HUP QUIT TSTP\n" . AndroidDevAdb::TEARDOWN_SCRIPT, 'pam-dev-teardown', $serial, $this->package, (string) $this->devicePort, (string) $this->hostPort],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            echo 'Android sync: cannot start the session teardown watcher; on exit run `adb -s ' . $serial . ' shell am force-stop ' . $this->package
                . '` before `adb -s ' . $serial . ' reverse --remove tcp:' . $this->devicePort . "`\n";
            return;
        }
        $this->watcher = [$process, $pipes[0]];
    }
}
