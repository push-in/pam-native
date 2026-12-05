<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Json;

/**
 * Decodes an already parsed JSON value through a {@see Type}, like
 * `serde_json::from_value` and serde's buffered content for untagged enums.
 * Errors carry no position.
 */
final class ValueDeserializer
{
    public static function deserialize(array $type, mixed $value): mixed
    {
        switch ($type[0]) {
            case 'unsigned':
                return self::unsigned($value, $type[1]);
            case 'bool':
                if (is_bool($value)) {
                    return $value;
                }
                throw self::invalidType($value, 'a boolean');
            case 'string':
                if (is_string($value)) {
                    return $value;
                }
                throw self::invalidType($value, $type[1]);
            case 'option':
                return $value === null ? null : self::deserialize($type[1], $value);
            case 'vec':
                if (!is_array($value)) {
                    throw self::invalidType($value, 'a sequence');
                }
                return array_map(static fn (mixed $item): mixed => self::deserialize($type[1], $item), $value);
            case 'map':
                if (!$value instanceof JsonObject) {
                    throw self::invalidType($value, 'a map');
                }
                $pairs = [];
                foreach ($value->pairs as [$key, $item]) {
                    $pairs[] = [$key, self::deserialize($type[1], $item)];
                }
                return JsonObject::sorted($pairs)->pairs;
            case 'struct':
                return self::struct($type, $value);
            case 'enum':
                if (is_string($value)) {
                    if (!array_key_exists($value, $type[2])) {
                        throw Type::unknownVariant($value, $type[2]);
                    }
                    return $type[2][$value];
                }
                if ($value instanceof JsonObject && count($value->pairs) === 1) {
                    [$name, $unit] = $value->pairs[0];
                    if (!array_key_exists($name, $type[2])) {
                        throw Type::unknownVariant($name, $type[2]);
                    }
                    if ($unit !== null) {
                        throw self::invalidType($unit, 'unit');
                    }
                    return $type[2][$name];
                }
                throw self::invalidType($value, 'string or map');
            case 'value':
                return self::sortedValue($value);
            case 'untagged':
                foreach ($type[2] as $index => $variant) {
                    try {
                        $decoded = self::deserialize($variant, $value);
                    } catch (JsonError) {
                        continue;
                    }
                    return ($type[3])($index, $decoded);
                }
                throw new JsonError('data did not match any variant of untagged enum ' . $type[1]);
            case 'then':
                return ($type[2])(self::deserialize($type[1], $value));
        }
        throw new JsonError('unsupported type ' . $type[0]);
    }

    /** A primitive unsigned visitor (`u8`, `u32`, `u64`) given a JSON number or value. */
    public static function unsigned(mixed $value, int $bits): int
    {
        $expected = 'u' . $bits;
        if (is_int($value)) {
            $maximum = $bits >= 63 ? PHP_INT_MAX : (1 << $bits) - 1;
            if ($value < 0 || $value > $maximum) {
                throw new JsonError('invalid value: integer `' . $value . '`, expected ' . $expected);
            }
            return $value;
        }
        if ($value instanceof U64) {
            throw new JsonError('invalid value: integer `' . $value->digits . '`, expected ' . $expected);
        }
        throw self::invalidType($value, $expected);
    }

    public static function invalidType(mixed $value, string $expected): JsonError
    {
        return new JsonError('invalid type: ' . Type::unexpected($value) . ', expected ' . $expected);
    }

    private static function struct(array $type, mixed $value): array
    {
        if (is_array($value)) {
            $values = [];
            $count = count($type[2]);
            foreach ($type[2] as $index => $field) {
                if (array_key_exists($index, $value)) {
                    $values[$field[1]] = self::deserialize($field[2], $value[$index]);
                } elseif ($field[3] !== Type::REQUIRED) {
                    $values[$field[1]] = Type::missing($field);
                } else {
                    throw new JsonError('invalid length ' . $index . ', expected struct ' . $type[1]
                        . ' with ' . $count . ($count === 1 ? ' element' : ' elements'));
                }
            }
            if (count($value) > $count) {
                throw new JsonError('invalid length ' . count($value) . ', expected fewer elements in array');
            }
            return $values;
        }
        if (!$value instanceof JsonObject) {
            throw self::invalidType($value, 'struct ' . $type[1]);
        }
        $fields = [];
        foreach ($type[2] as $field) {
            $fields[$field[0]] = $field;
        }
        $values = [];
        foreach ($value->pairs as [$key, $item]) {
            $field = $fields[$key] ?? null;
            if ($field === null) {
                if ($type[3]) {
                    throw Type::unknownField($key, $type[2]);
                }
                continue;
            }
            if (array_key_exists($field[1], $values)) {
                throw new JsonError('duplicate field `' . $key . '`');
            }
            $values[$field[1]] = self::deserialize($field[2], $item);
        }
        $result = [];
        foreach ($type[2] as $field) {
            $result[$field[1]] = array_key_exists($field[1], $values) ? $values[$field[1]] : Type::missing($field);
        }

        return $result;
    }

    /** Buffered content back as a `serde_json::Value` (maps sorted). */
    private static function sortedValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::sortedValue(...), $value);
        }
        if ($value instanceof JsonObject) {
            $pairs = [];
            foreach ($value->pairs as [$key, $item]) {
                $pairs[] = [$key, self::sortedValue($item)];
            }
            return JsonObject::sorted($pairs);
        }

        return $value;
    }
}
