<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Dev;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/**
 * The adb side of an Android `pam dev` session (`android_dev_adb.rs`,
 * `android_dev_port.rs`): one device (`-s <serial>` on every call), one
 * `adb reverse` mapping that belongs to this session, and a teardown that
 * never leaves the device client talking to a removed mapping.
 *
 * adb 37 aborts the whole adb server ("handle_packet disallowed connect to
 * tcp:<port>") when a device opens a reverse connection the server no
 * longer allows, which takes every device off adb. So a session never
 * rebinds a mapping (`--no-rebind`), never takes over a device port another
 * session maps elsewhere, and on exit stops the app first, waits for adbd to
 * drain and only then removes its own mapping, while the listing still
 * shows exactly that mapping. Nothing here runs `--remove-all`,
 * `disconnect`, `kill-server` or anything else that touches other sessions
 * or devices.
 */
final class AndroidDevAdb
{
    public const string OURS = 'ours';
    public const string ABSENT = 'absent';

    /**
     * The teardown, as a POSIX shell script run by the watcher. Arguments:
     * serial, package, device port, host port. Order matters: stop the app
     * (its dev client is what reconnects), let adbd drain, then remove only
     * this mapping.
     */
    public const string TEARDOWN_SCRIPT = <<<'SH'
        cat >/dev/null
        serial=$1 package=$2 remote=tcp:$3 local=tcp:$4
        adb -s "$serial" shell am force-stop "$package" >/dev/null 2>&1
        sleep 1
        if adb -s "$serial" reverse --list 2>/dev/null | awk -v r="$remote" -v l="$local" '$2 == r && $3 == l { found = 1 } END { exit !found }'; then
          adb -s "$serial" reverse --remove "$remote" >/dev/null 2>&1
        fi

        SH;

    /**
     * The device-side `pam dev` port of an Android package: 39100-39899 from
     * an FNV-1a hash of the package name (HotReloadClient computes the same),
     * so two apps on one phone never reach each other's server. The range
     * lies inside the Linux ephemeral range, so the same number on the host
     * may be held by any outgoing connection; the host side therefore falls
     * back to a port the OS picks (see `Dev`).
     */
    public static function devicePort(string $package): int
    {
        $hash = 0x811c9dc5;
        for ($index = 0; $index < strlen($package); $index++) {
            $hash ^= ord($package[$index]);
            $hash = ($hash * 0x01000193) & 0xffffffff;
        }

        return 39_100 + $hash % 800;
    }

    /**
     * The host port `PAM_NATIVE_ANDROID_DEV_PORT` asks for, or null when it is
     * not set (the session then listens on the device port, or on a port the
     * OS picks when that one is taken; `adb reverse` maps either).
     */
    public static function configuredHostPort(): ?int
    {
        $value = getenv('PAM_NATIVE_ANDROID_DEV_PORT');
        if (!is_string($value)) {
            return null;
        }
        if (preg_match('//u', $value) !== 1) {
            throw new Failure('PAM_NATIVE_ANDROID_DEV_PORT must be valid UTF-8');
        }
        $port = self::parsePort($value);
        if ($port === null) {
            throw new Failure('PAM_NATIVE_ANDROID_DEV_PORT must be an integer from 1024 through 65535');
        }

        return $port;
    }

    /** Rust `u16::from_str` limited to 1024 and up. */
    public static function parsePort(string $value): ?int
    {
        $digits = DevServer::parseUnsigned($value);
        if ($digits === null || strlen($digits) > 5 || (int) $digits > 65535 || (int) $digits < 1024) {
            return null;
        }

        return (int) $digits;
    }

