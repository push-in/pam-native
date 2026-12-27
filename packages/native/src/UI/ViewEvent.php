<?php

declare(strict_types=1);

namespace Pam\Native\UI;

use InvalidArgumentException;
use Pam\Native\Internal\Wire;

use function array_key_exists;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;

/**
 * The payload a native view sent with `emit` (Kotlin `WireMap.encode`, Swift
 * `WireMap.encode`): a map of string, integer, float and boolean values.
 *
 * The typed readers return the default when the key is missing or holds
 * another type, so a native side that adds or changes a field never makes
 * the PHP handler fail. `float()` also accepts an integer.
 */
final readonly class ViewEvent
{
    /** @param array<string, string|int|float|bool> $values */
    private function __construct(private array $values)
    {
    }

    /**
     * @throws InvalidArgumentException when the payload is not a wire map
     *                                  (truncated, trailing bytes, unknown tag,
     *                                  invalid UTF-8, over one megabyte)
     */
    public static function fromPayload(string $payload): self
    {
        return new self($payload === '' ? [] : Wire::decodeMap($payload));
    }

    /**
     * An event with these values, as if a native view had emitted them: for
     * a plugin's own tests and for code that relays an event.
     *
     * @param array<string, string|int|float|bool> $values
     */
    public static function fromValues(array $values): self
    {
        return new self($values);
    }

    /** @return array<string, string|int|float|bool> */
    public function values(): array
    {
        return $this->values;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->values);
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->values[$key] ?? null;

        return is_string($value) ? $value : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->values[$key] ?? null;

        return is_int($value) ? $value : $default;
    }

    public function float(string $key, float $default = 0.0): float
    {
        $value = $this->values[$key] ?? null;

        return is_float($value) || is_int($value) ? (float) $value : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->values[$key] ?? null;

        return is_bool($value) ? $value : $default;
    }
}
