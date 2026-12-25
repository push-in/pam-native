<?php

declare(strict_types=1);

namespace Pam\Native\Internal;

use Closure;
use Pam\Native\AppState;
use Pam\Native\Component;
use Pam\Native\Element;
use Pam\Native\HotReload\ComponentStatePreserver;
use WeakMap;

use function count;
use function in_array;

final class ComponentLifecycle
{
    /** @var WeakMap<Component, ComponentLifecycleState>|null */
    private static ?WeakMap $states = null;

    private static int $pass = 0;

    private static int $sequence = 0;

    /** Last ComponentLifecycleState::$render handed out. */
    private static int $renders = 0;

    /** @var array<int, \WeakReference<Component>> components commit() visits, by creation order */
    private static array $commitQueue = [];

    private static bool $queueSorted = true;
    private static AppState $appState = AppState::Active;

    /** @var list<Component> Components currently inside render(). */
    private static array $renderStack = [];

    /** @var WeakMap<Component, ComponentLifecycleState>|null Components with child lists (their last real render). */
    private static ?WeakMap $children = null;

    /** @var list<array{depth: int, components: list<Component>}> */
    private static array $captures = [];

    /** @var WeakMap<Component, string>|null Tree keys of components mounted while hot reload restores state. */
    private static ?WeakMap $hotKeys = null;

    /** @var array<class-string, int> */
    private static array $hotRoots = [];

    /**
     * Bumped when lazy list rows join or leave an owner after its render
     * (renderFor/release): the flattened descendant lists ancestors cached
     * for retainSubtree() are stale then, not only the owner's.
     */
    private static int $lazyJoins = 0;

    private function __construct()
    {
    }

    public static function beginRender(): void
    {
        self::$pass++;
    }

    public static function retain(Component $component): void
    {
        $state = self::$states[$component] ?? null;
        if ($state !== null) {
            $state->seen = self::$pass;
        }
    }

    /** @param Closure(): Element $render */
    public static function render(Component $component, Closure $render): Element
    {
        self::enter($component);
        try {
            $element = $render();
            $component->rendered();

            return $element;
        } finally {
            array_pop(self::$renderStack);
        }
    }

    /**
     * Starts rendering a component: records it for this pass and as a child
     * of the component rendering it, then boots, sets up and mounts it on
     * first use. The caller must call leave() once it rendered.
     */
    public static function enter(Component $component): void
    {
        $states = self::$states ??= new WeakMap();
        $state = $states[$component] ?? null;
        $created = $state === null;
        if ($state === null) {
            $state = new ComponentLifecycleState();
            $state->sequence = ++self::$sequence;
            $states[$component] = $state;
        }
        if (!$state->queued && (!$state->attached || !$state->resumed)) {
            self::queue($component, $state);
        }

        $state->seen = self::$pass;
        $parent = self::$renderStack === [] ? null : self::$renderStack[count(self::$renderStack) - 1];
        if ($parent !== null && $parent !== $component) {
            self::addChild($parent, $component, $state);
        }
        $hotKey = $created && ComponentStatePreserver::restoring()
            ? self::hotKey($parent === $component ? null : $parent, $component)
            : null;
        if (self::$captures !== []) {
            $capture = count(self::$captures) - 1;
            if (self::$captures[$capture]['depth'] === count(self::$renderStack)) {
                self::$captures[$capture]['components'][] = $component;
            }
        }
        self::$renderStack[] = $component;
        if ($state->mounted && $state->setup && $state->booted) {
            return;
        }
        try {
            if (!$state->booted) {
                $component->boot();
                $state->booted = true;
            }
            if (!$state->setup) {
                $component->__pamSetup();
                $state->setup = true;
            }
            if (!$state->mounted) {
                if ($hotKey !== null) {
                    // Like Fast Refresh: mount() and effects run again, on the preserved state.
                    ComponentStatePreserver::restore($component, $hotKey);
                }
                $component->mount();
                $state->mounted = true;
            }
        } catch (\Throwable $error) {
            $states[$component] = $state;
            array_pop(self::$renderStack);
            if (!$state->mounted) {
                // A mount() that threw never unmounts: release what it owned
                // (subscriptions, listeners, timers) now, or every retried
                // render of the error boundary stacked another copy.
                try {
                    $component->__pamDisposeResources();
                } catch (\Throwable) {
                }
            }

            throw $error;
        }
    }

