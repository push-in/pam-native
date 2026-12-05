<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Json;

/**
 * A JSON object. Decoded documents keep serde_json's map semantics (keys
 * sorted by bytes, the last duplicate wins); objects built for output keep
 * their insertion order. Keys are stored as a list of pairs so numeric keys
 * stay strings.
 */
final class JsonObject
{
    /** @param list<array{0: string, 1: mixed}> $pairs */
    public function __construct(public array $pairs = [])
    {
    }

    /** serde_json `Map` (BTreeMap): sorted keys, last duplicate wins. */
    public static function sorted(array $pairs): self
    {
        $map = [];
        foreach ($pairs as [$key, $value]) {
            $map["\0" . $key] = $value;
        }
        ksort($map, SORT_STRING);
        $sorted = [];
        foreach ($map as $key => $value) {
            $sorted[] = [substr((string) $key, 1), $value];
        }

        return new self($sorted);
    }

    public function has(string $key): bool
    {
        foreach ($this->pairs as [$name]) {
            if ($name === $key) {
                return true;
            }
        }

        return false;
    }

    public function get(string $key): mixed
    {
        $found = null;
        foreach ($this->pairs as [$name, $value]) {
            if ($name === $key) {
                $found = $value;
            }
        }

        return $found;
    }

    /** Inserts or replaces, keeping serde_json map order when `$sorted`. */
    public function set(string $key, mixed $value, bool $sorted = true): void
    {
        foreach ($this->pairs as $index => [$name]) {
            if ($name === $key) {
                $this->pairs[$index][1] = $value;
                return;
            }
        }
        $this->pairs[] = [$key, $value];
        if ($sorted) {
            usort($this->pairs, static fn (array $left, array $right): int => strcmp($left[0], $right[0]));
        }
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_map(static fn (array $pair): string => $pair[0], $this->pairs);
    }
}
