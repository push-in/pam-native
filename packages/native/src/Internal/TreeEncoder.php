<?php

declare(strict_types=1);

namespace Pam\Native\Internal;

use Closure;
use InvalidArgumentException;
use LogicException;
use Pam\Native\Element;
use Pam\Native\EventKind;
use Pam\Native\NodeKind;
use Pam\Native\Protocol;
use Pam\Native\PropKey;
use Pam\Native\RendererContract;
use Pam\Native\TextScalePolicy;
use WeakMap;

use function array_key_last;
use function array_slice;
use function count;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function strlen;

final class TreeEncoder
{
    private const MAX_NODES = 100_000;

    private const FONT_SIZE = PropKey::FontSize->value;
    private const MAX_FONT_SCALE = PropKey::TextMaxFontSizeMultiplier->value;
    private const ALLOW_FONT_SCALING = PropKey::TextAllowFontScaling->value;

    /** Encoded subtrees kept per element (one per path it was last shown at). */
    private const SUBTREE_PATHS_PER_ELEMENT = 2;

    /**
     * Vertical VirtualizedList/VirtualGrid with more rows than this are
     * materialized by window: rows outside it are sent as childless
     * placeholders (their own root properties plus ListPlaceholder), sized by
     * the list's estimate. Native reports the rows it shows (EventKind
     * ListWindow) and the window grows ahead of the scroll.
     */
    public const WINDOW_MIN_ROWS = 96;

    /** Rows materialized when a list first mounts (and around initialScrollIndex). */
    public const WINDOW_INITIAL_ROWS = 48;

    /**
     * Smallest margin materialized beyond the rows native reports visible.
     * Native asks again only when a placeholder comes within a screen, so a
     * wide margin keeps window growth (each one an O(rows) patch) rare.
     */
    private const WINDOW_MARGIN_ROWS = 64;

    /** Materialized rows kept around the visible ones, in margins (sliding window). */
    private const WINDOW_KEEP_MARGINS = 4;

    /** @var array<string, list<array{0: int, 1: int}>> materialized [start, end) row ranges by list path */
    private array $windowRanges = [];

    /** @var array<int, array{0: string, 1: array<int, int>, 2: bool}> windowed list id => [path, row id => index, windowSize] */
    private array $windowLists = [];

    /** Bumped whenever a window grows; stale windowed subtrees are re-encoded. */
    private int $windowStamp = 0;

    /** Windowed lists encoded or reused so far (marks the subtrees containing one). */
    private int $windowedLists = 0;

    /** @var WeakMap<Element, array<string, EncodedNode>> placeholder rows by element and path */
    private WeakMap $placeholders;

    private const EVENT_PROPERTIES = EventProperties::MAP;

    /** @var array<int, true> ids of the frame being encoded (outside reused subtrees) */
    private array $ids = [];

    /** @var array<string, int> */
    private array $identityIds = [];

    /** @var array<int, string> */
    private array $idIdentities = [];

    /** @var array<string, Closure> */
    private array $callbacks = [];

    /** @var array<int, EncodedNode> the committed tree: every node of the last frame, by id */
    private array $committed = [];

    /** @var WeakMap<Element, array<string, EncodedSubtree>> */
    private WeakMap $subtreeCache;

    /** @var array{0: float, 1: float, 2: float}|null the TextScalePolicy the cached subtrees were encoded with */
    private ?array $cachedScale = null;

    /** @var list<EncodedNode|SubtreeReference> items of the subtree being encoded */
    private array $items = [];

    /** @var list<array{0: Element, 1: string, 2: EncodedSubtree}> */
    private array $built = [];

    /** The last frame: a reference to its root subtree. */
    private ?SubtreeReference $previousTree = null;

    /** @var array<int, EncodedSubtree> subtrees the last frame emitted, by object id */
    private array $emitted = [];

    /** @var array<int, EncodedSubtree> subtrees the frame being encoded emits */
    private array $emitting = [];

    /** @var array<int, true> ids the frame being encoded walked */
    private array $walked = [];

    private ?int $previousRoot = null;
    private int $nodeCount = 0;

    /**
     * @internal Encoded strings (validated UTF-8); the template renderer
     * reads it directly.
     *
     * @var array<string, string>
     */
    public static array $encodedStrings = [];

    /** @var \WeakMap<BinaryValue, string>|null */
    private static ?\WeakMap $encodedBinary = null;

    /** Bytes of the long strings held by $encodedStrings. */
    private static int $encodedBytes = 0;

    /** @var array<int, array<string|int, string>> unkeyed child segments by kind and slot */
    private static array $segmentNames = [];

    /** @var array<int, string> Encoded small integers; route IDs and timestamps are not memoized. */
    private static array $encodedIntegers = [];

    /**
     * Child placement by parent path and segment: [child path, identity, id].
     * The cached path strings keep their hash across frames.
     *
     * @var array<string, array<string, array{0: string, 1: string, 2: int}>>
     */
    private array $childPaths = [];

    /** @var \WeakMap<Element, Element> scrollables lowered to a RefreshControl host */
    private \WeakMap $refreshHosts;

    /**
     * RN `refreshControl` props set directly on a ScrollView/list become a
     * RefreshControl host around it. Memoized per element so cached and
     * reused subtrees keep their identity across frames.
     */
    private function refreshHosted(Element $element): Element
    {
        return self::refreshHost($this->refreshHosts, $element);
    }

    /** @param \WeakMap<Element, Element> $hosts */
    private static function refreshHost(\WeakMap $hosts, Element $element): Element
    {
        $kind = $element->kind;
        if ($kind !== NodeKind::Scroll && $kind !== NodeKind::List
            && $kind !== NodeKind::VirtualList && $kind !== NodeKind::SectionList
        ) {
            return $element;
        }
        if (isset($hosts[$element])) {
            return $hosts[$element];
        }
        $host = $element->__pamRefreshHost();
        if ($host === null) {
            return $element;
        }
        $hosts[$element] = $host;

        return $host;
    }

