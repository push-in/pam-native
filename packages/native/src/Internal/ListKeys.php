<?php

declare(strict_types=1);

namespace Pam\Native\Internal;

use Closure;
use Pam\Native\Component;
use ReflectionFunction;
use WeakMap;

use function array_merge;
use function array_slice;
use function count;
use function is_array;
use function is_int;
use function is_object;
use function is_string;
use function min;
use function str_contains;

/**
 * @internal The row keys of a data-driven list (VirtualizedList::of()).
 *
 * Computing a key per item is the O(n) part of rendering a long list again:
 * a 10,000-message chat spent ~2.5 ms per render on it (host). Each list (an
 * owner and the code sites of its row builder and key function) keeps the
 * keys of its previous render. When its items are the previous ones (`===`:
 * O(1) for an unchanged array), with items added or removed at the start or
 * the end (a chat, a feed, a capped history) or a few edited, only the new
 * and edited items' keys are computed. The kept items are compared in C
 * (array_slice + `===`), in blocks.
 *
 * Keys are only reused when they are a function of the item: the default
 * key, or a `static` closure taking the item only, with the same captured
 * variables. A key that fell back to the item's position is only reused at
 * the same position, and so is a key from a closure that may take the
 * position (a second or variadic parameter). Like a reused row, the key of
 * an object item mutated in place is not computed again.
 */
final class ListKeys
{
    /** Items added at the start, or removed from it, that still align. */
    private const SHIFT = 16;

    /** Items compared at once: an edited item computes this many keys. */
    private const BLOCK = 128;

    /** Differing blocks in a row after which the rest is computed. */
    private const DIFFERING = 4;

    /**
     * The previous render's lists by owner, by list (the code sites of the
     * row builder and the key function): items, keys, the key function's
     * captured variables and whether a key used the position. One list per
     * site, replaced on every render, so a list never keeps more than the
     * items of its last render alive.
     *
     * @var WeakMap<Component, array<string, array{list<mixed>, list<string>, array<string, mixed>, bool}>>|null
     */
    private static ?WeakMap $previous = null;

    /**
     * @param list<mixed> $values
     * @param Closure(mixed, int): mixed $row the row builder (identifies the list)
     * @param (Closure(mixed, int): (string|int))|null $key
     * @return list<string>
     */
    public static function of(array $values, Closure $row, ?Closure $key): array
    {
        $owner = ComponentLifecycle::current();
        $function = $owner !== null && DependencyTracker::memoization() ? self::function($key) : null;
        if ($function === null) {
            return self::compute($values, $key, 0, count($values))[0];
        }
        [$site, $captured, $positional] = $function;
        $list = self::site(new ReflectionFunction($row)).'|'.$site;
        $lists = self::$previous ??= new WeakMap();
        $kept = $lists[$owner] ?? [];
        $previous = $kept[$list] ?? null;
        unset($kept[$list]);
        $reads = DependencyTracker::dependencyCount($owner);
        $reused = $previous !== null && $previous[2] === $captured
            ? self::reuse($values, $key, $previous[0], $previous[1], $previous[3])
            : null;
        $previous = null;
        [$keys, $indexed] = $reused ?? self::compute($values, $key, 0, count($values));
        // A key function that read tracked state is not a function of the
        // item: its keys are not kept.
        if (DependencyTracker::dependencyCount($owner) === $reads) {
            $kept[$list] = [$values, $keys, $captured, $indexed || $positional];
        }
        $lists[$owner] = $kept;

        return $keys;
    }

