<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Dev;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Process;

/**
 * The secret of one hot reload session. The device never sends it: each
 * request carries `X-Pam-Dev-Auth: <nonce>.<HMAC-SHA256(token, "client:" . nonce . "\n" . METHOD . " " . request-target)>`
 * and each answer `X-Pam-Dev-Proof: <HMAC-SHA256(token, "server:" . nonce)>`,
 * so a process that takes the port while `pam dev` is not running learns
 * nothing it could answer with, a captured header is good for no other
 * route or query, and a web page (DNS rebinding) cannot sign.
 *
 * The CLI hands the token to the debug app outside HTTP: through
 * `adb shell run-as` into the app's files (Android) or into the simulator
 * app's data container (iOS). `PAM_NATIVE_DEV_TOKEN` (64 hex digits) fixes it
 * for setups that deliver it themselves (`PAM_NATIVE_DEV_NO_ADB=1`).
 */
final class DevToken
{
    public const string AUTH_HEADER = 'x-pam-dev-auth';
    public const string PROOF_HEADER = 'X-Pam-Dev-Proof';
    /** Relative to the Android app's data directory (Context.filesDir). */
    public const string ANDROID_FILE = 'files/pam-dev/token';
    /** Relative to the iOS app's data container. */
    public const string APPLE_FILE = 'Library/Application Support/pam-dev/token';
    private const int SEEN_NONCES = 4096;

    /** @var array<string, true> nonces already accepted, oldest first */
    private array $seen = [];

    private function __construct(public readonly string $hex)
    {
    }

    /** `PAM_NATIVE_DEV_TOKEN` when set, otherwise 32 random bytes. */
    public static function forSession(): self
    {
        $fixed = getenv('PAM_NATIVE_DEV_TOKEN');
        if (is_string($fixed) && $fixed !== '') {
            if (preg_match('/^[0-9a-f]{64}$/', $fixed) !== 1) {
                throw new Failure('PAM_NATIVE_DEV_TOKEN must be 64 lowercase hex digits');
            }

            return new self($fixed);
        }

        return new self(bin2hex(random_bytes(32)));
    }

    public static function fromHex(string $hex): self
    {
        if (preg_match('/^[0-9a-f]{64}$/', $hex) !== 1) {
            throw new Failure('a dev token is 64 lowercase hex digits');
        }

        return new self($hex);
    }

    /**
     * The header value a device sends for `$nonce` on `$method $target`
     * (the request line's method and request-target, query included).
     */
    public function authFor(string $nonce, string $method, string $target): string
    {
        return $nonce . '.' . $this->clientMac($nonce, $method, $target);
    }

    public function proofFor(string $nonce): string
    {
        return hash_hmac('sha256', 'server:' . $nonce, $this->key());
    }

    /**
     * The nonce of a valid, never seen `X-Pam-Dev-Auth` value for
     * `$method $target`, or null.
     */
    public function accept(?string $header, string $method, string $target): ?string
    {
        if ($header === null || preg_match('/^([0-9a-f]{32})\.([0-9a-f]{64})$/', $header, $match) !== 1) {
            return null;
        }
        if (!hash_equals($this->clientMac($match[1], $method, $target), $match[2]) || isset($this->seen[$match[1]])) {
            return null;
        }
        $this->seen[$match[1]] = true;
        if (count($this->seen) > self::SEEN_NONCES) {
            unset($this->seen[array_key_first($this->seen)]);
        }

        return $match[1];
    }

    /**
     * Writes the token into the debug app's files with `adb shell run-as`
     * (only debuggable apps allow it), on stdin so it never appears in a
     * command line. Returns null on success, otherwise why it failed.
     */
    public function deliverToAndroid(string $serial, string $package): ?string
    {
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*(\.[A-Za-z][A-Za-z0-9_]*)+$/', $package) !== 1) {
            return 'invalid application id ' . $package;
        }
        $adb = Process::resolve('adb', $error);
        if ($adb === null) {
            return 'cannot start adb: ' . $error;
        }
        $directory = dirname(self::ANDROID_FILE);
        $script = 'umask 077 && mkdir -p ' . $directory . ' && chmod 700 ' . $directory . ' && cat > ' . self::ANDROID_FILE
            . '.tmp && mv -f ' . self::ANDROID_FILE . '.tmp ' . self::ANDROID_FILE;
        $pipes = [];
        $process = proc_open([$adb, '-s', $serial, 'shell', 'run-as ' . $package . " sh -c '" . $script . "'"],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return 'cannot start adb';
        }
        fwrite($pipes[0], $this->hex);
        fclose($pipes[0]);
        $output = trim(stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        return $status === 0 && $output === '' ? null : 'adb run-as ' . $package . ' failed (' . ($output !== '' ? $output : 'status ' . $status) . ')';
    }

    /**
     * Writes the token into the simulator app's data container, which is a
     * directory of this Mac. Returns null on success, otherwise why it failed.
     */
    public function deliverToSimulator(string $simulator, string $applicationId): ?string
    {
        $output = Process::output('xcrun', ['simctl', 'get_app_container', $simulator, $applicationId, 'data']);
        if (is_string($output) || $output['status'] !== 0) {
            return 'xcrun simctl get_app_container failed' . (is_string($output) ? ': ' . $output : ' (' . trim($output['stderr']) . ')');
        }

        return $this->writeFile(trim($output['stdout']) . '/' . self::APPLE_FILE);
    }

    /** A 0600 file in a 0700 directory, replaced atomically. Null on success. */
    public function writeFile(string $path): ?string
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true)) {
            return 'cannot create ' . $directory;
        }
        @chmod($directory, 0700);
        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $handle = @fopen($temporary, 'x');
        if ($handle === false) {
            return 'cannot write ' . $temporary;
        }
        chmod($temporary, 0600);
        $written = fwrite($handle, $this->hex) === strlen($this->hex);
        fclose($handle);
        if (!$written || !@rename($temporary, $path)) {
            @unlink($temporary);
            return 'cannot write ' . $path;
        }

        return null;
    }

    private function clientMac(string $nonce, string $method, string $target): string
    {
        return hash_hmac('sha256', 'client:' . $nonce . "\n" . $method . ' ' . $target, $this->key());
    }

    private function key(): string
    {
        return (string) hex2bin($this->hex);
    }
}
