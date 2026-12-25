<?php

declare(strict_types=1);

// VirtualizedList::of() keys kept across renders (board #1142): a long list
// that gains, loses or edits a few items computes the keys of those items
// only, and every render's keys are the ones computing all of them gives.

use Pam\Native\App;
use Pam\Native\Component;
use Pam\Native\Element;
use Pam\Native\Internal\DependencyTracker;
use Pam\Native\Internal\Runtime;
use Pam\Native\ModuleResultStatus;
use Pam\Native\Signals\Signal;
use Pam\Native\Signals\Signals;
use Pam\Native\UI\Column;
use Pam\Native\UI\Screen;
use Pam\Native\UI\Text;
use Pam\Native\UI\VirtualizedList;

Runtime::shutdown();

final class KeyedFeed extends Component
{
    /** Calls of the $key closures. */
    public static int $keyCalls = 0;

    /** @var list<string> keys of the last render's first list */
    public static array $keys = [];

    /** @var list<string> keys of the last render's second list */
    public static array $otherKeys = [];

    /** @var list<mixed> */
    public array $items = [];

    /** @var list<mixed> a second list in the same component */
    public array $other = [];

    /** default | static | captured | indexed | variadic | bound | tracked | shared */
    public string $mode = 'default';

    public string $prefix = 'b';

    /** @param Signal<string> $salt */
    public function __construct(private readonly Signal $salt)
    {
    }

    /** The `uid` of an array or object item. */
    public static function uid(mixed $item): string
    {
        return 'u'.(is_array($item) ? $item['uid'] : $item->uid);
    }

    /** One `static` key closure for both lists: the same code site. */
    public static function sharedKey(): Closure
    {
        return static function (mixed $item): string {
            KeyedFeed::$keyCalls++;

            return KeyedFeed::uid($item);
        };
    }

    public function render(): Element
    {
        $salt = $this->salt;
        $prefix = $this->prefix;
        $key = match ($this->mode) {
            'default' => null,
            'static' => static function (mixed $item): string {
                KeyedFeed::$keyCalls++;

                return KeyedFeed::uid($item);
            },
            'captured' => static function (mixed $item) use ($prefix): string {
                KeyedFeed::$keyCalls++;

                return $prefix.KeyedFeed::uid($item);
            },
            'indexed' => static function (mixed $item, int $index): string {
                KeyedFeed::$keyCalls++;

                return KeyedFeed::uid($item).'@'.$index;
            },
            // The position through a variadic parameter.
            'variadic' => static function (mixed ...$arguments): string {
                KeyedFeed::$keyCalls++;

                return KeyedFeed::uid($arguments[0]).'@'.$arguments[1];
            },
            'bound' => function (mixed $item): string {
                KeyedFeed::$keyCalls++;

                return $this->prefix.KeyedFeed::uid($item);
            },
            'shared' => self::sharedKey(),
            'tracked' => static function (mixed $item) use ($salt): string {
                KeyedFeed::$keyCalls++;

                return $salt->value.KeyedFeed::uid($item);
            },
            default => throw new LogicException($this->mode),
        };
        $row = static fn (mixed $item): Element => Text::make('row')->toElement();
        $list = VirtualizedList::of($this->items, $row, $key);
        $other = VirtualizedList::of(
            $this->other,
            static fn (mixed $item): Element => Text::make('other')->toElement(),
            $this->mode === 'shared' ? self::sharedKey() : null,
        );
        self::$keys = $list->lazyRows?->keys ?? [];
        self::$otherKeys = $other->lazyRows?->keys ?? [];

        return Screen::make(Column::make($list, $other))->toElement();
    }
}

/**
 * The keys of every item, computed as VirtualizedList::of() always did: the
 * $key closure, or the item's `key`, then its `id` (string or int), then its
 * position.
 *
 * @param list<mixed> $items
 * @return list<string>
 */