    /**
     * The keys of $values from a previous list whose items overlap them:
     * `[$keys, $indexed]`, or null. The lists are aligned on their first
     * items (items added or removed at the start) or on their last items;
     * the overlap is compared in blocks, and a block that differs (an
     * edited item) gets its keys computed again.
     *
     * @param list<mixed> $values
     * @param (Closure(mixed, int): (string|int))|null $key
     * @param list<mixed> $items
     * @param list<string> $itemKeys
     * @return array{list<string>, bool}|null
     */
    private static function reuse(array $values, ?Closure $key, array $items, array $itemKeys, bool $indexed): ?array
    {
        if ($values === $items) {
            return [$itemKeys, $indexed];
        }
        $count = count($values);
        $previous = count($items);
        if ($count === 0 || $previous === 0) {
            return null;
        }
        // [start in $values, start in $items]: the previous first item moved
        // to $values[$start], the new first item was $items[$from], or the
        // last items line up.
        $alignments = [];
        for ($start = 0, $last = min(self::SHIFT, $count - 1); $start <= $last; $start++) {
            if ($values[$start] === $items[0]) {
                $alignments[] = [$start, 0];
            }
        }
        for ($from = 1, $last = min(self::SHIFT, $previous - 1); $from <= $last; $from++) {
            if ($items[$from] === $values[0]) {
                $alignments[] = [0, $from];
            }
        }
        if ($values[$count - 1] === $items[$previous - 1]) {
            $alignments[] = $count >= $previous ? [$count - $previous, 0] : [0, $previous - $count];
        }
        $best = null;
        $score = -1;
        foreach ($alignments as [$start, $from]) {
            // A key that used the position is only valid at that position.
            if ($indexed && $start !== $from) {
                continue;
            }
            $length = min($count - $start, $previous - $from);
            $matches = ($values[$start] === $items[$from] ? 1 : 0)
                + ($values[$start + $length - 1] === $items[$from + $length - 1] ? 1 : 0);
            if ($matches > $score) {
                [$best, $score] = [[$start, $from, $length], $matches];
            }
        }
        if ($best === null) {
            return null;
        }
        [$start, $from, $length] = $best;
        [$head, $computedIndexed] = self::compute($values, $key, 0, $start);
        // No empty parts: array_merge() copies a non-empty first array at
        // once, and is ~3x slower when the first one is empty.
        $parts = $head === [] ? [] : [$head];
        $reused = 0;
        $differing = 0;
        for ($offset = 0; $offset < $length; $offset += self::BLOCK) {
            $size = min(self::BLOCK, $length - $offset);
            if (array_slice($values, $start + $offset, $size) === array_slice($items, $from + $offset, $size)) {
                $parts[] = array_slice($itemKeys, $from + $offset, $size);
                $reused += $size;
                $differing = 0;
                continue;
            }
            // Blocks in a row that differ: the rest is not the previous
            // list, compute it without comparing.
            if (++$differing === self::DIFFERING) {
                $size = $length - $offset;
            }
            [$block, $blockIndexed] = self::compute($values, $key, $start + $offset, $start + $offset + $size);
            $parts[] = $block;
            $computedIndexed = $computedIndexed || $blockIndexed;
            if ($differing === self::DIFFERING) {
                break;
            }
        }
        [$tail, $tailIndexed] = self::compute($values, $key, $start + $length, $count);
        if ($tail !== []) {
            $parts[] = $tail;
        }

        return [array_merge(...$parts), ($indexed && $reused > 0) || $computedIndexed || $tailIndexed];
    }

    /**
     * The keys of $values[$from, $to) and whether one of them is the item's
     * position (an item without a `key` or `id`).
     *
     * @param list<mixed> $values
     * @param (Closure(mixed, int): (string|int))|null $key
     * @return array{list<string>, bool}
     */
    private static function compute(array $values, ?Closure $key, int $from, int $to): array
    {
        $keys = [];
        if ($key !== null) {
            for ($index = $from; $index < $to; $index++) {
                $keys[] = (string) $key($values[$index], $index);
            }

            return [$keys, false];
        }
        $indexed = false;
        for ($index = $from; $index < $to; $index++) {
            $item = $values[$index];
            if (is_array($item)) {
                if (isset($item['key']) && (is_int($value = $item['key']) || is_string($value))) {
                    $keys[] = (string) $value;
                    continue;
                }
                if (isset($item['id']) && (is_int($value = $item['id']) || is_string($value))) {
                    $keys[] = (string) $value;
                    continue;
                }
            } elseif (is_object($item)) {
                if (isset($item->key) && (is_int($value = $item->key) || is_string($value))) {
                    $keys[] = (string) $value;
                    continue;
                }
                if (isset($item->id) && (is_int($value = $item->id) || is_string($value))) {
                    $keys[] = (string) $value;
                    continue;
                }
            }
            $keys[] = (string) $index;
            $indexed = true;
        }

        return [$keys, $indexed];
    }

    /**
     * The key function's identity, captured variables and whether it takes
     * the position; null when its keys may not be a function of the item.
     *
     * @return array{string, array<string, mixed>, bool}|null
     */
    private static function function(?Closure $key): ?array
    {
        if ($key === null) {
            return ['', [], false];
        }
        $function = new ReflectionFunction($key);
        if (!$function->isStatic() || !str_contains($function->getName(), '{closure')) {
            return null;
        }

        return [
            self::site($function),
            $function->getStaticVariables(),
            $function->getNumberOfParameters() >= 2 || $function->isVariadic(),
        ];
    }

    /** A closure's code site: scope, name, file and lines. */
    private static function site(ReflectionFunction $function): string
    {
        return ($function->getClosureScopeClass()?->getName() ?? '').'::'.$function->getName()
            .'@'.$function->getFileName().':'.$function->getStartLine().'-'.$function->getEndLine();
    }
}