    /**
     * Position of a component in the tree: `Class#n` segments from the root,
     * `n` counting same-class siblings in render order. The same code renders
     * the same keys, so state survives a hot reload; a structural edit above
     * a component changes its key and it starts fresh.
     */
    private static function hotKey(?Component $parent, Component $component): ?string
    {
        $class = $component::class;
        if ($parent === null) {
            $index = self::$hotRoots[$class] = (self::$hotRoots[$class] ?? -1) + 1;
            $key = $class.'#'.$index;
        } else {
            $parentKey = self::$hotKeys[$parent] ?? null;
            if ($parentKey === null) {
                return null;
            }
            $index = -1;
            foreach (self::$children[$parent]->children ?? [] as $sibling) {
                if ($sibling::class === $class) {
                    $index++;
                }
                if ($sibling === $component) {
                    break;
                }
            }
            $key = $parentKey.'/'.$class.'#'.max(0, $index);
        }
        $keys = self::$hotKeys ??= new WeakMap();
        $keys[$component] = $key;

        return $key;
    }

    /**
     * Hot reload: records the `#[State]` of every mounted component under its
     * tree key (see hotKey()), right before the request shuts down.
     */
    public static function checkpointHotReload(): int
    {
        $states = self::$states;
        if ($states === null) {
            return ComponentStatePreserver::checkpoint([]);
        }
        $children = new WeakMap();
        foreach (self::$children ?? [] as $holder) {
            foreach ($holder->children as $child) {
                $children[$child] = true;
            }
        }
        $roots = [];
        foreach ($states as $component => $state) {
            if ($state->mounted && !isset($children[$component])) {
                $roots[$state->sequence] = $component;
            }
        }
        ksort($roots);
        $keyed = [];
        $visited = new WeakMap();
        $rootIndexes = [];
        foreach ($roots as $root) {
            $index = $rootIndexes[$root::class] = ($rootIndexes[$root::class] ?? -1) + 1;
            self::collectHotKeys($root, $root::class.'#'.$index, $keyed, $visited, 0);
        }

        return ComponentStatePreserver::checkpoint($keyed);
    }

    /**
     * @param array<string, Component> $keyed
     * @param WeakMap<Component, true> $visited
     */
    private static function collectHotKeys(
        Component $component,
        string $key,
        array &$keyed,
        WeakMap $visited,
        int $depth,
    ): void {
        if ($depth > 256 || isset($visited[$component])) {
            return;
        }
        $visited[$component] = true;
        $state = self::$states[$component] ?? null;
        if ($state === null || !$state->mounted) {
            return;
        }
        $keyed[$key] = $component;
        $indexes = [];
        foreach (self::$children[$component]->children ?? [] as $child) {
            $index = $indexes[$child::class] = ($indexes[$child::class] ?? -1) + 1;
            self::collectHotKeys($child, $key.'/'.$child::class.'#'.$index, $keyed, $visited, $depth + 1);
        }
    }

    /**
     * Components currently rendering, outermost first (the one being set up
     * is last).
     *
     * @return list<Component>
     */
    public static function ancestors(): array
    {
        return self::$renderStack;
    }

    public static function leave(): void
    {
        array_pop(self::$renderStack);
    }

    /** The component rendering now, if any. */
    public static function current(): ?Component
    {
        return self::$renderStack === [] ? null : self::$renderStack[count(self::$renderStack) - 1];
    }

    /**
     * Renders on behalf of $owner after its render() returned (the rows of a
     * lazy list, built when the encoder reaches them): components entered by
     * $render become children of $owner, like the ones it rendered itself.
     *
     * @template T
     * @param Closure(): T $render
     * @return array{0: T, 1: list<Component>} the result and the top-level components it rendered
     */
    public static function renderFor(?Component $owner, Closure $render): array
    {
        if ($owner === null) {
            return self::capture($render);
        }
        self::$renderStack[] = $owner;
        DependencyTracker::resume($owner);
        try {
            return self::capture($render);
        } finally {
            ++self::$lazyJoins;
            DependencyTracker::suspend($owner);
            array_pop(self::$renderStack);
        }
    }

