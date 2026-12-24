<?php

declare(strict_types=1);

namespace Pam\Native\Internal;

use Closure;
use InvalidArgumentException;
use Pam\Native\Component;
use Pam\Native\Element;
use Pam\Native\NodeKind;
use Pam\Native\PropKey;
use Pam\Native\Renderable;
use Pam\Native\UI\View;
use ReflectionFunction;
use WeakMap;
use WeakReference;

/**
 * @internal The rows of a data-driven list (VirtualizedList::of()): the
 * items, their keys, and the row builder, called only for the rows the
 * encoders materialize (the window). A built row is kept for the life of
 * this object, so re-encoding the same list never rebuilds it.
 *
 * A `static` row builder is a function of its item (and its captured
 * variables): the next render of the same owner reuses each row whose key,
 * item and builder are unchanged, like Compose skips an item whose inputs
 * are equal. The encoders keep a reused row's encoded subtree, so a chat
 * that receives one message builds and diffs one row, not the whole window.
 */
final class LazyRows
{
    /**
     * The list each owner last built rows for, by row builder (the code of
     * a `static` closure): what the next render may reuse.
     *
     * @var WeakMap<Component, array<string, self>>|null
     */
    private static ?WeakMap $last = null;

    /** @var array<int, array{mixed, Element}> rows the next render may reuse (item, row before theme and window) */
    private array $reusableRows = [];

    /** @var array<string, array{mixed, Element, int}>|null the previous render's reusable rows, by key */
    private ?array $inherited = null;

    /**
     * The row builder's code site, captured variables and whether it reads
     * the index; false for any builder but a `static` closure.
     *
     * @var array{string, array<string, mixed>, bool}|false|null
     */
    private array|false|null $builder = null;

    /** DependencyTracker::epoch() when created: a global invalidation since forbids reuse. */
    private readonly int $epoch;

    /** @var array<int, Element|false> */
    private array $built = [];

    /** @var array<int, list<Component>> components each built row rendered */
    private array $components = [];

    /** @var array<int, true> rows asked for since the last settle() */
    private array $touched = [];

    /** @var WeakReference<Component>|null the component whose render created these rows */
    private ?WeakReference $owner;

    /** Whether an encoder walked these rows (settle() ran). */
    private bool $settled = false;

    /** @var WeakReference<self>|null the themed copy the encoder built (mapped()) */
    private ?WeakReference $themed = null;

    /**
     * @param list<mixed> $items
     * @param list<string> $keys one unique key per item
     * @param Closure(mixed, int): (Renderable|false|null) $render
     * @param (Closure(Element): Element)|null $transform applied to each built row
     * @param ListWindow|null $window the list's `windowSize` window: it plans
     *        the materialized rows, measures them and sizes their placeholders
     * @param array<int, true> $fixed rows always materialized (the static
     *        children around a template loop: list header and footer)
     * @param bool $reusable whether a `static` $render is a function of the
     *        item (VirtualizedList::of()); template rows read their
     *        component's scope and are always built again
     */
    public function __construct(
        public readonly array $items,
        public readonly array $keys,
        private readonly Closure $render,
        private readonly ?Closure $transform = null,
        ?Component $owner = null,
        public readonly ?ListWindow $window = null,
        public readonly array $fixed = [],
        private readonly bool $reusable = false,
    ) {
        $owner ??= ComponentLifecycle::current();
        $this->owner = $owner === null ? null : WeakReference::create($owner);
        $this->epoch = DependencyTracker::epoch();
    }

    /**
     * The same rows with $transform applied to each one when it is built
     * (theme defaults reach rows that do not exist yet).
     *
     * @param Closure(Element): Element $transform
     */
    public function mapped(Closure $transform): self
    {
        $previous = $this->transform;

        $copy = new self(
            $this->items,
            $this->keys,
            $this->render,
            $previous === null ? $transform : static fn (Element $row): Element => $transform($previous($row)),
            $this->owner?->get(),
            $this->window,
            $this->fixed,
            $this->reusable,
        );
        $this->themed = WeakReference::create($copy);

        return $copy;
    }

