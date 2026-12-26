<?php

declare(strict_types=1);

namespace Pam\Native\System;

use Closure;
use InvalidArgumentException;
use Pam\Native\ModuleResultStatus;
use Pam\Native\Modules\NativeModules;
use RuntimeException;

final class Timers
{
    /** Shortest interval every() accepts: one frame at 120 Hz. */
    public const MIN_INTERVAL_MS = 8;

    private const MAX_DELAY_MS = 86_400_000;

    private static int $nextTimer = 1;

    /** @var array<int, array{callback: Closure, interval: ?int, failure: ?Closure, deadline: float}> */
    private static array $timers = [];

    /** @var (Closure(): float)|null Milliseconds on a monotonic clock; null = hrtime. */
    private static ?Closure $clock = null;

    private function __construct()
    {
    }

    /** @param Closure(): void $callback */
    public static function after(
        int $milliseconds,
        Closure $callback,
        ?Closure $failure = null,
    ): int {
        if ($milliseconds < 0 || $milliseconds > self::MAX_DELAY_MS) {
            throw new InvalidArgumentException(
                'Timer delay must be between 0 and 86,400,000 milliseconds.',
            );
        }

        return NativeModules::call(
            'timers',
            'after',
            ['milliseconds' => $milliseconds],
            static function ($result) use ($callback, $failure): void {
                if ($result->status === ModuleResultStatus::Failure) {
                    if ($failure !== null) {
                        $failure($result->payload);

                        return;
                    }
                    throw new RuntimeException($result->payload);
                }
                $callback();
            },
        );
    }

    /**
     * Runs $callback once after $milliseconds unless the handle is cancelled.
     *
     * @param Closure(): void $callback
     */
    public static function timeout(int $milliseconds, Closure $callback, ?Closure $failure = null): TimerHandle
    {
        return self::start($milliseconds, $callback, null, $failure);
    }

    /**
     * Runs $callback every $milliseconds (minimum 8 ms, one frame at 120 Hz)
     * until cancelled.
     *
     * The ticks keep a fixed cadence: tick n is due $milliseconds × n after the
     * call, however long the host and the callbacks take, so the delay does
     * not add up. Ticks that were due while the worker was busy (or the app was
     * in the background) are skipped, not run in a burst.
     *
     * @param Closure(TimerHandle): void $callback
     */
    public static function every(int $milliseconds, Closure $callback, ?Closure $failure = null): TimerHandle
    {
        if ($milliseconds < self::MIN_INTERVAL_MS) {
            throw new InvalidArgumentException('Repeating timers need an interval of at least 8 milliseconds.');
        }

        return self::start($milliseconds, $callback, $milliseconds, $failure);
    }

    public static function cancel(TimerHandle|int $timer): void
    {
        $id = $timer instanceof TimerHandle ? $timer->id : $timer;
        if (!isset(self::$timers[$id])) {
            return;
        }
        unset(self::$timers[$id]);
        NativeModules::call('timers', 'cancel', ['timer' => $id], static fn (): null => null);
    }

    public static function active(int $timer): bool
    {
        return isset(self::$timers[$timer]);
    }

    /**
     * @internal Tests drive the cadence of repeating timers with their own
     *     clock (milliseconds); null restores hrtime.
     *
     * @param (Closure(): float)|null $clock
     */
    public static function useClock(?Closure $clock): void
    {
        self::$clock = $clock;
    }

    private static function start(int $milliseconds, Closure $callback, ?int $interval, ?Closure $failure): TimerHandle
    {
        if ($milliseconds < 0 || $milliseconds > self::MAX_DELAY_MS) {
            throw new InvalidArgumentException(
                'Timer delay must be between 0 and 86,400,000 milliseconds.',
            );
        }
        $id = self::$nextTimer++;
        self::$timers[$id] = [
            'callback' => $callback,
            'interval' => $interval,
            'failure' => $failure,
            'deadline' => self::now() + $milliseconds,
        ];
        self::arm($id, $milliseconds);

        return new TimerHandle($id);
    }

    private static function arm(int $id, int $milliseconds): void
    {
        NativeModules::call(
            'timers',
            'after',
            ['milliseconds' => $milliseconds, 'timer' => $id],
            static function ($result) use ($id): void {
                $timer = self::$timers[$id] ?? null;
                if ($timer === null) {
                    return;
                }
                if ($result->status === ModuleResultStatus::Failure) {
                    unset(self::$timers[$id]);
                    if ($timer['failure'] !== null) {
                        ($timer['failure'])($result->payload);

                        return;
                    }
                    throw new RuntimeException($result->payload);
                }
                if ($timer['interval'] === null) {
                    unset(self::$timers[$id]);
                    ($timer['callback'])();

                    return;
                }
                self::arm($id, self::nextDelay($id, $timer['deadline'], $timer['interval']));
                ($timer['callback'])(new TimerHandle($id));
            },
        );
    }

    /**
     * Moves a repeating timer to its next due time and returns how long the
     * host waits for it: the next multiple of the interval after the previous
     * due time that is not in the past yet.
     */
    private static function nextDelay(int $id, float $deadline, int $interval): int
    {
        $now = self::now();
        $next = $deadline + $interval;
        if ($next < $now) {
            $next += ceil(($now - $next) / $interval) * $interval;
        }
        self::$timers[$id]['deadline'] = $next;

        return max(0, min($interval, (int) round($next - $now)));
    }

    private static function now(): float
    {
        return self::$clock !== null ? (self::$clock)() : hrtime(true) / 1_000_000;
    }
}