$keysReference = static function (array $items, string $mode, string $prefix, string $salt): array {
    $keys = [];
    foreach ($items as $index => $item) {
        $keys[] = match ($mode) {
            'static', 'shared' => KeyedFeed::uid($item),
            'indexed', 'variadic' => KeyedFeed::uid($item).'@'.$index,
            'bound', 'captured' => $prefix.KeyedFeed::uid($item),
            'tracked' => $salt.KeyedFeed::uid($item),
            default => (static function () use ($item, $index): string {
                foreach (['key', 'id'] as $field) {
                    $value = is_array($item)
                        ? ($item[$field] ?? null)
                        : (is_object($item) && isset($item->{$field}) ? $item->{$field} : null);
                    if (is_string($value) || is_int($value)) {
                        return (string) $value;
                    }
                }

                return (string) $index;
            })(),
        };
    }

    return $keys;
};

$keysSalt = Signals::signal('s');
$keysChange = static function (Closure $change): int {
    $before = KeyedFeed::$keyCalls;
    $request = Runtime::call('test.keys', 'noop', '', static function () use ($change): void {
        $change();
    });
    Runtime::dispatchModuleResult($request, ModuleResultStatus::Success->value, '');

    return KeyedFeed::$keyCalls - $before;
};
$keysMatch = static fn (KeyedFeed $feed): bool => KeyedFeed::$keys === $keysReference(
    $feed->items,
    $feed->mode,
    $feed->prefix,
    (string) $keysSalt->value,
) && KeyedFeed::$otherKeys === $keysReference($feed->other, $feed->mode === 'shared' ? 'shared' : 'default', '', '');

// Items of every key shape: an id, a `key` that wins over the id, a string
// id, an object, an id that is not a key (float: the position is used), no
// id at all (the position), and scalars (the position).
$keysUid = 0;
$keysItem = static function () use (&$keysUid): mixed {
    $uid = ++$keysUid;

    return match (mt_rand(0, 19)) {
        0 => ['key' => "k{$uid}", 'id' => 1, 'uid' => $uid],
        1 => ['id' => "s{$uid}", 'uid' => $uid],
        2, 3 => (object) ['id' => $uid, 'uid' => $uid],
        4 => ['id' => $uid + 0.5, 'uid' => $uid],
        5 => ['text' => "no id {$uid}", 'uid' => $uid],
        6 => (object) ['key' => null, 'id' => "o{$uid}", 'uid' => $uid],
        7 => (object) ['key' => "ok{$uid}", 'id' => $uid, 'uid' => $uid],
        default => ['id' => $uid, 'text' => "message {$uid}", 'uid' => $uid],
    };
};
/** @return list<mixed> */
$keysItems = static function (int $count) use ($keysItem): array {
    $items = [];
    for ($index = 0; $index < $count; $index++) {
        $items[] = $keysItem();
    }

    return $items;
};
/** @param list<mixed> $items */
$keysEdit = static function (array &$items, int $index) use ($keysItem): void {
    $item = $items[$index];
    if (is_object($item)) {
        // A replaced object: its key is read again.
        $items[$index] = (object) ['id' => 'e'.$item->uid, 'uid' => $item->uid];
    } elseif (mt_rand(0, 1) === 0) {
        $items[$index] = $keysItem();
    } else {
        $items[$index] = ['id' => 'e'.$item['uid']] + $item;
    }
};