    /**
     * The rows as the encoder last sent them, for tests and dev tools: each
     * built row, or the placeholder standing for it. Rows no encoder walked
     * yet (a render outside the runtime) are built as the first frame
     * would: the window's first rows, or the first 48 of a long list.
     *
     * @return list<Element>
     */
    public function shown(): array
    {
        $rows = $this->themed?->get() ?? $this;
        if (!$rows->settled) {
            $count = count($this->keys);
            $ranges = $this->window?->firstRows($this)
                ?? [[0, $count > TreeEncoder::WINDOW_MIN_ROWS ? TreeEncoder::WINDOW_INITIAL_ROWS : $count]];
            foreach ($ranges as [$from, $to]) {
                for ($index = max(0, $from); $index < min($to, $count); $index++) {
                    $rows->row($index);
                }
            }
        }
        $shown = [];
        foreach ($this->keys as $index => $_) {
            $built = $rows->built[$index] ?? null;
            if ($built === false) {
                continue;
            }
            $shown[] = $built ?? $rows->placeholder($index);
        }

        return $shown;
    }

    /** The same rows planned by $window (`windowSize`). */
    public function windowed(ListWindow $window): self
    {
        return new self($this->items, $this->keys, $this->render, $this->transform, $this->owner?->get(), $window, $this->fixed, $this->reusable);
    }

    /**
     * Rows built from children already rendered (kept as they are) and lazy
     * segments (a template `p-for`, built on demand), in order: one list of
     * rows, keyed by the child's key (`#<row>` without one) or the segment's
     * keys. Null when two rows would share a key. With a segment, the other
     * children are the list's header and footer: like React Native's
     * ListHeaderComponent/ListFooterComponent they stay materialized.
     *
     * @param list<Element|self> $parts
     */
    public static function compose(array $parts, ?ListWindow $window = null): ?self
    {
        $items = [];
        $keys = [];
        $seen = [];
        $fixed = [];
        $segments = false;
        foreach ($parts as $part) {
            $segments = $segments || $part instanceof self;
        }
        foreach ($parts as $part) {
            if ($part instanceof self) {
                foreach ($part->items as $index => $item) {
                    $items[] = [$part->render, $item, $index];
                    $keys[] = $key = $part->keys[$index];
                    if (isset($seen[$key])) {
                        return null;
                    }
                    $seen[$key] = true;
                }
                continue;
            }
            $key = $part->elementKey ?? '#'.count($keys);
            if (isset($seen[$key])) {
                return null;
            }
            $seen[$key] = true;
            if ($segments) {
                $fixed[count($keys)] = true;
            }
            $items[] = $part;
            $keys[] = $key;
        }

        return new self(
            $items,
            $keys,
            static fn (Element|array $item): Renderable|false|null => $item instanceof Element
                ? $item
                : ($item[0])($item[1], $item[2]),
            null,
            null,
            $window,
            $fixed,
        );
    }

    public function count(): int
    {
        return count($this->keys);
    }

    /** @var array<int, Element> */
    private array $placeholders = [];

    /**
     * The stand-in of a row that is not built: a childless View keyed like
     * the row and flagged ListPlaceholder (sized by the list estimate).
     */
    public function placeholder(int $index): Element
    {
        if ($this->window !== null) {
            // Sized like the row last measured (scroll position stays put).
            return $this->window->placeholder($this->keys[$index]);
        }

        return $this->placeholders[$index] ??= View::__pamCreate(
            NodeKind::View,
            [],
            [PropKey::ListPlaceholder->value => true],
            null,
            $this->keys[$index],
        );
    }

    /** The row at $index (keyed with its item key), or null for a hole. */
    public function row(int $index): ?Element
    {
        $this->touched[$index] = true;
        $built = $this->built[$index] ?? null;
        if ($built !== null) {
            return $built === false ? null : $built;
        }
        $item = $this->items[$index];
        $key = $this->keys[$index];
        $element = $this->reused($key, $item, $index);
        if ($element === null) {
            $element = $this->build($index, $item, $key);
            if ($element === null) {
                return null;
            }
        } else {
            $this->reusableRows[$index] = [$item, $element];
        }
        if ($this->transform !== null) {
            $element = ($this->transform)($element);
        }
        if ($this->window !== null) {
            $element = $this->window->observe($element, $key);
        }

        return $this->built[$index] = $element;
    }

