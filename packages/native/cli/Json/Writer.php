<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Json;

use Pam\Native\Cli\Support\Rust;

/**
 * serde_json's serializer: compact or pretty (two-space indent), strings
 * escaped like serde_json and floats formatted like Rust. Lists are JSON
 * arrays; {@see JsonObject} and string-keyed PHP arrays are objects.
 */
final class Writer
{
    public static function pretty(mixed $value): string
    {
        return self::write($value, '');
    }

    public static function compact(mixed $value): string
    {
        return self::write($value, null);
    }

    private static function write(mixed $value, ?string $indent): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if ($value instanceof U64) {
            return $value->digits;
        }
        if (is_float($value)) {
            return is_finite($value) ? Rust::f64($value) : 'null';
        }
        if (is_string($value)) {
            return self::string($value);
        }
        if ($value instanceof JsonObject || (is_array($value) && $value !== [] && !array_is_list($value))) {
            $pairs = $value instanceof JsonObject ? $value->pairs : array_map(
                static fn (string|int $key, mixed $item): array => [(string) $key, $item],
                array_keys($value),
                array_values($value),
            );
            if ($pairs === []) {
                return '{}';
            }
            $inner = $indent === null ? null : $indent . '  ';
            $parts = [];
            foreach ($pairs as [$key, $item]) {
                $parts[] = ($inner ?? '') . self::string($key) . ($indent === null ? ':' : ': ') . self::write($item, $inner);
            }

            return $indent === null
                ? '{' . implode(',', $parts) . '}'
                : "{\n" . implode(",\n", $parts) . "\n" . $indent . '}';
        }
        if (is_array($value)) {
            if ($value === []) {
                return '[]';
            }
            $inner = $indent === null ? null : $indent . '  ';
            $parts = [];
            foreach ($value as $item) {
                $parts[] = ($inner ?? '') . self::write($item, $inner);
            }

            return $indent === null
                ? '[' . implode(',', $parts) . ']'
                : "[\n" . implode(",\n", $parts) . "\n" . $indent . ']';
        }
        throw new \InvalidArgumentException('value cannot be encoded as JSON');
    }

    public static function string(string $value): string
    {
        $escaped = preg_replace_callback('/[\x00-\x1f"\\\\]/', static function (array $match): string {
            return match ($match[0]) {
                '"' => '\\"',
                '\\' => '\\\\',
                "\x08" => '\\b',
                "\x0c" => '\\f',
                "\n" => '\\n',
                "\r" => '\\r',
                "\t" => '\\t',
                default => sprintf('\\u%04x', ord($match[0])),
            };
        }, $value);

        return '"' . $escaped . '"';
    }
}
