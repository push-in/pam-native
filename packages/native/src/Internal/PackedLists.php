<?php

declare(strict_types=1);

namespace Pam\Native\Internal;

use Closure;
use ReflectionReference;
use WeakMap;

use function count;
use function is_array;

/**
 * Reuses the packed items of a string list across renders.
 *
 * A component that renders a NativeList (FlatList, SectionList, legacy
 * VirtualizedList) builds it again on every state change, even when only a
 * status text next to it changed. Packing 10,000 rows costs milliseconds per
 * render on a phone (board #822). When the component passes the same array
 * again (`===`: one pointer comparison when it is the same PHP array without references), the
 * previous BinaryValue is returned and nothing is validated or packed.
 *
 * Entries live only as long as an element still holds their BinaryValue (a
 * WeakMap key), so a list that left the screen is not retained here.
 *
 * The kept array is the caller's own only while none of its items, at any
 * depth, is a PHP reference: the entry then shares it, so any later write
 * (taking a reference included) separates the caller's copy and `===` sees
 * the change. An item that is a reference (`$row = &$rows[0]`, a leftover of
 * `foreach ($rows as &$row)`) changes inside the same array, so for such an
 * array the entry keeps a copy without references and every reuse compares
 * the items.
 */
final class PackedLists
{
    /** Lists compared per miss; more live lists than this are packed again. */
    private const MAX_ENTRIES = 16;

    /** @var WeakMap<BinaryValue, array{0: string, 1: array<array-key, mixed>}>|null */
    private static ?WeakMap $entries = null;

    private function __construct()
    {
    }

    /**
     * @param string $format identifies the packing (list, sections), so the same array packed two ways stays apart
     * @param array<array-key, mixed> $source the array the caller received, before validation
     * @param Closure(): string $pack validates $source and returns its wire bytes
     */
    public static function reuse(string $format, array $source, Closure $pack): BinaryValue
    {
        $entries = self::$entries ??= new WeakMap();
        foreach ($entries as $value => [$entryFormat, $entrySource]) {
            if ($entryFormat === $format && $entrySource === $source) {
                return $value;
            }
        }

        $value = new BinaryValue($pack());
        if (count($entries) >= self::MAX_ENTRIES) {
            foreach ($entries as $oldest => $_) {
                unset($entries[$oldest]);
                break;
            }
        }
        $entries[$value] = [$format, self::holdsReferences($source) ? self::withoutReferences($source) : $source];

        return $value;
    }

    /**
     * Whether an item, at any depth, is a reference something else also
     * holds (a reference only the array holds cannot change behind it).
     *
     * @param array<array-key, mixed> $items
     */
    private static function holdsReferences(array $items): bool
    {
        foreach ($items as $key => $item) {
            if (ReflectionReference::fromArrayElement($items, $key) !== null) {
                return true;
            }
            if (is_array($item) && self::holdsReferences($item)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<array-key, mixed> $items
     * @return array<array-key, mixed>
     */
    private static function withoutReferences(array $items): array
    {
        $copy = [];
        foreach ($items as $key => $item) {
            $copy[$key] = is_array($item) ? self::withoutReferences($item) : $item;
        }

        return $copy;
    }
}