    /**
     * Detaches components rendered for $owner by renderFor() that are no
     * longer shown (a lazy row left the materialized window): they and their
     * descendants unmount at the end of this pass even when $owner is reused.
     *
     * @param list<Component> $components
     */
    public static function release(?Component $owner, array $components): void
    {
        if ($components === []) {
            return;
        }
        ++self::$lazyJoins;
        $holder = $owner === null ? null : (self::$children[$owner] ?? null);
        if ($holder !== null) {
            $holder->children = array_values(array_filter(
                $holder->children,
                static fn (Component $child): bool => !in_array($child, $components, true),
            ));
            $holder->retained = null;
            $holder->walked = -1;
        }
        $pass = self::$pass;
        foreach ($components as $component) {
            $state = self::$states[$component] ?? null;
            if ($state !== null && $state->seen === $pass) {
                $state->seen = $pass - 1;
            }
            $childHolder = self::$children[$component] ?? null;
            if ($childHolder !== null) {
                foreach (self::descendantStates($childHolder, 0) as $descendant) {
                    if ($descendant->seen === $pass) {
                        $descendant->seen = $pass - 1;
                    }
                }
            }
        }
    }

    /**
     * Runs a render and returns its result with the top-level components it
     * rendered, so a caller can later reuse the result without rendering
     * (see adopt()).
     *
     * @template T
     * @param Closure(): T $render
     * @return array{0: T, 1: list<Component>}
     */
    public static function capture(Closure $render): array
    {
        self::$captures[] = ['depth' => count(self::$renderStack), 'components' => []];
        try {
            $result = $render();
        } catch (\Throwable $error) {
            array_pop(self::$captures);
            throw $error;
        }
        $capture = array_pop(self::$captures);

        return [$result, $capture['components']];
    }

    /**
     * Keeps components of a reused (frozen) render result mounted and records
     * them as children of the component rendering now.
     *
     * @param list<Component> $components
     */
    public static function adopt(array $components): void
    {
        $parent = self::$renderStack === [] ? null : self::$renderStack[count(self::$renderStack) - 1];
        foreach ($components as $component) {
            self::retain($component);
            PamPhpRegistry::retainScope($component);
            self::retainSubtree($component);
            if ($parent !== null && $parent !== $component) {
                self::addChild($parent, $component, self::$states[$component] ?? null);
            }
            if (self::$captures !== []) {
                $capture = count(self::$captures) - 1;
                if (self::$captures[$capture]['depth'] === count(self::$renderStack)) {
                    self::$captures[$capture]['components'][] = $component;
                }
            }
        }
    }

    /** Called when a component really renders (not reused), before its children render. */
    public static function beginComponentRender(Component $component): void
    {
        $children = self::$children ??= new WeakMap();
        $holder = $children[$component] ?? null;
        if ($holder === null) {
            $children[$component] = $holder = new ComponentLifecycleState();
        }
        $holder->children = [];
        $holder->render = ++self::$renders;
        $holder->walked = -1;
        $holder->retained = null;
        $state = self::$states[$component] ?? null;
        if ($state !== null) {
            $state->rendered = self::$pass;
        }
    }

    /** Render pass of the component's last real render (-1 before the first). */
    public static function renderedPass(Component $component): int
    {
        return (self::$states[$component] ?? null)?->rendered ?? -1;
    }

    /**
     * True when the component is part of this pass without having rendered
     * (it, or an ancestor, was reused): what it rendered last stays.
     */
    public static function retainedWithoutRender(Component $component): bool
    {
        $state = self::$states[$component] ?? null;

        return $state !== null && $state->seen === self::$pass && $state->rendered !== self::$pass;
    }

    private static function addChild(Component $parent, Component $component, ?ComponentLifecycleState $state): void
    {
        $children = self::$children ??= new WeakMap();
        $holder = $children[$parent] ?? null;
        if ($holder === null) {
            $children[$parent] = $holder = new ComponentLifecycleState();
        } elseif ($holder->patching) {
            return;
        }
        if ($state !== null && $holder->render !== 0) {
            if ($state->listedIn === $holder->render) {
                // Listed twice by one render (two builders, a builder and a
                // direct toElement(), ...): its element may sit in the tree
                // more than once, possibly as a copy (a positional slot next
                // to holes, a key), so it keeps no placement for that render.
                GranularRender::markAmbiguous($component, $parent, self::renderedPass($parent));
            }
            $state->listedIn = $holder->render;
        }
        $holder->children[] = $component;
        // A child joined after the subtree was walked (a lazy list row).
        $holder->retained = null;
        $holder->walked = -1;
    }