// Random lists changed the ways a feed changes, in every key mode: the keys
// of each render equal computing them all.
mt_srand(1142);
$feed = new KeyedFeed($keysSalt);
$feed->items = $keysItems(300);
$feed->other = $keysItems(40);
App::run($feed);
$assert($keysMatch($feed), 'The first render must compute every key.');
$keysOperations = [];
foreach (['default' => 500, 'static' => 160, 'captured' => 80, 'indexed' => 160, 'bound' => 60, 'tracked' => 60] as $mode => $steps) {
    $keysChange(static fn () => $feed->mode = $mode);
    $assert($keysMatch($feed), "Switching to {$mode} keys must compute every key.");
    for ($step = 0; $step < $steps; $step++) {
        $operation = mt_rand(0, 15);
        $keysOperations[$operation] = ($keysOperations[$operation] ?? 0) + 1;
        $keysChange(static function () use ($feed, $operation, $keysItems, $keysEdit, $keysSalt): void {
            $items = $feed->items;
            $count = count($items);
            switch ($operation) {
                case 0: // messages arrive at the start, a few or a batch
                    $items = [...$keysItems(mt_rand(0, 2) === 0 ? mt_rand(17, 300) : mt_rand(1, 16)), ...$items];
                    break;
                case 1: // at the end
                    $items = [...$items, ...$keysItems(mt_rand(1, 200))];
                    break;
                case 2: // a capped history: new ones in, oldest out
                    $items = array_slice([...$keysItems(mt_rand(1, 8)), ...$items], 0, max(1, $count));
                    break;
                case 3:
                    $items = array_slice($items, mt_rand(1, 20));
                    break;
                case 4:
                    $items = array_slice($items, 0, max(0, $count - mt_rand(1, 200)));
                    break;
                case 5: // one item edited (the newest, the oldest or any)
                case 6:
                    if ($count > 0) {
                        $keysEdit($items, [0, $count - 1, mt_rand(0, $count - 1)][mt_rand(0, 2)]);
                    }
                    break;
                case 7: // several edits
                    for ($edit = mt_rand(2, 12); $count > 0 && $edit > 0; $edit--) {
                        $keysEdit($items, mt_rand(0, $count - 1));
                    }
                    break;
                case 8: // a new list
                    $items = $keysItems(mt_rand(0, 900));
                    break;
                case 9: // same items, other state
                    $feed->prefix = 'p'.mt_rand(0, 3);
                    break;
                case 10: // equal items, new arrays
                    $items = unserialize(serialize($items));
                    break;
                case 11: // reordered
                    usort($items, static fn (mixed $a, mixed $b): int => mt_rand(-1, 1));
                    break;
                case 12: // one item removed from the middle
                    if ($count > 0) {
                        array_splice($items, mt_rand(0, $count - 1), 1);
                    }
                    break;
                case 13:
                    $items = [];
                    break;
                case 14: // the second list changes
                    $feed->other = mt_rand(0, 1) === 0 ? [...$keysItems(2), ...$feed->other] : $keysItems(mt_rand(0, 60));
                    break;
                case 15: // first and last kept, everything between new
                    if ($count > 2) {
                        $items = [$items[0], ...$keysItems($count - 2), $items[$count - 1]];
                    }
                    break;
            }
            $feed->items = $items;
            if (mt_rand(0, 9) === 0) {
                $keysSalt->value = 's'.mt_rand(0, 3);
            }
        });
        $assert($keysMatch($feed), "The {$mode} keys after change {$operation} (step {$step}) must equal computing every key.");
    }
}
$assert(count($keysOperations) === 16, 'Every list change must be exercised.');

// What is computed: only new or edited items, for the default key and a
// static $key; every item for a bound $key, one that read tracked state and
// with memoization off.
// Array items: equal arrays are the same item (objects are compared by
// identity).
/** @return list<array{id: int, uid: int}> */
$keysArrays = static function (int $count) use (&$keysUid): array {
    $items = [];
    for ($index = 0; $index < $count; $index++) {
        $uid = ++$keysUid;
        $items[] = ['id' => $uid, 'uid' => $uid];
    }

    return $items;
};
$keysChange(static function () use ($feed, $keysArrays): void {
    $feed->mode = 'static';
    $feed->items = $keysArrays(5000);
    $feed->other = [];
});
$assert(
    $keysChange(static fn () => $feed->prefix = 'same items') === 0
        && $keysChange(static fn () => array_unshift($feed->items, ...$keysArrays(3))) === 3
        && $keysChange(static fn () => array_push($feed->items, ...$keysArrays(2))) === 2
        && $keysChange(static fn () => $feed->items[0] = ['id' => -1] + $feed->items[0]) <= 128
        && $keysChange(static fn () => $feed->items = [...$keysArrays(100), ...$feed->items]) === 100
        && $keysChange(static fn () => $feed->items = array_slice($feed->items, 0, 4000)) === 0
        && $keysMatch($feed),
    'A static $key must only run for items that are new.',
);
$edited = $keysChange(static fn () => $feed->items[2500] = ['id' => -1] + $feed->items[2500]);
$assert($edited > 0 && $edited <= 128 && $keysMatch($feed), 'An edited item must compute one block of keys, not the list.');
$assert(
    $keysChange(static fn () => $feed->items = unserialize(serialize($feed->items))) === 0 && $keysMatch($feed),
    'Equal items in new arrays must keep their keys.',
);
$keysChange(static fn () => $feed->mode = 'captured');
$assert(
    $keysChange(static fn () => $feed->prefix = 'captured') === 4000
        && $keysChange(static fn () => $feed->other = [['id' => 1]]) === 0
        && $keysMatch($feed),
    'A static $key must run for every item when a captured variable changes, and for none when it does not.',
);
$keysChange(static fn () => $feed->mode = 'bound');
$assert(
    $keysChange(static fn () => $feed->prefix = 'other') === 4000 && $keysMatch($feed),
    'A $key closure bound to an object must run for every item on every render.',
);
$keysChange(static fn () => $feed->mode = 'tracked');
$assert(
    $keysChange(static fn () => $feed->prefix = 'again') === 4000
        && $keysChange(static fn () => $keysSalt->value = 'fresh') === 4000
        && KeyedFeed::$keys[0] === 'fresh'.KeyedFeed::uid($feed->items[0]),
    'A $key closure that reads a signal must run on every render and render again when it changes.',
);
$keysChange(static fn () => $feed->mode = 'static');
DependencyTracker::memoization(false);
$assert(
    $keysChange(static fn () => $feed->prefix = 'memo off') === 4000,
    'With memoization off, every key must be computed.',
);
DependencyTracker::memoization(true);