    /**
     * Handle of the host's native encoder (Android/iOS register
     * pam_native_encoder_*): the same frames and patches, byte for byte,
     * written natively. PAM_NATIVE_ENCODER=php keeps this PHP encoder.
     */
    private ?int $native = null;

    public function __construct(?bool $native = null)
    {
        $this->subtreeCache = new WeakMap();
        $this->refreshHosts = new WeakMap();
        $this->placeholders = new WeakMap();
        if ($native ?? self::nativeAvailable()) {
            $hosts = $this->refreshHosts;
            $this->native = pam_native_encoder_create(
                self::EVENT_PROPERTIES,
                [NodeKind::Scroll->value, NodeKind::List->value, NodeKind::VirtualList->value, NodeKind::SectionList->value],
                static fn (Element $element): Element => self::refreshHost($hosts, $element),
                static fn (mixed $value): string => self::encodeProperty($value),
                static fn (int $kind): int => self::eventProperty($kind),
                [
                    NodeKind::VirtualList->value,
                    PropKey::ListPlaceholder->value,
                    PropKey::ListWindowed->value,
                    PropKey::ListHorizontal->value,
                    PropKey::ListInitialScrollIndex->value,
                    PropKey::StickyHeader->value,
                    PropKey::ListFullSpan->value,
                    self::WINDOW_MIN_ROWS,
                    self::WINDOW_INITIAL_ROWS,
                    self::WINDOW_MARGIN_ROWS,
                    NodeKind::View->value,
                    PropKey::ListNumColumns->value,
                    PropKey::ListPlaceholderRows->value,
                    PropKey::ListSection->value,
                ],
                [
                    NodeKind::Text->value,
                    NodeKind::Input->value,
                    self::FONT_SIZE,
                    self::MAX_FONT_SCALE,
                    self::ALLOW_FONT_SCALING,
                ],
                // Extension IDs the renderer did not declare never leave PHP.
                static function (int $identifier, bool $event): void {
                    $contract = RendererContract::current();
                    $event ? $contract->requireEvent($identifier) : $contract->requireProperty($identifier);
                },
            );
        }
    }

    public function __destruct()
    {
        if ($this->native !== null) {
            pam_native_encoder_destroy($this->native);
        }
    }

    /** Whether this encoder writes frames natively. */
    public function isNative(): bool
    {
        return $this->native !== null;
    }

    private static function nativeAvailable(): bool
    {
        // Unqualified on purpose: a fully qualified function_exists() of a
        // host-registered (MODULE_TEMPORARY) function is folded by the OPcache
        // optimizer, which dereferences the function's missing module.
        return function_exists('pam_native_encoder_create') && getenv('PAM_NATIVE_ENCODER') !== 'php';
    }

    /**
     * @internal Native reported the rows a windowed list shows (node ids of
     * the first and last visible rows). Grows the materialized window ahead
     * of them and returns whether a new frame is needed.
     */
    public function extendWindow(int $listId, int $firstRowId, int $lastRowId): bool
    {
        if ($this->native !== null) {
            return pam_native_encoder_extend_window($this->native, $listId, $firstRowId, $lastRowId);
        }
        $list = $this->windowLists[$listId] ?? null;
        if ($list === null) {
            return false;
        }
        [, $indexes] = $list;
        $first = $indexes[$firstRowId] ?? null;
        $last = $indexes[$lastRowId] ?? $first;
        if ($first === null || $last === null) {
            return false;
        }

        return $this->extendWindowRows($listId, $first, $last);
    }

