<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Project;

use Pam\Native\Cli\Failure;
use Pam\Native\Cli\Json\Deserializer;
use Pam\Native\Cli\Json\JsonError;
use Pam\Native\Cli\Json\JsonObject;
use Pam\Native\Cli\Json\Type;
use Pam\Native\Cli\Json\U64;
use Pam\Native\Cli\Json\Writer;
use Pam\Native\Cli\Support\Fs;
use Pam\Native\Cli\Support\Process;
use Pam\Native\Cli\Support\Rust;

/**
 * Apple property lists through `plutil` (`read_apple_plist`,
 * `write_apple_plist`) and the `serde_json::Value` operations the iOS host
 * generation applies to them. Objects are {@see JsonObject} with sorted keys
 * (serde_json maps), arrays are lists.
 */
final class ApplePlist
{
    public static function read(string $path): mixed
    {
        $output = Process::output('plutil', ['-convert', 'json', '-o', '-', $path]);
        if (is_string($output)) {
            throw new Failure('cannot start plutil for ' . Fs::display($path) . ': ' . $output);
        }
        if ($output['status'] !== 0) {
            throw new Failure('cannot read Apple property list ' . Fs::display($path) . ': ' . Tools::trim(Rust::lossy($output['stderr'])));
        }
        try {
            return Deserializer::fromSlice($output['stdout'], Type::value());
        } catch (JsonError $error) {
            throw new Failure('invalid property list ' . Fs::display($path) . ': ' . $error->getMessage());
        }
    }

    public static function write(string $path, mixed $value): void
    {
        Fs::writeAtomic($path, Writer::pretty($value) . "\n");
        $output = Process::output('plutil', ['-convert', 'xml1', $path]);
        if (is_string($output)) {
            throw new Failure('cannot start plutil for ' . Fs::display($path) . ': ' . $output);
        }
        if ($output['status'] !== 0) {
            throw new Failure('cannot write Apple property list ' . Fs::display($path) . ': ' . Tools::trim(Rust::lossy($output['stderr'])));
        }
    }

    /** `serde_json::Value` equality (`1` and `1.0` differ). */
    public static function equals(mixed $left, mixed $right): bool
    {
        if ($left instanceof JsonObject) {
            if (!$right instanceof JsonObject || count($left->pairs) !== count($right->pairs)) {
                return false;
            }
            foreach ($left->pairs as $index => [$key, $value]) {
                if ($right->pairs[$index][0] !== $key || !self::equals($value, $right->pairs[$index][1])) {
                    return false;
                }
            }
            return true;
        }
        if (is_array($left)) {
            if (!is_array($right) || count($left) !== count($right)) {
                return false;
            }
            foreach (array_values($left) as $index => $value) {
                if (!self::equals($value, array_values($right)[$index])) {
                    return false;
                }
            }
            return true;
        }
        if ($left instanceof U64) {
            return $right instanceof U64 && $left->digits === $right->digits;
        }

        return !$right instanceof JsonObject && !$right instanceof U64 && $left === $right;
    }

    /** `replace_plist_application_id`: `$(PAM_NATIVE_APPLICATION_ID)` in every string. */
    public static function replaceApplicationId(mixed $value, string $applicationId): mixed
    {
        if (is_string($value)) {
            return str_replace('$(PAM_NATIVE_APPLICATION_ID)', $applicationId, $value);
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::replaceApplicationId($item, $applicationId), $value);
        }
        if ($value instanceof JsonObject) {
            return new JsonObject(array_map(static fn (array $pair): array => [$pair[0], self::replaceApplicationId($pair[1], $applicationId)], $value->pairs));
        }

        return $value;
    }

    /**
     * `merge_plist_value`: dictionaries merge key by key, arrays gain the
     * values they lack, anything else must already be equal.
     */
    public static function merge(mixed &$target, mixed $incoming, string $source): void
    {
        if ($target instanceof JsonObject && $incoming instanceof JsonObject) {
            foreach ($incoming->pairs as [$key, $value]) {
                $found = false;
                foreach ($target->pairs as $index => [$name]) {
                    if ($name === $key) {
                        $found = true;
                        try {
                            self::merge($target->pairs[$index][1], $value, $source);
                        } catch (Failure $error) {
                            throw new Failure($error->getMessage() . ' at ' . $key);
                        }
                        break;
                    }
                }
                if (!$found) {
                    $target->set($key, $value);
                }
            }
            return;
        }
        if (is_array($target) && is_array($incoming)) {
            foreach ($incoming as $value) {
                $present = false;
                foreach ($target as $existing) {
                    if (self::equals($existing, $value)) {
                        $present = true;
                        break;
                    }
                }
                if (!$present) {
                    $target[] = $value;
                }
            }
            return;
        }
        if (self::equals($target, $incoming)) {
            return;
        }
        throw new Failure('conflicting Apple property-list values from ' . $source);
    }

    /** A sorted object from `key => value` pairs (`serde_json::json!`). */
    public static function object(array $values): JsonObject
    {
        $pairs = [];
        foreach ($values as $key => $value) {
            $pairs[] = [(string) $key, $value];
        }

        return JsonObject::sorted($pairs);
    }
}