// An object item mutated in place is the same item: its key is kept, like
// its row; a replaced object gets its new key.
$keysChange(static function () use ($feed): void {
    $feed->mode = 'default';
    $feed->items = [(object) ['id' => 1, 'uid' => 1], (object) ['id' => 2, 'uid' => 2]];
});
$keysChange(static fn () => $feed->items[1]->id = 20);
$assert(KeyedFeed::$keys === ['1', '2'], 'An object mutated in place must keep its key.');
$keysChange(static fn () => $feed->items[1] = (object) ['id' => 20, 'uid' => 2]);
$assert(KeyedFeed::$keys === ['1', '20'], 'A replaced object must get its new key.');

// Two lists of one component whose key closure has the same code site are
// told apart by their row builders: each keeps its own keys.
$keysChange(static function () use ($feed, $keysArrays): void {
    $feed->mode = 'shared';
    $feed->items = $keysArrays(3000);
    $feed->other = $keysArrays(3000);
});
$assert(
    $keysChange(static fn () => array_unshift($feed->items, ...$keysArrays(1))) === 1
        && $keysChange(static fn () => array_unshift($feed->other, ...$keysArrays(2))) === 2
        && $keysMatch($feed),
    'Two lists with the same key site must each keep their keys.',
);

// Keys that fell back to the position stay positional after a change that
// kept them in place: a later item at the start moves them.
$keysChange(static function () use ($feed): void {
    $feed->mode = 'default';
    $feed->other = [];
    $feed->items = [['text' => 'a'], ['text' => 'b'], ['id' => 'c']];
});
$keysChange(static fn () => $feed->items[] = ['id' => 'd']);
$keysChange(static fn () => array_unshift($feed->items, ['id' => 'z']));
$assert(KeyedFeed::$keys === ['z', '1', '2', 'c', 'd'], 'Position keys must follow their items after an append and a prepend.');

// A variadic $key receives the position too: its keys are positional.
$keysChange(static function () use ($feed, $keysArrays): void {
    $feed->mode = 'variadic';
    $feed->items = $keysArrays(300);
});
$keysChange(static fn () => array_unshift($feed->items, ...$keysArrays(3)));
$keysChange(static fn () => $feed->items = array_slice($feed->items, 5));
$assert($keysMatch($feed), 'A variadic $key must get the new position of shifted items.');

// A list keeps only the items of its last render alive, even when no key is
// reused (a new list on every render).
$keysChange(static fn () => $feed->items = [(object) ['id' => 2, 'uid' => 2]]);
$keysGone = WeakReference::create($feed->items[0]);
$keysChange(static fn () => $feed->items = [(object) ['id' => 3, 'uid' => 3]]);
$keysChange(static fn () => $feed->items = [(object) ['id' => 4, 'uid' => 4]]);
$keysChange(static fn () => $feed->items = [(object) ['id' => 5, 'uid' => 5]]);
$assert($keysGone->get() === null, 'Kept keys must not keep the items of older renders alive.');
Runtime::shutdown();

echo 'LIST_KEYS_OK random='.array_sum($keysOperations)." unchanged prepend batch append truncate edit equal captured bound tracked memo-off object shared-site positional variadic released\n";