    /**
     * Calls the row builder for $index: the row keyed $key, before theme and
     * window, or null for a hole (recorded as built).
     */
    private function build(int $index, mixed $item, string $key): ?Element
    {
        // Rendered as part of the owner's render: its components mount as
        // the owner's children and state reads subscribe the owner.
        $render = $this->render;
        $owner = $this->owner?->get();
        $reads = $owner === null ? 0 : DependencyTracker::dependencyCount($owner);
        [$element, $components] = ComponentLifecycle::renderFor(
            $owner,
            static function () use ($render, $item, $index): ?Element {
                $rendered = $render($item, $index);
                if ($rendered === null || $rendered === false) {
                    return null;
                }
                if (!$rendered instanceof Renderable) {
                    throw new InvalidArgumentException('A list row must be renderable by Pam Native.');
                }

                return $rendered->toElement();
            },
        );
        if ($components !== []) {
            $this->components[$index] = $components;
        }
        if ($element === null) {
            $this->built[$index] = false;

            return null;
        }
        if ($element->elementKey !== $key) {
            $element = $element->key($key);
        }
        // A row that mounted components or read tracked state (a signal, a
        // store, component state) is not a function of its item alone.
        if ($components === [] && $owner !== null && DependencyTracker::dependencyCount($owner) === $reads) {
            $this->reusableRows[$index] = [$item, $element];
        }

        return $element;
    }

    /**
     * The previous render's row for $key when this owner rebuilt the same
     * list with the same `static` builder (same captured variables, no
     * global invalidation since) and the row's item is identical (`===`);
     * a builder that takes the index also needs the same index.
     */
    private function reused(string $key, mixed $item, int $index): ?Element
    {
        $this->inherited ??= $this->inherit();
        $row = $this->inherited[$key] ?? null;
        if ($row === null || $row[0] !== $item) {
            return null;
        }
        if ($row[2] !== $index && ($this->builder()[2] ?? true)) {
            return null;
        }

        return $row[1];
    }

    /**
     * Registers this list as its owner's last one for its builder and
     * returns the reusable rows of the one it replaces, by key.
     *
     * @return array<string, array{mixed, Element, int}>
     */
    private function inherit(): array
    {
        $owner = $this->owner?->get();
        $builder = $this->builder();
        if ($owner === null || $builder === false || !DependencyTracker::memoization()) {
            return [];
        }
        $lists = self::$last ??= new WeakMap();
        $byBuilder = $lists[$owner] ?? [];
        $previous = $byBuilder[$builder[0]] ?? null;
        $byBuilder[$builder[0]] = $this;
        $lists[$owner] = $byBuilder;
        if ($previous === null || $previous === $this || $previous->epoch !== $this->epoch || $previous->builder() !== $builder) {
            return [];
        }
        $rows = [];
        foreach ($previous->reusableRows as $index => [$item, $element]) {
            $rows[$previous->keys[$index]] = [$item, $element, $index];
        }

        return $rows;
    }

    /** @return array{string, array<string, mixed>, bool}|false */
    private function builder(): array|false
    {
        if ($this->builder !== null) {
            return $this->builder;
        }
        if (!$this->reusable) {
            return $this->builder = false;
        }
        $function = new ReflectionFunction($this->render);
        // Only a closure written `static fn`/`static function`: a plain fn
        // declared where there is no $this, or a first-class callable of a
        // method (self::row(...)), may read state the tracker does not see.
        if (!$function->isStatic() || !str_contains($function->getName(), '{closure')) {
            return $this->builder = false;
        }
        $site = ($function->getClosureScopeClass()?->getName() ?? '').'::'.$function->getName()
            .'@'.$function->getFileName().':'.$function->getStartLine().'-'.$function->getEndLine();

        return $this->builder = [$site, $function->getStaticVariables(), $function->getNumberOfParameters() >= 2];
    }

    /**
     * Called by the encoders after they encoded the list: rows built before
     * but not asked for this time left the window, so they are dropped and
     * their components unmount (their instances stay keyed with the owner
     * while it is reused, so state survives a return to the window).
     */
    public function settle(): void
    {
        if (count($this->touched) !== count($this->built)) {
            $owner = $this->owner?->get();
            foreach ($this->built as $index => $_) {
                if (isset($this->touched[$index])) {
                    continue;
                }
                unset($this->built[$index], $this->reusableRows[$index]);
                $components = $this->components[$index] ?? null;
                if ($components !== null) {
                    unset($this->components[$index]);
                    ComponentLifecycle::release($owner, $components);
                }
            }
        }
        $this->touched = [];
        $this->settled = true;
    }
}