    /**
     * Grows the window of a list around the rows $first..$last (row indexes,
     * as hosts report rows inside a placeholder run). True when the next
     * encode materializes new rows.
     */
    /** @param array{0: int, 1: int}|null $path rows a released fling sweeps and lands on */
    public function extendWindowRows(int $listId, int $first, int $last, ?int $rows = null, ?array $path = null): bool
    {
        $sized = ListWindow::forList($listId);
        if (
            $sized !== null
            && ($this->native !== null
                ? pam_native_encoder_window_sized($this->native, $listId)
                : ($this->windowLists[$listId][2] ?? false))
        ) {
            // A `windowSize` list: its window moves in screens.
            if (!$sized->extend($first, $last, $rows, $path)) {
                return false;
            }
            if ($this->native !== null) {
                pam_native_encoder_invalidate($this->native);
            } else {
                ++$this->windowStamp;
            }

            return true;
        }
        if ($this->native !== null) {
            return pam_native_encoder_extend_window_rows($this->native, $listId, $first, $last);
        }
        $list = $this->windowLists[$listId] ?? null;
        if ($list === null || $first < 0 || $last < 0) {
            return false;
        }
        $path = $list[0];
        if ($last < $first) {
            [$first, $last] = [$last, $first];
        }
        $margin = max(self::WINDOW_MARGIN_ROWS, ($last - $first + 1) * 2);
        $ranges = $this->windowRanges[$path] ?? [];
        // Rows already materialized half a margin around the visible ones:
        // nothing to do yet (native also only asks near placeholders).
        if (self::covers($ranges, max(0, $first - intdiv($margin, 2)), $last + intdiv($margin, 2) + 1)) {
            return false;
        }
        // The window slides: rows farther than WINDOW_KEEP_MARGINS margins
        // from the visible ones go back to placeholders, so memory stays
        // bounded however far the list is scrolled.
        $keep = $margin * self::WINDOW_KEEP_MARGINS;
        // The head stays: a filtered or reset list shows it without a round trip.
        $this->windowRanges[$path] = self::addRange(self::clipRanges(
            self::addRange($ranges, max(0, $first - $margin), $last + $margin + 1),
            $first - $keep,
            $last + $keep + 1,
        ), 0, self::WINDOW_INITIAL_ROWS);
        ++$this->windowStamp;

        return true;
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private static function covers(array $ranges, int $start, int $end): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($from <= $start && $to >= $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{0: int, 1: int}> $ranges
     * @return list<array{0: int, 1: int}>
     */
    private static function addRange(array $ranges, int $start, int $end): array
    {
        $ranges[] = [$start, $end];
        usort($ranges, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($ranges as [$from, $to]) {
            $lastIndex = count($merged) - 1;
            if ($lastIndex >= 0 && $from <= $merged[$lastIndex][1]) {
                $merged[$lastIndex][1] = max($merged[$lastIndex][1], $to);
            } else {
                $merged[] = [$from, $to];
            }
        }

        return $merged;
    }

    /**
     * @param list<array{0: int, 1: int}> $ranges
     * @return list<array{0: int, 1: int}>
     */
    private static function clipRanges(array $ranges, int $start, int $end): array
    {
        $clipped = [];
        foreach ($ranges as [$from, $to]) {
            $from = max($from, $start);
            $to = min($to, $end);
            if ($from < $to) {
                $clipped[] = [$from, $to];
            }
        }

        return $clipped;
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private static function inRanges(array $ranges, int $index): bool
    {
        foreach ($ranges as [$from, $to]) {
            if ($index >= $from && $index < $to) {
                return true;
            }
        }

        return false;
    }

    /** @return ?list<array{0: int, 1: int}> */
    private function windowFor(Element $list, string $path, int $id): ?array
    {
        $sized = $list->lazyRows?->window;
        if ($sized !== null) {
            // `windowSize`: the list's own window plans the rows.
            return $sized->ranges($id, $list);
        }
        if (
            $list->kind !== NodeKind::VirtualList
            || ($list->lazyRows?->count() ?? count($list->children)) <= self::WINDOW_MIN_ROWS
            || ($list->properties[PropKey::ListHorizontal->value] ?? false) === true
        ) {
            return null;
        }
        $ranges = $this->windowRanges[$path] ?? null;
        if ($ranges === null) {
            $ranges = [[0, self::WINDOW_INITIAL_ROWS]];
            $initial = $list->properties[PropKey::ListInitialScrollIndex->value] ?? null;
            if (is_int($initial) && $initial > 0) {
                // A past-the-end index ("start at the end") means the last row.
                $initial = min($initial, ($list->lazyRows?->count() ?? count($list->children)) - 1);
                $ranges = self::addRange(
                    $ranges,
                    max(0, $initial - self::WINDOW_MARGIN_ROWS),
                    $initial + self::WINDOW_INITIAL_ROWS,
                );
            }
            $this->windowRanges[$path] = $ranges;
        }

        return $ranges;
    }

    /** Sticky headers, full-span headers/footers and single-node rows are never deferred. */
    private static function deferrable(Element $row): bool
    {
        return $row->children !== []
            && ($row->properties[PropKey::StickyHeader->value] ?? false) !== true
            && ($row->properties[PropKey::ListFullSpan->value] ?? false) !== true;
    }

    /**
     * A row outside the window: its root node (same id, kind and properties)
     * without children or events, flagged ListPlaceholder. Materializing it
     * later only creates its children and drops the flag.
     */
    private function encodePlaceholder(Element $row, int $id, int $parent, int $index, string $path): void
    {
        if (++$this->nodeCount > self::MAX_NODES) {
            throw new LogicException('Pam Native trees cannot exceed 100,000 nodes.');
        }
        $entries = $this->placeholders[$row] ?? [];
        $node = $entries[$path] ?? null;
        if ($node === null) {
            $properties = $row->properties;
            $properties[PropKey::ListPlaceholder->value] = true;
            ksort($properties, SORT_NUMERIC);
            $node = new EncodedNode($id, $parent, $index, $row->kind->value, self::encodeProperties($properties));
            $entries[$path] = $node;
            $this->placeholders[$row] = $entries;
        } elseif ($node->id !== $id || $node->parent !== $parent || $node->index !== $index) {
            $node = new EncodedNode($id, $parent, $index, $node->kind, $node->properties, $node->propertyBytes);
            $entries[$path] = $node;
            $this->placeholders[$row] = $entries;
        }
        $this->items[] = $node;
    }

    /**
     * One placeholder node for the rows $start..$end of a windowed list (all
     * outside the window): a childless View at index $start, keyed by that
     * row index ("rows:<start>"), flagged ListPlaceholder, with
     * ListPlaceholderRows when it stands for several rows (the engine sizes
     * it rows x the list estimate).
     *
     * @param array<string, array<int, array{0: string, 1: string, 2: int}>> $placements
     * @param array<int, int> $rowIndexes
     */
    private function encodeRun(
        int $parent,
        string $path,
        int $start,
        int $rows,
        array &$placements,
        bool &$learned,
        array &$rowIndexes,
    ): void {
        $segment = 'rows:'.$start;
        $kind = NodeKind::View->value;
        $placement = $placements[$segment][$kind] ?? null;
        if ($placement !== null) {
            [$childPath, , $childId] = $placement;
            if (isset($this->ids[$childId])) {
                throw new LogicException("Element identity collision at {$childPath}; assign a unique key.");
            }
            $this->ids[$childId] = true;
        } else {
            $childPath = $path.'/'.$segment;
            $identity = $childPath.'|'.$kind;
            $childId = $this->identityIds[$identity] ?? null;
            if ($childId === null) {
                $childId = $this->nodeId($childPath, null, $kind);
            } else {
                if ($childId === 0 || isset($this->ids[$childId]) || ($this->idIdentities[$childId] ?? $identity) !== $identity) {
                    throw new LogicException("Element identity collision at {$childPath}; assign a unique key.");
                }
                $this->idIdentities[$childId] = $identity;
                $this->ids[$childId] = true;
            }
            $placements[$segment][$kind] = [$childPath, $identity, $childId];
            $learned = true;
        }
        $rowIndexes[$childId] = $start;
        if (++$this->nodeCount > self::MAX_NODES) {
            throw new LogicException('Pam Native trees cannot exceed 100,000 nodes.');
        }
        $properties = [PropKey::ListPlaceholder->value => "\x04\x01"];
        if ($rows > 1) {
            $properties[PropKey::ListPlaceholderRows->value] = self::$encodedIntegers[$rows] ?? self::encodeInteger($rows);
        }
        $this->items[] = new EncodedNode($childId, $parent, $start, $kind, $properties);
    }

    /**
     * @param array<int, mixed> $properties sorted by key
     * @return array<int, string>
     */
    private static function encodeProperties(array $properties): array
    {
        $encodedProperties = [];
        foreach ($properties as $property => $value) {
            if (is_string($value)) {
                $encoded = self::$encodedStrings[$value] ?? self::encodeString($value);
            } elseif (is_int($value)) {
                $encoded = self::$encodedIntegers[$value] ?? self::encodeInteger($value);
            } elseif (is_bool($value)) {
                $encoded = $value ? "\x04\x01" : "\x04\x00";
            } else {
                $encoded = self::encodeValue($value);
            }
            $encodedProperties[$property] = $encoded;
        }

        return $encodedProperties;
    }

    /**
     * Forces the next encoded tree to be a complete frame.
     *
     * This is used to recover synchronization when a native renderer rejects
     * an incremental patch. Stable element identities and subtree caches are
     * preserved, so recovery does not remount PHP components.
     */
    public function forceFullFrame(): void
    {
        if ($this->native !== null) {
            pam_native_encoder_reset($this->native);

            return;
        }
        $this->previousTree = null;
        $this->previousRoot = null;
        $this->emitted = [];
    }

    /**
     * @return array{frame: ?string, callbacks: array<string, Closure>, full: bool}
     */
    public function encode(Element $root): array
    {
        if ($this->native !== null) {
            /** @var array{frame: ?string, callbacks: array<string, Closure>, full: bool} */
            return pam_native_encoder_encode(
                $this->native,
                $root,
                TextScalePolicy::$active
                    ? [TextScalePolicy::$maximum, TextScalePolicy::$display, TextScalePolicy::$displayFontSize]
                    : null,
            );
        }
        $root = $this->refreshHosted($root);
        $scale = TextScalePolicy::$active
            ? [TextScalePolicy::$maximum, TextScalePolicy::$display, TextScalePolicy::$displayFontSize]
            : null;
        if ($scale !== $this->cachedScale) {
            // Capped values follow the policy: no subtree encoded under the
            // previous one is reused.
            $this->cachedScale = $scale;
            $this->subtreeCache = new WeakMap();
        }
        $cachedRoot = ($this->subtreeCache[$root] ?? [])['root'] ?? null;

        if (
            $this->previousTree !== null
            && $cachedRoot !== null
            && ($cachedRoot->windowStamp < 0 || $cachedRoot->windowStamp === $this->windowStamp)
        ) {
            return [
                'frame' => null,
                'callbacks' => $cachedRoot->callbacks,
                'full' => false,
            ];
        }

        $this->ids = [];
        $this->callbacks = [];
        $this->items = [];
        $this->built = [];
        $this->nodeCount = 0;
        $rootId = $this->nodeId('root', $root->domIdentity, $root->kind->value);
        $this->encodeNode($root, $rootId, 0, 0, 'root');
        $tree = $this->items[0];
        \assert($tree instanceof SubtreeReference);
        $this->items = [];

        $full = $this->previousTree === null;
        $this->emitting = [];
        if ($full) {
            $nodes = [];
            $this->flatten($tree, $nodes);
            if (count($nodes) !== $this->nodeCount) {
                $this->collision($tree);
            }
            $frame = $this->fullFrame($rootId, $nodes);
            if (count($this->idIdentities) > count($nodes)) {
                // A full frame after a remount: drop identities of nodes it no longer has.
                foreach (array_diff_key($this->idIdentities, $nodes) as $staleId => $_) {
                    $this->forget($staleId);
                }
            }
        } else {
            [$frame, $nodes] = $this->patchFrame($rootId, $tree);
        }

        foreach ($this->built as [$element, $path, $subtree]) {
            $entries = $this->subtreeCache[$element] ?? [];
            unset($entries[$path]);
            $entries[$path] = $subtree;
            if (count($entries) > self::SUBTREE_PATHS_PER_ELEMENT) {
                // A retained element (a remembered screen, a memoized row)
                // shown again under a new path (a new route instance) kept
                // every older path's encoded subtree alive: keep the newest.
                $entries = array_slice($entries, -self::SUBTREE_PATHS_PER_ELEMENT, null, true);
            }
            $this->subtreeCache[$element] = $entries;
        }
        $this->built = [];
        $this->previousRoot = $rootId;
        $this->previousTree = $tree;
        $this->committed = $nodes;
        foreach ($this->windowLists as $listId => [$listPath]) {
            if (!isset($nodes[$listId])) {
                unset($this->windowLists[$listId], $this->windowRanges[$listPath]);
            }
        }
        $this->emitted = $this->emitting;
        $this->emitting = [];
        $this->walked = [];

        return [
            'frame' => $frame,
            'callbacks' => $this->callbacks,
            'full' => $full,
        ];
    }

    /**
     * @internal Every node of the last encoded frame, in frame order.
     *
     * @return array<int, EncodedNode>
     */
    public function frameNodes(): array
    {
        $nodes = [];
        if ($this->native !== null) {
            foreach (pam_native_encoder_nodes($this->native) as [$id, $parent, $index, $kind, $properties]) {
                $nodes[$id] = new EncodedNode($id, $parent, $index, $kind, $properties);
            }

            return $nodes;
        }
        if ($this->previousTree !== null) {
            $emitting = $this->emitting;
            $this->flatten($this->previousTree, $nodes);
            $this->emitting = $emitting;
        }

        return $nodes;
    }

    private function encodeNode(
        Element $element,
        int $id,
        int $parent,
        int $index,
        string $path,
    ): void {
        $dom = $element->domIdentity;

        // Only the root, keyed/DOM and reusable (component) subtrees are cached.
        $cacheable = $element->elementKey !== null || $dom !== null || $element->reusable || $path === 'root';
        if ($cacheable) {
            $cached = ($this->subtreeCache[$element] ?? [])[$path] ?? null;
            if ($cached !== null && $cached->windowStamp >= 0) {
                if ($cached->windowStamp !== $this->windowStamp) {
                    // Contains a windowed list whose window grew since.
                    $cached = null;
                } else {
                    ++$this->windowedLists;
                }
            }

            if ($cached !== null) {
                $count = $cached->count;
                if ($this->nodeCount + $count > self::MAX_NODES) {
                    throw new LogicException('Pam Native trees cannot exceed 100,000 nodes.');
                }
                $root = $cached->items[0];
                if (!isset($this->emitted[spl_object_id($cached)])) {
                    // Not part of the last frame: its ids join this frame's
                    // reserved ids. The subtree root id was reserved by
                    // nodeId(); any other overlap is an identity collision.
                    $nodes = $cached->nodes();
                    $overlap = array_intersect_key($nodes, $this->ids);
                    if ($overlap !== [] && (count($overlap) > 1 || array_key_first($overlap) !== $id || $root->id !== $id)) {
                        throw new LogicException("Element identity collision at {$path}; assign a unique key.");
                    }
                    $this->ids += $nodes;
                }
                if ($root->index !== $index || $root->parent !== $parent) {
                    // A reused (memoized or keyed) subtree can sit at a new
                    // sibling position under the same path; only its root's
                    // placement changes, its descendants are unchanged.
                    $root = $root->placedAt($parent, $index);
                }
                $this->items[] = new SubtreeReference($cached, $root);
                $this->nodeCount += $count;
                if ($cached->callbacks !== []) {
                    $this->callbacks += $cached->callbacks;
                }

                return;
            }
        }

        $callbackStart = count($this->callbacks);
        $windowedBefore = $this->windowedLists;
        $window = $this->windowFor($element, $path, $id);

        if (++$this->nodeCount > self::MAX_NODES) {
            throw new LogicException('Pam Native trees cannot exceed 100,000 nodes.');
        }
        $countStart = $this->nodeCount;

        $properties = $element->properties;
        $scaleCapped = false;
        if (
            TextScalePolicy::$active
            && ($element->kind === NodeKind::Text || $element->kind === NodeKind::Input)
            && !isset($properties[self::MAX_FONT_SCALE])
            && ($properties[self::ALLOW_FONT_SCALING] ?? true) !== false
        ) {
            $fontSize = $properties[self::FONT_SIZE] ?? 14.0;
            $cap = TextScalePolicy::capFor(is_int($fontSize) || is_float($fontSize) ? (float) $fontSize : 14.0);
            if ($cap > 0.0) {
                $properties[self::MAX_FONT_SCALE] = $cap;
                $scaleCapped = true;
            }
        }
        foreach ($element->events as $eventKind => $callback) {
            if ($eventKind >= Protocol::EXTENSION_BASE) {
                RendererContract::current()->requireEvent($eventKind);
            }
            $this->callbacks[$id.':'.$eventKind] = $callback;
            $properties[self::EVENT_PROPERTIES[$eventKind] ?? self::eventProperty($eventKind)] = true;
        }

        $cached = $element->encodedProperties;
        $propertyBytes = null;
        if ($window !== null) {
            $properties[PropKey::ListWindowed->value] = true;
            ksort($properties, SORT_NUMERIC);
            // Wire bytes are built lazily (EncodedNode::bytes()): only created
            // nodes and full frames need them.
            $encodedProperties = self::encodeProperties($properties);
        } elseif ($cached !== null && !$scaleCapped && $cached[0] === $element->properties) {
            // Encoded by the template renderer from its per-element template.
            $encodedProperties = $cached[1];
            $propertyBytes = $cached[2];
        } else {
            ksort($properties, SORT_NUMERIC);
            $encodedProperties = self::encodeProperties($properties);
        }

        // Keys are sorted, so one comparison skips nodes without extension
        // properties; an undeclared one never reaches the renderer.
        if ($encodedProperties !== [] && array_key_last($encodedProperties) >= Protocol::EXTENSION_BASE) {
            $contract = RendererContract::current();
            foreach ($encodedProperties as $property => $_) {
                if ($property >= Protocol::EXTENSION_BASE) {
                    $contract->requireProperty($property);
                }
            }
        }

        $node = new EncodedNode(
            $id,
            $parent,
            $index,
            $element->kind->value,
            $encodedProperties,
            $propertyBytes,
        );

        // Subtrees worth caching collect their own items; the rest of the
        // nodes join the enclosing subtree.
        // A single-column windowed list sends each run of rows outside the
        // window as one placeholder node sized for its rows: memory and
        // work stay O(window) in PHP, the engine and the host.
        // A `windowSize` list sizes each placeholder like its row instead.
        $lazy = $element->lazyRows;
        $runs = $window !== null && $lazy?->window === null
            && (int) ($element->properties[PropKey::ListNumColumns->value] ?? 1) <= 1;
        if ($lazy === null) {
            $children = $element->children;
        } else {
            // Data-driven rows: only the window is built, the other rows
            // are keyed placeholders (all rows when the list is not windowed).
            $children = [];
            for ($row = 0, $rows = $lazy->count(); $row < $rows; $row++) {
                if ($window !== null && !self::inRanges($window, $row)) {
                    // Rows outside the window: runs of placeholders (below).
                    $children[$row] = $runs ? false : $lazy->placeholder($row);
                } else {
                    $built = $lazy->row($row);
                    if ($built !== null) {
                        $children[$row] = $built;
                    }
                }
            }
            $lazy->settle();
        }
        $candidate = $path === 'root' || ($cacheable && $children !== []);
        if ($candidate) {
            $outer = $this->items;
            $this->items = [$node];
        } else {
            $this->items[] = $node;
        }

        if ($children !== []) {
            $segments = [];
            $placements = $this->childPaths[$path] ?? [];
            $learned = false;
            $rowIndexes = [];

            $runStart = -1;
            $runRows = 0;
            foreach ($children as $childIndex => $child) {
                if ($runs && (
                    $child === false
                    || (
                        !self::inRanges($window, $childIndex)
                        && self::deferrable($child)
                        && !isset($child->properties[PropKey::ListSection->value])
                    )
                )) {
                    if ($runStart < 0) {
                        $runStart = $childIndex;
                        $runRows = 0;
                    }
                    ++$runRows;
                    continue;
                }
                if ($runStart >= 0) {
                    $this->encodeRun($id, $path, $runStart, $runRows, $placements, $learned, $rowIndexes);
                    $runStart = -1;
                }
                $child = $this->refreshHosted($child);
                $childKind = $child->kind->value;
                $childKey = $child->elementKey;
                $childDom = $child->domIdentity;
                // Segment strings come from a table so repeated frames reuse
                // the same strings (and their hashes).
                $segment = $childDom !== null
                    ? 'dom:'.$childDom
                    : ($childKey !== null
                        ? 'key:'.$childKey
                        : (self::$segmentNames[$childKind][$child->identitySlot ?? $childIndex]
                            ??= self::segmentName($childKind, $child->identitySlot ?? $childIndex)));
                if (isset($segments[$segment]) && $childKey === null && $childDom === null) {
                    // A builder mixed slotted children with positional ones (for
                    // example template slot content composed in PHP); fall back to
                    // the output position instead of failing on a collision.
                    $segment = $childKind.':#'.$childIndex;
                }
                $segments[$segment] = true;
                $placement = $placements[$segment][$childKind] ?? null;
                if ($placement !== null) {
                    // Identity resolved in an earlier frame (nodeId() inlined).
                    [$childPath, , $childId] = $placement;
                    if (isset($this->ids[$childId])) {
                        throw new LogicException("Element identity collision at {$childPath}; assign a unique key.");
                    }
                    $this->ids[$childId] = true;
                } else {
                    $childPath = $path.'/'.$segment;
                    $identity = ($childDom === null ? $childPath : 'dom:'.$childDom).'|'.$childKind;
                    $childId = $this->identityIds[$identity] ?? null;
                    if ($childId === null) {
                        $childId = $this->nodeId($childPath, $childDom, $childKind);
                    } else {
                        if ($childId === 0 || isset($this->ids[$childId]) || ($this->idIdentities[$childId] ?? $identity) !== $identity) {
                            throw new LogicException("Element identity collision at {$childPath}; assign a unique key.");
                        }
                        $this->idIdentities[$childId] = $identity;
                        $this->ids[$childId] = true;
                    }
                    $placements[$segment][$childKind] = [$childPath, $identity, $childId];
                    $learned = true;
                }
                if ($window !== null) {
                    $rowIndexes[$childId] = $childIndex;
                    if (!self::inRanges($window, $childIndex) && self::deferrable($child)) {
                        $this->encodePlaceholder($child, $childId, $id, $childIndex, $childPath);
                        continue;
                    }
                }
                $this->encodeNode($child, $childId, $id, $childIndex, $childPath);
            }
            if ($runStart >= 0) {
                $this->encodeRun($id, $path, $runStart, $runRows, $placements, $learned, $rowIndexes);
            }
            if ($learned) {
                $this->childPaths[$path] = $placements;
            }
            if ($window !== null) {
                $this->windowLists[$id] = [$path, $rowIndexes, $lazy?->window !== null];
            }
        }
        if ($window !== null) {
            ++$this->windowedLists;
        }

        if ($candidate) {
            $items = $this->items;
            $nested = [];
            foreach ($items as $item) {
                if ($item instanceof SubtreeReference) {
                    $nested[] = $item->subtree;
                }
            }
            $callbackLength = count($this->callbacks) - $callbackStart;
            $subtree = new EncodedSubtree(
                $items,
                $nested,
                $this->nodeCount - $countStart + 1,
                $callbackLength === 0
                    ? []
                    : array_slice($this->callbacks, $callbackStart, $callbackLength, true),
            );
            if ($this->windowedLists !== $windowedBefore) {
                $subtree->windowStamp = $this->windowStamp;
            }
            $this->built[] = [$element, $path, $subtree];
            $outer[] = new SubtreeReference($subtree, $node);
            $this->items = $outer;
        }
    }

    /**
     * Collects every node of a subtree in frame order and marks the subtrees
     * this frame emits.
     *
     * @param array<int, EncodedNode> $nodes
     */
    private function flatten(SubtreeReference $reference, array &$nodes): void
    {
        $subtree = $reference->subtree;
        $this->emitting[spl_object_id($subtree)] = $subtree;
        $nodes[$reference->root->id] = $reference->root;
        $items = $subtree->items;
        for ($i = 1, $count = count($items); $i < $count; $i++) {
            $item = $items[$i];
            if ($item instanceof EncodedNode) {
                $nodes[$item->id] = $item;
            } else {
                $this->flatten($item, $nodes);
            }
        }
    }

    /** @param array<int, EncodedNode> $nodes */
    private function fullFrame(int $rootId, array $nodes): string
    {
        $frame = Protocol::TREE_MAGIC
            .Wire::u16(Protocol::VERSION)
            .Wire::u64($rootId)
            .Wire::u32($this->nodeCount);
        foreach ($nodes as $node) {
            $frame .= $node->bytes();
        }

        return $frame;
    }

    /**
     * Diffs the frame against the committed tree. Subtrees the last frame
     * already emitted are skipped (only their root placement can change), so
     * the cost follows what changed instead of the tree size.
     *
     * @return array{0: ?string, 1: array<int, EncodedNode>}
     */
    private function patchFrame(int $rootId, SubtreeReference $tree): array
    {
        $previousTree = $this->previousTree;

        if ($previousTree === null) {
            throw new LogicException('Cannot encode a patch without a previous tree.');
        }

        $diff = new PatchBuilder($this->committed);
        $this->walked = [];
        $this->walk($tree, $diff);
        $removals = [];
        $this->removed($previousTree, $removals);

        $committed = $this->committed;
        if (count($committed) - count($removals) + count($diff->creates) !== $this->nodeCount) {
            $this->collision($tree);
        }
        foreach ($removals as $id => $_) {
            unset($committed[$id]);
            $this->forget($id);
        }
        foreach ($diff->changed as $id => $node) {
            $committed[$id] = $node;
        }

        $operations = [];
        foreach ($removals as $id => $_) {
            $operations[] = "\x02".pack('P', $id);
        }
        foreach ($diff->creates as $create) {
            $operations[] = $create;
        }
        foreach ($diff->moves as $move) {
            $operations[] = $move;
        }
        foreach ($diff->updates as $update) {
            $operations[] = $update;
        }

        if ($this->previousRoot !== $rootId) {
            $operations[] = "\x05".Wire::u64($rootId);
        }

        if ($operations === []) {
            return [null, $committed];
        }

        return [
            Protocol::PATCH_MAGIC
                .Wire::u16(Protocol::VERSION)
                .Wire::u32(count($operations))
                .implode('', $operations),
            $committed,
        ];
    }

    /** Diffs one emitted subtree in frame order. */
    private function walk(SubtreeReference $reference, PatchBuilder $diff): void
    {
        $subtree = $reference->subtree;
        $root = $reference->root;
        $this->walked[$root->id] = true;
        $diff->node($root);
        $key = spl_object_id($subtree);
        if (isset($this->emitted[$key])) {
            // Emitted unchanged by the last frame: only its root can differ.
            $this->retain($subtree);

            return;
        }
        $this->emitting[$key] = $subtree;
        $items = $subtree->items;
        for ($i = 1, $count = count($items); $i < $count; $i++) {
            $item = $items[$i];
            if ($item instanceof EncodedNode) {
                $this->walked[$item->id] = true;
                $diff->node($item);
            } else {
                $this->walk($item, $diff);
            }
        }
    }

    private function retain(EncodedSubtree $subtree): void
    {
        $this->emitting[spl_object_id($subtree)] = $subtree;
        foreach ($subtree->children as $child) {
            $this->retain($child);
        }
    }

    /**
     * Ids of the last frame that this frame no longer has, in the last
     * frame's order. Subtrees this frame emits again keep all their ids.
     *
     * @param array<int, true> $removals
     */
    private function removed(SubtreeReference $reference, array &$removals): void
    {
        $subtree = $reference->subtree;
        if (isset($this->emitting[spl_object_id($subtree)])) {
            return;
        }
        $id = $reference->root->id;
        if (!isset($this->walked[$id])) {
            $removals[$id] = true;
        }
        $items = $subtree->items;
        for ($i = 1, $count = count($items); $i < $count; $i++) {
            $item = $items[$i];
            if ($item instanceof EncodedNode) {
                if (!isset($this->walked[$item->id])) {
                    $removals[$item->id] = true;
                }
            } else {
                $this->removed($item, $removals);
            }
        }
    }

    /**
     * Drops the identity bookkeeping of a node the frame removed (its id by
     * identity, its child placements and its placement in its parent), so
     * long sessions that mount and unmount many rows keep these maps at the
     * size of the live tree. Ids are derived from identities, so a node that
     * comes back gets the same id.
     */
    private function forget(int $id): void
    {
        $identity = $this->idIdentities[$id] ?? null;
        if ($identity === null) {
            return;
        }
        unset($this->idIdentities[$id]);
        if (($this->identityIds[$identity] ?? null) === $id) {
            unset($this->identityIds[$identity]);
        }
        if (str_starts_with($identity, 'dom:')) {
            return;
        }
        $bar = strrpos($identity, '|');
        if ($bar === false) {
            return;
        }
        $path = substr($identity, 0, $bar);
        unset($this->childPaths[$path]);
        $slash = strrpos($path, '/');
        if ($slash === false) {
            return;
        }
        $parent = substr($path, 0, $slash);
        $segment = substr($path, $slash + 1);
        $kind = (int) substr($identity, $bar + 1);
        if (isset($this->childPaths[$parent][$segment][$kind])) {
            unset($this->childPaths[$parent][$segment][$kind]);
            if ($this->childPaths[$parent][$segment] === []) {
                unset($this->childPaths[$parent][$segment]);
            }
        }
    }

    /**
     * A reused subtree shares an id with another node of the frame: reports
     * the first duplicated identity.
     */
    private function collision(SubtreeReference $tree): never
    {
        $seen = [];
        $duplicate = null;
        $visit = static function (SubtreeReference $reference) use (&$visit, &$seen, &$duplicate): void {
            foreach ([$reference->root, ...array_slice($reference->subtree->items, 1)] as $item) {
                if ($duplicate !== null) {
                    return;
                }
                if ($item instanceof SubtreeReference) {
                    $visit($item);
                } elseif (isset($seen[$item->id])) {
                    $duplicate = $item->id;
                } else {
                    $seen[$item->id] = true;
                }
            }
        };
        $visit($tree);
        $identity = $duplicate === null ? 'root|0' : ($this->idIdentities[$duplicate] ?? 'root|0');
        $path = substr($identity, 0, (int) strrpos($identity, '|'));

        throw new LogicException("Element identity collision at {$path}; assign a unique key.");
    }

    /** @internal Sizes of the identity memo (leak validators). @return array{identities: int, paths: int, placements: int} */
    public function identityMemoSizes(): array
    {
        return [
            'identities' => count($this->idIdentities),
            'paths' => count($this->childPaths),
            'placements' => array_sum(array_map(
                static fn (array $segments): int => array_sum(array_map('count', $segments)),
                $this->childPaths,
            )),
        ];
    }

    private function nodeId(string $path, ?string $domIdentity, int $kind): int
    {
        $identity = ($domIdentity === null ? $path : 'dom:'.$domIdentity)
            .'|'.$kind;
        $id = $this->identityIds[$identity]
            // Top 60 bits of the big-endian XXH3 digest (as hexdec of its
            // first 15 hex digits), read without the hex round trip.
            ??= (unpack('J', hash('xxh3', $identity, true))[1] >> 4) & 0x0FFFFFFFFFFFFFFF;

        if (
            $id === 0
            || isset($this->ids[$id])
            || (isset($this->idIdentities[$id]) && $this->idIdentities[$id] !== $identity)
        ) {
            throw new LogicException("Element identity collision at {$path}; assign a unique key.");
        }

        $this->idIdentities[$id] = $identity;
        $this->ids[$id] = true;

        return $id;
    }

    /**
     * @internal One property value in wire form (validated), as encodeNode()
     * encodes it.
     */
    public static function encodeProperty(string|int|float|bool|BinaryValue $value): string
    {
        if (is_string($value)) {
            return self::$encodedStrings[$value] ?? self::encodeString($value);
        }
        if (is_int($value)) {
            return self::$encodedIntegers[$value] ?? self::encodeInteger($value);
        }
        if (is_bool($value)) {
            return $value ? "\x04\x01" : "\x04\x00";
        }

        return self::encodeValue($value);
    }

    private static function segmentName(int $kind, string|int $slot): string
    {
        if (count(self::$segmentNames) >= 256) {
            self::$segmentNames = [];
        }
        if (count(self::$segmentNames[$kind] ?? []) >= 4096) {
            self::$segmentNames[$kind] = [];
        }

        return $kind.':'.$slot;
    }

    private static function encodeInteger(int $value): string
    {
        $encoded = "\x02".pack('P', $value);
        // Only the small, frequently reused values (flags, enums and sizes)
        // benefit from interning. IDs and timestamps otherwise fill the cache
        // on every navigation even though their encoded bytes never recur.
        if ($value >= -1 && $value <= 255) {
            self::$encodedIntegers[$value] = $encoded;
        }

        return $encoded;
    }

    private static function encodeString(string $value): string
    {
        $encoded = "\x01".Wire::sized(self::validatedText($value));
        $length = strlen($value);
        if ($length <= 256) {
            if (count(self::$encodedStrings) >= 8192) {
                self::$encodedStrings = [];
                self::$encodedBytes = 0;
            }
            self::$encodedStrings[$value] = $encoded;
        } elseif ($length <= 262_144) {
            // Long strings (inline images, rich text spans) recur every
            // frame; their validation and copy are kept within a byte budget.
            if (self::$encodedBytes + $length > 16_777_216) {
                foreach (self::$encodedStrings as $cached => $_) {
                    if (strlen($cached) > 256) {
                        unset(self::$encodedStrings[$cached]);
                    }
                }
                self::$encodedBytes = 0;
            }
            self::$encodedBytes += $length;
            self::$encodedStrings[$value] = $encoded;
        }

        return $encoded;
    }

    private static function eventProperty(int $kind): int
    {
        EventKind::from($kind);

        throw new LogicException(
            'Runtime events cannot be encoded as element callbacks.',
        );
    }

    private static function encodeValue(string|int|float|bool|BinaryValue $value): string
    {
        return match (true) {
            is_string($value) => "\x01".Wire::sized(self::validatedText($value)),
            is_int($value) => "\x02".pack('P', $value),
            is_float($value) => "\x03".pack('e', self::validatedFloat($value)),
            is_bool($value) => "\x04".($value ? "\x01" : "\x00"),
            $value instanceof BinaryValue => self::encodeBinary($value),
        };
    }

    private static function encodeBinary(BinaryValue $value): string
    {
        $encoded = self::$encodedBinary ??= new \WeakMap();

        return $encoded[$value] ??= "\x05".Wire::sized($value->bytes);
    }

    private static function validatedText(string $value): string
    {
        if (preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException('Text properties must contain valid UTF-8.');
        }

        return $value;
    }

    private static function validatedFloat(float $value): float
    {
        if (!is_finite($value)) {
            throw new InvalidArgumentException('Floating properties must be finite.');
        }

        return $value;
    }
}