    /**
     * Child components of the component's last real render.
     *
     * @return list<Component>
     */
    public static function children(Component $component): array
    {
        return self::$children[$component]->children ?? [];
    }

    /**
     * Starts a granular update of $component (GranularRender): some of its
     * children render again while it keeps its last render, so they are not
     * listed twice. Returns false when it has no child list.
     */
    public static function beginPatch(Component $component): bool
    {
        $holder = self::$children[$component] ?? null;
        if ($holder === null) {
            return false;
        }
        $holder->patching = true;

        return true;
    }

    /**
     * Ends a granular update: the children it did not render again stay
     * mounted with their subtrees (as under a reused component); the ones it
     * rendered retained what they rendered themselves.
     *
     * @param list<Component> $rendered
     */
    public static function endPatch(Component $component, array $rendered, bool $retain): void
    {
        $holder = self::$children[$component] ?? null;
        if ($holder === null) {
            return;
        }
        $holder->patching = false;
        // Descendants changed: the flattened list is stale.
        $holder->retained = null;
        $holder->walked = -1;
        if (!$retain) {
            return;
        }
        $skip = [];
        foreach ($rendered as $child) {
            $skip[spl_object_id($child)] = true;
        }
        foreach ($holder->children as $child) {
            if (isset($skip[spl_object_id($child)])) {
                continue;
            }
            self::retain($child);
            self::retainSubtree($child);
        }
    }

    /**
     * Keeps every component rendered under a memoized (reused) component
     * mounted for this pass, recursively.
     */
    public static function retainSubtree(Component $component, int $depth = 0): void
    {
        $holder = self::$children[$component] ?? null;
        if ($holder === null || $depth > 256 || $holder->walked === self::$pass) {
            return;
        }
        $holder->walked = self::$pass;
        // Their compiled instances stay with them: the registry keeps the
        // instances of owners retained without rendering.
        $pass = self::$pass;
        if ($holder->retained === null || $holder->retainedJoins !== self::$lazyJoins) {
            $holder->retained = self::descendantStates($holder, $depth);
            $holder->retainedJoins = self::$lazyJoins;
        }
        foreach ($holder->retained as $state) {
            $state->seen = $pass;
        }
    }

    /** @return list<ComponentLifecycleState> */
    private static function descendantStates(ComponentLifecycleState $holder, int $depth): array
    {
        $states = [];
        foreach ($holder->children as $child) {
            $state = self::$states[$child] ?? null;
            if ($state !== null) {
                $states[] = $state;
            }
            $childHolder = self::$children[$child] ?? null;
            if ($childHolder !== null && $depth + 1 <= 256) {
                array_push($states, ...self::descendantStates($childHolder, $depth + 1));
            }
        }

        return $states;
    }

    /**
     * Marks mounted components whose own state changed outside the tracked
     * paths (direct property writes from callbacks) dirty, with ancestors,
     * so memoized parents re-render down to them.
     */
    public static function detectChanges(): void
    {
        $states = self::$states;
        if ($states === null) {
            return;
        }
        foreach ($states as $component => $state) {
            // Marking an already dirty component is a no-op: skip its snapshot.
            if ($state->mounted && !DependencyTracker::isDirty($component) && $component->__pamStateChanged()) {
                DependencyTracker::markDirty($component);
            }
        }
    }

    public static function finishRender(): void
    {
        $states = self::$states;

        if ($states === null) {
            return;
        }

        foreach ($states as $component => $state) {
            if (!$state->mounted || $state->seen === self::$pass) {
                continue;
            }
            if ($state->resumed) {
                $component->paused();
            }
            try {
                $component->unmount();
            } finally {
                $component->__pamDisposeResources();
            }
            if ($component->__pamSetupStale()) {
                // setup() created subscriptions that unmount released: run it again on remount.
                $state->setup = false;
            }
            $state->mounted = false;
            $state->attached = false;
            $state->resumed = false;
            $states[$component] = $state;
        }
    }

