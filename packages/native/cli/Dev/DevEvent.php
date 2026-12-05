<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Dev;

use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\Writer;

/**
 * `dev_event.rs`: machine-readable development events on stderr
 * (`@pam-event <json>`) when `PAM_DEV_EVENTS` is `1`, `json` or `jsonl`.
 * Codes are the versioned integers of schema 1.
 */
final class DevEvent
{
    public const string PREFIX = '@pam-event ';

    public const int SESSION_STARTING = 1;
    public const int SESSION_READY = 2;
    public const int CHANGE_DETECTED = 3;
    public const int RELOAD_STARTED = 4;
    public const int RELOAD_SUCCEEDED = 5;
    public const int RELOAD_FAILED = 6;
    public const int RUNTIME_EXITED = 7;
    public const int SESSION_STOPPED = 8;

    public const int SURFACE_SERVER = 1;
    public const int SURFACE_ANDROID = 2;
    public const int SURFACE_IOS = 3;
    public const int SURFACE_DESKTOP = 4;

    private static int $sequence = 0;
    private static ?string $sessionId = null;

    /** @param list<array{0: string, 1: mixed}> $data object pairs (sorted like serde_json's map) */
    public static function emit(int $event, int $surface, string $projectRoot, array $data): void
    {
        if (!self::enabled()) {
            return;
        }
        self::$sequence++;
        fwrite(STDERR, self::PREFIX . Writer::compact(self::envelope($event, $surface, $projectRoot, $data, self::$sequence)) . "\n");
    }

    /** @param list<array{0: string, 1: mixed}> $data */
    public static function envelope(int $event, int $surface, string $projectRoot, array $data, int $sequence): JsonObject
    {
        self::$sessionId ??= getmypid() . '-' . self::unixMilliseconds();

        return JsonObject::sorted([
            ['schemaVersion', 1],
            ['eventCode', $event],
            ['surfaceCode', $surface],
            ['sessionId', self::$sessionId],
            ['sequence', $sequence],
            ['occurredAtUnixMs', self::unixMilliseconds()],
            ['projectRoot', $projectRoot],
            ['data', JsonObject::sorted($data)],
        ]);
    }

    private static function enabled(): bool
    {
        $value = getenv('PAM_DEV_EVENTS');

        return is_string($value) && preg_match('//u', $value) === 1
            && in_array(strtolower($value), ['1', 'json', 'jsonl'], true);
    }

    private static function unixMilliseconds(): int
    {
        return (int) floor(microtime(true) * 1000);
    }
}
