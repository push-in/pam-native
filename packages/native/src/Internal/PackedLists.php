<?php

declare(strict_types=1);

namespace Pam\Native\Internal;

use Closure;
use WeakMap;

use function count;

/**
 * Reuses the packed items of a string list across renders.
 *
 * A component that renders a NativeList (FlatList, SectionList, legacy
 * VirtualizedList) builds it again on every state change, even when only a
 * status text next to it changed. Packing 10,000 rows costs milliseconds per
 * render on a phone (board #822). When the component passes the same array
 * again (`===`: one pointer comparison when it is the same PHP array), the
 * previous BinaryValue is returned and nothing is validated or packed.
 *
 * Entries live only as long as an element still holds their BinaryValue (a
 * WeakMap key), so a list that left the screen is not retained here.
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
        $entries[$value] = [$format, $source];

        return $value;
    }
}