    /**
     * Attaches, resumes and runs the effects of the components this pass
     * rendered, in creation order. Only components that still need one of
     * those (new, remounted or paused ones, and those with effects) are
     * queued, so a frame does not visit every mounted component.
     */
    public static function commit(): void
    {
        $states = self::$states;

        if ($states === null) {
            return;
        }

        $visited = [];
        do {
            if (!self::$queueSorted) {
                ksort(self::$commitQueue);
                self::$queueSorted = true;
            }
            $more = false;
            foreach (self::$commitQueue as $sequence => $reference) {
                if (isset($visited[$sequence])) {
                    continue;
                }
                $visited[$sequence] = true;
                $component = $reference->get();
                $state = $component === null ? null : ($states[$component] ?? null);
                if ($state === null || $state->sequence !== $sequence) {
                    unset(self::$commitQueue[$sequence]);
                    continue;
                }
                if (!$state->mounted || $state->seen !== self::$pass) {
                    continue;
                }
                if (!$state->attached) {
                    $component->attached();
                    $state->attached = true;
                    $component->__pamMounted();
                }
                if (self::$appState !== AppState::Background && !$state->resumed) {
                    $component->__pamResumeResources();
                    $component->resumed();
                    $state->resumed = true;
                }
                $component->__pamRunEffects();
                if ($state->resumed && !Component::__pamHasEffects($component)) {
                    unset(self::$commitQueue[$sequence]);
                    $state->queued = false;
                }
            }
            // Components entered by the hooks above join this commit, as
            // they would have been visited by a live iteration.
            foreach (self::$commitQueue as $sequence => $_) {
                if (!isset($visited[$sequence])) {
                    $more = true;
                    break;
                }
            }
        } while ($more);
    }

    private static function queue(Component $component, ComponentLifecycleState $state): void
    {
        $state->queued = true;
        $last = array_key_last(self::$commitQueue);
        if ($last !== null && $last > $state->sequence) {
            self::$queueSorted = false;
        }
        self::$commitQueue[$state->sequence] = \WeakReference::create($component);
    }

    /**
     * `paused()`/`resumed()` follow the foreground: only Background pauses a
     * component. Inactive means transient system UI (permission prompt, picker,
     * share sheet, biometric dialog) is drawn over the still-visible app, so
     * components stay resumed and observe it through `inactive()`/`activated()`.
     */
    /** Foreground state last delivered to components. */
    public static function currentAppState(): AppState
    {
        return self::$appState;
    }

    public static function appState(AppState $appState): void
    {
        $previous = self::$appState;

        if ($appState === $previous) {
            return;
        }
        self::$appState = $appState;
        $states = self::$states;

        if ($states === null) {
            return;
        }

        foreach ($states as $component => $state) {
            if (!$state->mounted || !$state->attached) {
                continue;
            }
            if ($appState === AppState::Background) {
                if ($state->resumed) {
                    $component->__pamSuspendResources();
                    $component->paused();
                    $state->resumed = false;
                    $state->inactive = false;
                }
            } elseif (!$state->resumed) {
                $component->__pamResumeResources();
                $component->resumed();
                $state->resumed = true;
                $state->inactive = false;
            } elseif ($appState === AppState::Inactive) {
                $component->inactive();
                $state->inactive = true;
            } elseif ($state->inactive) {
                $component->activated();
                $state->inactive = false;
            }
            $states[$component] = $state;
        }
    }

    public static function forget(Component $component): void
    {
        $states = self::$states;
        $state = $states[$component] ?? null;

        if ($state === null) {
            return;
        }
        if ($state->resumed) {
            $component->paused();
        }
        try {
            if ($state->mounted) {
                $component->unmount();
            }
        } finally {
            $component->__pamDisposeResources();
            $component->__pamCleanup();
            DependencyTracker::forget($component);
        }
        unset($states[$component]);
    }

    public static function shutdown(): void
    {
        $states = self::$states;

        if ($states !== null) {
            foreach ($states as $component => $state) {
                if ($state->resumed) {
                    $component->paused();
                }
                try {
                    if ($state->mounted) {
                        $component->unmount();
                    }
                } finally {
                    $component->__pamDisposeResources();
                    $component->__pamCleanup();
                    DependencyTracker::forget($component);
                    $component->__pamRelease();
                }
            }
        }

        self::$states = null;
        self::$children = null;
        self::$hotKeys = null;
        self::$hotRoots = [];
        ComponentStatePreserver::reset();
        self::$commitQueue = [];
        self::$queueSorted = true;
        self::$renderStack = [];
        self::$captures = [];
        self::$pass = 0;
        self::$appState = AppState::Active;
        DependencyTracker::reset();
        GranularRender::reset();
    }
}
