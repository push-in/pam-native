<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Json;

use Closure;

/**
 * Descriptions of the Rust types the CLI decodes with serde, so decoding
 * accepts, defaults and rejects exactly what the derived implementations do.
 *
 * A struct field is `[jsonName, phpKey, type, default]`; the default is
 * {@see self::REQUIRED} (a missing field is an error, or null for options),
 * {@see self::EMPTY} (the nested struct decoded from no fields) or a value.
 */
final class Type
{
    public const string REQUIRED = "\0required";
    public const string EMPTY = "\0empty";

    public static function unsigned(int $bits): array
    {
        return ['unsigned', $bits];
    }

    public static function bool(): array
    {
        return ['bool'];
    }

    public static function string(): array
    {
        return ['string', 'a string'];
    }

    public static function path(): array
    {
        return ['string', 'path string'];
    }

    public static function option(array $inner): array
    {
        return ['option', $inner];
    }

    public static function vec(array $inner): array
    {
        return ['vec', $inner];
    }

    /** `BTreeMap<String, T>`: decoded as a list of `[key, value]` sorted by key. */
    public static function map(array $inner): array
    {
        return ['map', $inner];
    }

    /** @param list<array{0: string, 1: string, 2: array, 3: mixed}> $fields */
    public static function struct(string $name, array $fields, bool $denyUnknown = true): array
    {
        return ['struct', $name, $fields, $denyUnknown];
    }

    /** Unit variants: JSON name => PHP value. */
    public static function enum(string $name, array $variants): array
    {
        return ['enum', $name, $variants];
    }

    /** `serde_json::Value`. */
    public static function value(): array
    {
        return ['value'];
    }

    /**
     * `#[serde(untagged)]`: the first variant type that decodes wins, then
     * `$map(variantIndex, value)` builds the result.
     *
     * @param list<array> $variants
     */
    public static function untagged(string $name, array $variants, Closure $map): array
    {
        return ['untagged', $name, $variants, $map];
    }

    /** Decodes `$inner`, then `$map(value)` may convert it or throw a custom {@see JsonError}. */
    public static function then(array $inner, Closure $map): array
    {
        return ['then', $inner, $map];
    }

    public static function expected(array $type): string
    {
        return match ($type[0]) {
            'unsigned' => 'u' . $type[1],
            'bool' => 'a boolean',
            'string' => $type[1],
            'option' => 'option',
            'vec' => 'a sequence',
            'map' => 'a map',
            'struct' => 'struct ' . $type[1],
            'enum' => 'enum ' . $type[1],
            'value' => 'any valid JSON value',
            'untagged' => 'any value',
            'then' => self::expected($type[1]),
        };
    }

    /** serde's `OneOf`: `a`, `a` or `b`, one of `a`, `b`, `c`. */
    public static function oneOf(array $names): string
    {
        $quoted = array_map(static fn (string $name): string => '`' . $name . '`', $names);

        return match (count($quoted)) {
            1 => $quoted[0],
            2 => $quoted[0] . ' or ' . $quoted[1],
            default => 'one of ' . implode(', ', $quoted),
        };
    }

    public static function unknownField(string $field, array $fields): JsonError
    {
        $names = array_map(static fn (array $field): string => $field[0], $fields);

        return new JsonError($names === []
            ? 'unknown field `' . $field . '`, there are no fields'
            : 'unknown field `' . $field . '`, expected ' . self::oneOf($names));
    }

    public static function unknownVariant(string $variant, array $variants): JsonError
    {
        $names = array_map('strval', array_keys($variants));

        return new JsonError($names === []
            ? 'unknown variant `' . $variant . '`, there are no variants'
            : 'unknown variant `' . $variant . '`, expected ' . self::oneOf($names));
    }

    /**
     * The value of a missing field, or the serde error for it.
     *
     * @param array{0: string, 1: string, 2: array, 3: mixed} $field
     */
    public static function missing(array $field): mixed
    {
        [$name, , $type, $default] = $field;
        if ($default === self::EMPTY) {
            return self::defaults($type);
        }
        if ($default !== self::REQUIRED) {
            return $default;
        }
        if ($type[0] === 'option') {
            return null;
        }
        throw new JsonError('missing field `' . $name . '`');
    }

    /** A struct decoded from an object with no fields. */
    public static function defaults(array $struct): array
    {
        $values = [];
        foreach ($struct[2] as $field) {
            $values[$field[1]] = self::missing($field);
        }

        return $values;
    }

    /** Rust's `Unexpected` text for a decoded JSON value. */
    public static function unexpected(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'boolean `' . ($value ? 'true' : 'false') . '`',
            is_int($value) => 'integer `' . $value . '`',
            $value instanceof U64 => 'integer `' . $value->digits . '`',
            is_float($value) => 'floating point `' . \Pam\Native\Cli\Support\Rust::f64($value) . '`',
            is_string($value) => 'string ' . \Pam\Native\Cli\Support\Rust::debug($value),
            is_array($value) => 'sequence',
            default => 'map',
        };
    }
}