    /**
     * The serial of the device this session uses: `ANDROID_SERIAL`, or the
     * only device `adb devices` lists. Several devices without
     * `ANDROID_SERIAL` is an error, so no adb call ever picks a device by
     * chance.
     */
    public static function resolveSerial(): string
    {
        $serial = getenv('ANDROID_SERIAL');
        if (is_string($serial) && preg_match('//u', $serial) === 1) {
            $serial = self::trimUnicode($serial);
            if ($serial !== '') {
                return $serial;
            }
        }
        $output = Process::output('adb', ['devices']);
        if (is_string($output)) {
            throw new Failure('cannot start adb: ' . $output);
        }
        $devices = self::parseDevices(Rust::lossy($output['stdout']));
        if (count($devices) === 1) {
            return $devices[0];
        }
        if ($devices === []) {
            throw new Failure('no Android device is connected (adb devices lists none)');
        }

        throw new Failure(count($devices) . ' Android devices are connected (' . implode(', ', $devices)
            . '); set ANDROID_SERIAL to the one `pam dev` should use');
    }

    /** Serials in the `device` state from `adb devices` output. @return list<string> */
    public static function parseDevices(string $listing): array
    {
        $serials = [];
        foreach (self::lines($listing) as $line) {
            $fields = self::fields($line);
            if (isset($fields[0]) && ($fields[1] ?? null) === 'device') {
                $serials[] = $fields[0];
            }
        }

        return $serials;
    }

    /**
     * Classifies `adb -s <serial> reverse --list` output: {@see OURS},
     * {@see ABSENT} or the other host target (`tcp:<port>`) that a different
     * session maps the device port to.
     */
    public static function reverseState(string $listing, int $devicePort, int $hostPort): string
    {
        foreach (self::lines($listing) as $line) {
            $fields = self::fields($line);
            if (count($fields) === 3 && $fields[1] === 'tcp:' . $devicePort) {
                return $fields[2] === 'tcp:' . $hostPort ? self::OURS : $fields[2];
            }
        }

        return self::ABSENT;
    }

    /** Arguments that add this session's mapping without replacing any other. @return list<string> */
    public static function reverseAddArgs(string $serial, int $devicePort, int $hostPort): array
    {
        return ['-s', $serial, 'reverse', '--no-rebind', 'tcp:' . $devicePort, 'tcp:' . $hostPort];
    }

    /**
     * Maps `tcp:<device>` to `tcp:<host>` on `$serial` unless it already is.
     * A device port another session maps elsewhere is refused, never taken
     * over.
     */
    public static function ensureReverse(string $serial, int $devicePort, int $hostPort): void
    {
        $listing = Process::output('adb', ['-s', $serial, 'reverse', '--list']);
        if (is_array($listing) && $listing['status'] === 0) {
            $state = self::reverseState(Rust::lossy($listing['stdout']), $devicePort, $hostPort);
            if ($state === self::OURS) {
                return;
            }
            if ($state !== self::ABSENT) {
                throw new Failure('device port tcp:' . $devicePort . ' on ' . $serial . ' is already reversed to ' . $state
                    . ' by another session; stop that session first (pam dev never takes over another session\'s mapping)');
            }
        }
        $status = Process::status('adb', self::reverseAddArgs($serial, $devicePort, $hostPort), false, null, null, true);
        if (is_string($status)) {
            throw new Failure('cannot start adb: ' . $status);
        }
        if ($status !== 0) {
            throw new Failure('adb -s ' . $serial . ' reverse tcp:' . $devicePort . ' tcp:' . $hostPort . ' exited with status ' . Rust::exitStatus($status));
        }
    }

    /** `split_whitespace` on ASCII-only adb output. @return list<string> */
    private static function fields(string $line): array
    {
        return preg_split('/[\x{9}-\x{d}\x{20}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]+/u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        if ($text === '') {
            return [];
        }
        $lines = explode("\n", $text);
        if (end($lines) === '') {
            array_pop($lines);
        }

        return array_map(static fn (string $line): string => str_ends_with($line, "\r") ? substr($line, 0, -1) : $line, $lines);
    }

    private static function trimUnicode(string $text): string
    {
        return (string) preg_replace('/^[\x{9}-\x{d}\x{20}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]+|[\x{9}-\x{d}\x{20}\x{85}\x{a0}\x{1680}\x{2000}-\x{200a}\x{2028}\x{2029}\x{202f}\x{205f}\x{3000}]+$/Du', '', $text);
    }
}
