<?php

declare(strict_types=1);

/*
 * The native tree encoder (android/app/src/main/cpp/pam_tree_encoder.cpp,
 * registered by the Android and iOS bridges) must write exactly the bytes
 * the PHP TreeEncoder writes: the same full frames, the same patches in the
 * same operation order, the same callbacks and the same errors. Run through
 * scripts/native-encoder-test.sh, which loads the encoder as a host
 * extension; skipped when the functions are not available.
 */

use Pam\Native\Element;
use Pam\Native\Internal\BinaryValue;
use Pam\Native\Internal\CompiledTemplateNode;
use Pam\Native\Internal\ScopedStyleCompiler;
use Pam\Native\Internal\TemplateCompiler;
use Pam\Native\Internal\TemplateRenderer;
use Pam\Native\Internal\TreeEncoder;
use Pam\Native\PropKey;
use Pam\Native\Style;
use Pam\Native\UI\Column;
use Pam\Native\UI\Image;
use Pam\Native\UI\NativeList;
use Pam\Native\UI\Pressable;
use Pam\Native\UI\Row;
use Pam\Native\UI\ScrollView;
use Pam\Native\UI\Text;
use Pam\Native\UI\View;
use Pam\Native\UI\VirtualizedList;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Pam\\Native\\';
    if (str_starts_with($class, $prefix)) {
        $path = __DIR__.'/../src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($path)) {
            require $path;
        }
    }
});

if (!function_exists('pam_native_encoder_create')) {
    echo "NATIVE_ENCODER_EQUIVALENCE skipped (no native encoder)\n";

    return;
}

$failures = 0;
$checks = 0;
$fail = static function (string $message) use (&$failures): void {
    $failures++;
    fwrite(STDERR, "FAIL {$message}\n");
};

/** @param list<Element> $frames */
/**
 * Encodes $root with both encoders and compares frame, flag, callbacks and
 * committed nodes. Returns the elapsed [php, native] nanoseconds.
 *
 * @return array{0: int, 1: int}
 */
$check = static function (string $name, TreeEncoder $php, TreeEncoder $native, Element $root) use (&$checks, $fail): array {
    $phpError = $nativeError = null;
    $a = $b = null;
    $started = hrtime(true);
    try {
        $a = $php->encode($root);
    } catch (Throwable $error) {
        $phpError = $error::class.': '.$error->getMessage();
    }
    $phpTime = hrtime(true) - $started;
    $started = hrtime(true);
    try {
        $b = $native->encode($root);
    } catch (Throwable $error) {
        $nativeError = $error::class.': '.$error->getMessage();
    }
    $nativeTime = hrtime(true) - $started;
    $checks++;
    if ($phpError !== null || $nativeError !== null) {
        if ($phpError !== $nativeError) {
            $fail("{$name}: error PHP=[{$phpError}] native=[{$nativeError}]");
        }
        // A failed frame leaves both encoders without a valid commit.
        $php->forceFullFrame();
        $native->forceFullFrame();

        return [$phpTime, $nativeTime];
    }
    if ($a['frame'] !== $b['frame']) {
        $fail(sprintf(
            '%s: frame differs (PHP %s bytes, native %s bytes, full %s/%s)',
            $name,
            $a['frame'] === null ? 'null' : strlen($a['frame']),
            $b['frame'] === null ? 'null' : strlen($b['frame']),
            var_export($a['full'], true),
            var_export($b['full'], true),
        ));
    }
    if ($a['full'] !== $b['full']) {
        $fail("{$name}: full flag differs");
    }
    $ka = array_keys($a['callbacks']);
    $kb = array_keys($b['callbacks']);
    sort($ka);
    sort($kb);
    if ($ka !== $kb) {
        $fail("{$name}: callback keys differ");
    } else {
        foreach ($a['callbacks'] as $key => $callback) {
            if ($b['callbacks'][$key] !== $callback) {
                $fail("{$name}: callback {$key} differs");
                break;
            }
        }
    }
    $na = array_map(static fn ($n) => [$n->id, $n->parent, $n->index, $n->kind, $n->properties], $php->frameNodes());
    $nb = array_map(static fn ($n) => [$n->id, $n->parent, $n->index, $n->kind, $n->properties], $native->frameNodes());
    if ($na !== $nb) {
        $fail("{$name}: frameNodes differ");
    }

    return [$phpTime, $nativeTime];
};

/** @param list<Element> $frames */
$compare = static function (string $name, array $frames) use ($check): array {
    $php = new TreeEncoder(false);
    $native = new TreeEncoder(true);
    $timing = ['php' => 0, 'native' => 0];
    foreach ($frames as $index => $root) {
        [$p, $n] = $check("{$name}#{$index}", $php, $native, $root);
        $timing['php'] += $p;
        $timing['native'] += $n;
    }

    return $timing;
};

// --- Deterministic fixtures -------------------------------------------------

/** Sets a raw property (Element::withProperty is protected). */
$with = static fn (Element $element, PropKey $key, mixed $value): Element
    => (fn () => $this->withProperty($key, $value))->call($element);

$lcg = static function (int &$state): int {
    $state = ($state * 1103515245 + 12345) % 2147483648;

    return $state;
};

$row = static function (int $i, int $liked = -1): Element {
    return match ($i % 3) {
        0 => Column::make(
            Text::make("Item {$i}")->style(new Style(fontSize: 16, fontWeight: 700)),
            Text::make("Subtitle for item {$i} ✓ ação")->style(new Style(fontSize: 13)),
        )->style(new Style(height: 64, paddingHorizontal: 16, backgroundColor: $i === $liked ? 0xFFFFE4E6 : 0xFFFFFFFF))->key((string) $i),
        1 => Row::make(
            View::make(Text::make('I'.($i % 10)))->style(new Style(width: 48, height: 48, borderRadius: 24.5)),
            Column::make(Text::make("Item {$i}"), Text::make("Subtitle {$i}")),
            Text::make((string) ($i % 100)),
        )->style(new Style(height: 72, opacity: 0.75))->key((string) $i),
        default => Pressable::make(Text::make("Card {$i}"))
            ->onPress(static fn () => null)
            ->accessibilityLabel("card-{$i}")
            ->key((string) $i),
    };
};

$listFrames = [];
$rows = [];
for ($i = 0; $i < 3000; $i++) {
    $rows[] = $row($i);
}
$listFrames[] = VirtualizedList::make(...$rows)->toElement();
$listFrames[] = VirtualizedList::make(...array_map(static fn ($i) => $row($i, 4), range(0, 2999)))->toElement();
$listFrames[] = VirtualizedList::make(...array_reverse(array_slice($rows, 0, 2000)))->toElement();
$listFrames[] = VirtualizedList::make(...array_slice($rows, 500, 1500), ...array_slice($rows, 0, 10))->toElement();
$listFrames[] = $listFrames[3];
$timing = $compare('list', $listFrames);

// Random trees: keyed/unkeyed children, DOM ids, holes, events, mixed value
// types, nested scroll views with refresh props, moved and dropped subtrees.
$state = 42;
$pool = [];
$random = static function (int $depth) use (&$random, &$state, $lcg, &$pool, $with): Element {
    $pick = $lcg($state) % 9;
    if ($depth <= 0 || $pick < 3) {
        $text = Text::make('t'.($lcg($state) % 50).($pick === 0 ? ' — ñ 日本' : ''));
        if ($pick === 1) {
            $text = $text->style(new Style(fontSize: 12 + $lcg($state) % 6, textColor: 0xFF000000 | ($lcg($state) % 0xFFFFFF)));
        }

        return $text;
    }
    $children = [];
    $count = $lcg($state) % 6;
    for ($c = 0; $c < $count; $c++) {
        if ($pool !== [] && $lcg($state) % 7 === 0) {
            $children[] = $pool[$lcg($state) % count($pool)];
            continue;
        }
        $child = $random($depth - 1);
        $mode = $lcg($state) % 5;
        if ($mode === 0) {
            $child = $child->key('k'.($lcg($state) % 12));
        } elseif ($mode === 1) {
            $child = $child->id('d'.($lcg($state) % 30));
        }
        $children[] = $lcg($state) % 11 === 0 ? null : $child;
    }
    $element = match ($pick) {
        3 => Column::make(...$children),
        4 => Row::make(...$children)->style(new Style(gap: ($lcg($state) % 40) / 4)),
        5 => Pressable::make(Column::make(...$children))->onPress(static fn () => null),
        6 => ScrollView::make(Column::make(...$children))->refreshing($lcg($state) % 2 === 0)->onRefresh(static fn () => null),
        7 => $with(
            Image::make('https://example.com/'.($lcg($state) % 9).'.png'),
            PropKey::Value,
            new BinaryValue(str_repeat("\x00\xFF", $lcg($state) % 4)),
        ),
        default => $with(Column::make(...$children), PropKey::Opacity, ($lcg($state) % 100) / 100),
    };
    if ($lcg($state) % 5 === 0) {
        $pool[] = $element;
        if (count($pool) > 24) {
            array_shift($pool);
        }
    }

    return $element;
};
$fuzzFrames = [];
for ($f = 0; $f < 400; $f++) {
    $fuzzFrames[] = Column::make(...array_map(static fn () => $random(4), range(0, 4)))->toElement();
}
$fuzzTiming = $compare('fuzz', $fuzzFrames);

// Errors: identity collisions and invalid values fail identically.
$compare('errors', [
    Column::make(Text::make('a')->key('same'), Text::make('b')->key('same'))->toElement(),
    Column::make(Text::make('a')->id('dup'), Row::make(Text::make('b')->id('dup')))->toElement(),
    Column::make(Text::make("bad \xC3\x28 utf8"))->toElement(),
    Column::make($with(View::make(), PropKey::Opacity, INF))->toElement(),
    Column::make(Text::make('ok'))->toElement(),
]);

// Template-rendered elements carry pre-encoded properties.
$templateFrames = [];
$template = TemplateCompiler::compile(
    '<Column class="card"><Text class="title">Hello</Text><Text style="font-size: 14px; color: #333">World</Text></Column>',
);
$styled = new CompiledTemplateNode(
    kind: $template->kind,
    name: $template->name,
    attributes: [
        ...$template->attributes,
        '__pamStyles' => json_encode(
            ScopedStyleCompiler::compile('.card { padding: 12px; background-color: #fafafa } .title { font-size: 20px; font-weight: 700 }', 'equivalence.pam'),
            JSON_THROW_ON_ERROR,
        ),
    ],
    source: $template->source,
    line: $template->line,
    column: $template->column,
    value: $template->value,
);
$styled->children = $template->children;
$prebuilt = 0;
for ($i = 0; $i < 6; $i++) {
    $element = TemplateRenderer::render($styled, null, []);
    $walk = static function (Element $element) use (&$walk, &$prebuilt): void {
        if ($element->encodedProperties !== null) {
            $prebuilt++;
        }
        foreach ($element->children as $child) {
            $walk($child);
        }
    };
    $walk($element);
    $templateFrames[] = Column::make($element, Text::make("frame {$i}"))->toElement();
}
$compare('template', $templateFrames);

// Windowed lists: placeholders, window growth, pruning, initial index,
// horizontal and short lists, sticky and full-span rows.
$windowList = static function (int $count, array $options = []) use ($row): Element {
    $rows = [];
    for ($i = 0; $i < $count; $i++) {
        $rows[] = $row($i);
    }
    if ($count > 300) {
        $rows[300] = Column::make(Text::make('Pinned'))->key('pinned')->stickyHeader();
    }
    $rows[0] = Column::make(Text::make('Header'))->key('header')->fullSpan();
    $list = VirtualizedList::make(...$rows)->estimatedRowHeight(64);
    if (isset($options['initial'])) {
        $list = $list->initialScrollIndex($options['initial']);
    }
    if ($options['horizontal'] ?? false) {
        $list = $list->horizontal();
    }

    return Column::make(Text::make('Title'), $list)->toElement();
};
$listIds = static function (TreeEncoder $encoder): array {
    $nodes = $encoder->frameNodes();
    $list = null;
    foreach ($nodes as $node) {
        if ($node->kind === \Pam\Native\NodeKind::VirtualList->value) {
            $list = $node;
        }
    }
    if ($list === null) {
        return [0, []];
    }
    $rows = array_values(array_filter($nodes, static fn ($n) => $n->parent === $list->id));
    usort($rows, static fn ($a, $b) => $a->index <=> $b->index);

    return [$list->id, array_map(static fn ($n) => $n->id, $rows)];
};
$wp = new TreeEncoder(false);
$wn = new TreeEncoder(true);
$big = $windowList(1000);
$check('window#full', $wp, $wn, $big);
foreach ([[500, 510], [505, 507], [20, 25], [990, 999], [700, 700], [120, 160]] as $step => [$from, $to]) {
    [$listId, $rowIds] = $listIds($wp);
    // Rows inside placeholder runs are reported by row index; materialized
    // rows (the head) also by node id.
    $grewPhp = $from < 40
        ? $wp->extendWindow($listId, $rowIds[$from], $rowIds[$to])
        : $wp->extendWindowRows($listId, $from, $to);
    $grewNative = $from < 40
        ? $wn->extendWindow($listId, $rowIds[$from], $rowIds[$to])
        : $wn->extendWindowRows($listId, $from, $to);
    $checks++;
    if ($grewPhp !== $grewNative) {
        $fail("window#extend{$step}: PHP=".var_export($grewPhp, true).' native='.var_export($grewNative, true));
    }
    $check("window#grown{$step}", $wp, $wn, $big);
}
$checks++;
if (
    $wp->extendWindow(987_654_321, 1, 2) !== $wn->extendWindow(987_654_321, 1, 2)
    || $wp->extendWindowRows(987_654_321, 1, 2) !== $wn->extendWindowRows(987_654_321, 1, 2)
) {
    $fail('window#unknown-list');
}
$check('window#rebuilt', $wp, $wn, $windowList(1000));
$check('window#filtered', $wp, $wn, $windowList(150));
$check('window#short', $wp, $wn, $windowList(90));
$check('window#gone', $wp, $wn, Column::make(Text::make('Title'))->toElement());
$check('window#back', $wp, $wn, $windowList(1000));
$check('window#horizontal', $wp, $wn, $windowList(1000, ['horizontal' => true]));
$check('window#initial', $wp, $wn, $windowList(5000, ['initial' => 3000]));
[$listId, $rowIds] = $listIds($wp);
$wp->extendWindowRows($listId, 4000, 4010);
$wn->extendWindowRows($listId, 4000, 4010);
$check('window#initial-grown', $wp, $wn, $windowList(5000, ['initial' => 3000]));

// Data-driven lists (VirtualizedList::of): built window, keyed placeholders,
// growth from placeholder ids, holes, short lists, filtering.
$lp = new TreeEncoder(false);
$ln = new TreeEncoder(true);
$lazy = static fn (array $items) => Column::make(
    Text::make('Lazy'),
    VirtualizedList::of(
        $items,
        static fn (int $item, int $index) => $item % 97 === 13 ? null : $row($item),
        static fn (int $item): string => "lazy-{$item}",
    )->estimatedRowHeight(64),
)->toElement();
$lazyAll = $lazy(range(0, 4_999));
$check('lazy#full', $lp, $ln, $lazyAll);
foreach ([[2_000, 2_010], [2_003, 2_006], [4_990, 4_999], [100, 140]] as $step => [$from, $to]) {
    [$listId, $rowIds] = $listIds($lp);
    $grewPhp = $lp->extendWindowRows($listId, $from, $to);
    $grewNative = $ln->extendWindowRows($listId, $from, $to);
    $checks++;
    if ($grewPhp !== $grewNative) {
        $fail("lazy#extend{$step}");
    }
    $check("lazy#grown{$step}", $lp, $ln, $lazyAll);
}
// The list shrinks below grown window ranges: the native encoder clips them
// to the rows left, down to a range of a single row (#702).
$lazyShrink = new TreeEncoder(false);
$lazyShrinkNative = new TreeEncoder(true);
$check('lazy#shrink-full', $lazyShrink, $lazyShrinkNative, $lazyAll);
[$listId] = $listIds($lazyShrink);
foreach ([[4_990, 4_999], [2_000, 2_010]] as [$from, $to]) {
    $lazyShrink->extendWindowRows($listId, $from, $to);
    $lazyShrinkNative->extendWindowRows($listId, $from, $to);
}
foreach ([4_999, 4_992, 4_927, 4_926, 2_075, 1_937, 1_936, 97] as $count) {
    $check("lazy#shrink{$count}", $lazyShrink, $lazyShrinkNative, $lazy(range(0, $count - 1)));
}
$check('lazy#filtered', $lp, $ln, $lazy(array_values(array_filter(range(0, 4_999), static fn (int $i): bool => $i % 3 === 0))));
$check('lazy#short', $lp, $ln, $lazy(range(0, 60)));
$check('lazy#duplicate-keys', $lp, $ln, Column::make(VirtualizedList::of([1, 1], static fn (int $i) => Text::make((string) $i), static fn (int $i) => (string) $i))->toElement());

// windowSize lists: the PHP ListWindow plans the rows (both encoders ask it),
// placeholders are sized like their rows, no runs. The window is shared, so
// each step encodes a fresh root with both encoders.
$sp = new TreeEncoder(false);
$sn = new TreeEncoder(true);
$sized = static fn (int $count): Element => Column::make(
    Text::make('Sized'),
    VirtualizedList::make(...array_map(static fn (int $i): Element => $row($i), range(0, $count - 1)))
        ->key('sized')
        ->estimatedRowHeight(120)
        ->windowSize(3),
)->toElement();
$check('sized#full', $sp, $sn, $sized(60));
foreach ([[20, 24], [21, 25], [50, 54], [0, 3]] as $step => [$from, $to]) {
    [$listId] = $listIds($sp);
    $moved = $sn->extendWindowRows($listId, $from, $to);
    $sp->extendWindowRows($listId, $from, $to); // same window: already moved
    $check("sized#moved{$step}", $sp, $sn, $sized(60));
    $checks++;
    if ($moved !== ($step !== 1)) {
        $fail("sized#extend{$step}: moved=".var_export($moved, true));
    }
}
$check('sized#shorter', $sp, $sn, $sized(30));

// TextScalePolicy caps Text/Input font scale in both encoders.
\Pam\Native\TextScalePolicy::set(1.6, 1.3, 20.0);
$tp = new TreeEncoder(false);
$tn = new TreeEncoder(true);
$check('scale#capped', $tp, $tn, Column::make(
    Text::make('Body'),
    Text::make('Title')->__pamWithProperties([\Pam\Native\PropKey::FontSize->value => 28.0]),
    Text::make('Own')->maxFontSizeMultiplier(2.0),
    Text::make('Fixed')->allowFontScaling(false),
)->toElement());
\Pam\Native\TextScalePolicy::reset();
$check('scale#reset', $tp, $tn, Column::make(Text::make('Body'), Text::make('Title')->__pamWithProperties([\Pam\Native\PropKey::FontSize->value => 28.0]))->toElement());

// Large values (kSharedValueBytes and up) are encoded once per PHP string
// and shared between frames: the same string again, a new string with the
// same bytes, a changed string, one string as text and as binary bytes in
// the same frame, a small property changing next to a large one, a large
// value leaving and coming back, invalid UTF-8, template-encoded values and
// a reused packed NativeList.
$large = str_repeat('Large é value ', 400);
$sameBytes = substr($large.'.', 0, -1);
$changed = str_replace('value', 'VALUE', $large);
$invalid = $large."\xC3\x28";
$bytes = new BinaryValue($large);
$sharedFrame = static fn (string $text, float $opacity = 1.0, bool $withBinary = true): Element => Column::make(
    Text::make($text)->key('large-text'),
    Text::make($text)->key('large-text-twice'),
    $withBinary
        ? $with(View::make()->key('large-binary'), PropKey::AnimationKeyframes, $bytes)->style(new Style(opacity: $opacity))
        : View::make()->key('large-binary')->style(new Style(opacity: $opacity)),
    Text::make('small')->key('small'),
)->toElement();
$compare('shared-values', [
    $sharedFrame($large),
    $sharedFrame($large),
    $sharedFrame($large, 0.5),
    $sharedFrame($sameBytes, 0.5),
    $sharedFrame($changed, 0.5),
    $sharedFrame($large, 0.5, false),
    $sharedFrame($large, 0.25),
    $sharedFrame('short'),
    $sharedFrame($large),
]);
$sp2 = new TreeEncoder(false);
$sn2 = new TreeEncoder(true);
foreach ([$large, $invalid, $large, $changed, $invalid, $changed] as $index => $text) {
    $check("shared-values-errors#{$index}", $sp2, $sn2, $sharedFrame($text));
}
$largeTemplate = TemplateCompiler::compile('<Column class="card"><Text class="title">'.htmlspecialchars($large).'</Text></Column>');
$largeStyled = new CompiledTemplateNode(
    kind: $largeTemplate->kind,
    name: $largeTemplate->name,
    attributes: [
        ...$largeTemplate->attributes,
        '__pamStyles' => json_encode(
            ScopedStyleCompiler::compile('.card { padding: 12px } .title { font-size: 20px }', 'equivalence.pam'),
            JSON_THROW_ON_ERROR,
        ),
    ],
    source: $largeTemplate->source,
    line: $largeTemplate->line,
    column: $largeTemplate->column,
    value: $largeTemplate->value,
);
$largeStyled->children = $largeTemplate->children;
$templateLarge = [];
$largePrebuilt = 0;
for ($i = 0; $i < 4; $i++) {
    $element = TemplateRenderer::render($largeStyled, null, []);
    $encodedLarge = null;
    foreach ($element->children as $child) {
        foreach ($child->encodedProperties[1] ?? [] as $value) {
            if (strlen($value) >= 4096) {
                $largePrebuilt++;
                $encodedLarge = $value;
            }
        }
    }
    // The same PHP string as a pre-encoded value and as a text value.
    $templateLarge[] = Column::make($element, Text::make("frame {$i}"), Text::make($encodedLarge ?? ''))->toElement();
}
$checks++;
if ($largePrebuilt !== 4) {
    $fail("shared-values-template: {$largePrebuilt} pre-encoded large values, expected 4");
}
$compare('shared-values-template', $templateLarge);
$packedRows = array_map(static fn (int $i): string => "Packed row #{$i}", range(1, 2_000));
$packedFrame = static fn (int $update, array $rows) => Column::make(
    Text::make("Update {$update}")->key('status'),
    NativeList::make($rows)->key('packed')->rowHeight(48),
)->toElement();
$movedRows = $packedRows;
$movedRows[0] = 'Moved row';
$compare('shared-values-packed-list', [
    $packedFrame(0, $packedRows),
    $packedFrame(1, $packedRows),
    $packedFrame(2, $packedRows),
    $packedFrame(3, $movedRows),
    $packedFrame(4, $packedRows),
]);

// Removed nodes leave the native identity maps too (same ids when back).
$pruneNative = new TreeEncoder(true);
$pruneNative->encode($windowList(90));
$pruneNative->encode($windowList(5));
$back = $pruneNative->encode($windowList(90))['frame'];
$prunePhp = new TreeEncoder(false);
$prunePhp->encode($windowList(90));
$prunePhp->encode($windowList(5));
$checks++;
if ($back !== $prunePhp->encode($windowList(90))['frame']) {
    $fail('prune#back');
}

// Subtree reuse (#702): a memoized element (reusable, as a component that
// did not render again) under the same path is written from its cached
// subtree, and a subtree the last frame emitted is skipped by the patch.
// Covers a sibling changing next to it, a move to another index and parent
// path, leaving and coming back, callbacks inside it, a DOM identity
// colliding with a node inside a skipped subtree, a recovered full frame, a
// window that moves inside it and a changed TextScalePolicy.
$memoRows = static function (int $count, string $prefix): Element {
    $rows = [];
    for ($i = 0; $i < $count; $i++) {
        $rows[] = Row::make(Text::make("{$prefix} {$i}"), Text::make("00:0{$i}"))->key("{$prefix}{$i}");
    }
    $element = Column::make(...$rows)->toElement();
    $element->__pamMarkReusable();

    return $element;
};
$laps = $memoRows(600, 'Lap');
$pressed = Pressable::make(Text::make('Reset'))->onPress(static fn () => null)->toElement();
$pressed->__pamMarkReusable();
$domTarget = Column::make(Text::make('Inside')->domWithIdentity('n4242'), Text::make('Other'))->toElement();
$domTarget->__pamMarkReusable();
$clock = static fn (int $tick): Element => Text::make(sprintf('%.2f', $tick / 100))->key('clock')->toElement();
$memoFrames = [];
for ($tick = 0; $tick < 30; $tick++) {
    $memoFrames[] = Column::make($clock($tick), $laps, $pressed)->toElement();
}
$memoFrames[] = Column::make($laps, $clock(30), $pressed)->toElement();
$memoFrames[] = Column::make($clock(31), View::make($laps), $pressed)->toElement();
$memoFrames[] = Column::make($clock(32), $pressed)->toElement();
$memoFrames[] = Column::make($clock(33), $laps, $pressed)->toElement();
$memoFrames[] = Column::make($clock(34), $laps, $laps)->toElement();
$memoFrames[] = Column::make($clock(35), $laps)->toElement();
$memoFrames[] = Column::make($clock(36), $domTarget)->toElement();
$memoFrames[] = Column::make($clock(37), $domTarget, Text::make('Outside')->domWithIdentity('n4242'))->toElement();
$memoFrames[] = Column::make($clock(38), $domTarget)->toElement();
$memoFrames[] = Column::make($clock(39), $domTarget, $laps)->toElement();
$memoTiming = $compare('memo', $memoFrames);

// A keyed memoized subtree keeps its path when its index changes: only its
// root moves.
$keyedLaps = Column::make(Text::make('Keyed'), Text::make('Laps'))->key('laps')->toElement();
$keyedLaps->__pamMarkReusable();
$compare('memo-keyed', [
    Column::make($clock(0), $keyedLaps)->toElement(),
    Column::make($keyedLaps, $clock(1))->toElement(),
    Column::make($clock(2), Text::make('Between'), $keyedLaps)->toElement(),
]);

// After a recovered full frame no subtree counts as emitted: a cached one
// reserves its ids again, so a later DOM identity collides at its own path.
$fp = new TreeEncoder(false);
$fn = new TreeEncoder(true);
$check('memo-forced#0', $fp, $fn, Column::make($clock(0), $domTarget)->toElement());
$fp->forceFullFrame();
$fn->forceFullFrame();
$check('memo-forced#collision', $fp, $fn, Column::make($clock(1), $domTarget, Text::make('Outside')->domWithIdentity('n4242'))->toElement());
$check('memo-forced#1', $fp, $fn, Column::make($clock(2), $domTarget)->toElement());

// Cost follows what changed: one changed Text next to 1,800 unchanged
// nodes costs about what it costs next to none (a full walk is ~1,000x).
$tickCost = static function (Element $still) use ($clock): float {
    $encoder = new TreeEncoder(true);
    $encoder->encode(Column::make($clock(0), $still)->toElement());
    $best = INF;
    for ($tick = 1; $tick <= 200; $tick++) {
        $root = Column::make($clock($tick), $still)->toElement();
        $started = hrtime(true);
        $encoder->encode($root);
        $best = min($best, (float) (hrtime(true) - $started));
    }

    return $best;
};
$small = Text::make('Still')->toElement();
$small->__pamMarkReusable();
$smallCost = $tickCost($small);
$largeCost = $tickCost($laps);
$checks++;
if ($largeCost > 25 * max($smallCost, 1_000.0)) {
    $fail(sprintf('memo-cost: %.0f us per tick next to 1,800 unchanged nodes, %.0f us next to one', $largeCost / 1e3, $smallCost / 1e3));
}

// A failed frame, then a full frame from the cache.
$mp = new TreeEncoder(false);
$mn = new TreeEncoder(true);
$check('memo-full#0', $mp, $mn, Column::make($clock(0), $laps)->toElement());
$check('memo-full#collision', $mp, $mn, Column::make($clock(1), $laps, Text::make('x')->domWithIdentity('n4242'), Text::make('y')->domWithIdentity('n4242'))->toElement());
$check('memo-full#1', $mp, $mn, Column::make($clock(2), $laps)->toElement());
$mp->forceFullFrame();
$mn->forceFullFrame();
$check('memo-full#forced', $mp, $mn, Column::make($clock(3), $laps)->toElement());
$check('memo-full#after', $mp, $mn, Column::make($clock(4), $laps)->toElement());

// A windowed list inside a memoized subtree follows its window.
$memoList = Column::make(VirtualizedList::make(...array_map(
    static fn (int $i): Element => Row::make(Text::make("Row {$i}"))->key("row{$i}")->toElement(),
    range(0, 999),
)))->toElement();
$memoList->__pamMarkReusable();
$lwp = new TreeEncoder(false);
$lwn = new TreeEncoder(true);
$check('memo-window#full', $lwp, $lwn, Column::make($clock(0), $memoList)->toElement());
$check('memo-window#tick', $lwp, $lwn, Column::make($clock(1), $memoList)->toElement());
[$memoListId] = $listIds($lwp);
$checks++;
if ($lwp->extendWindowRows($memoListId, 500, 510) !== $lwn->extendWindowRows($memoListId, 500, 510)) {
    $fail('memo-window#extend');
}
$check('memo-window#grown', $lwp, $lwn, Column::make($clock(2), $memoList)->toElement());
$check('memo-window#steady', $lwp, $lwn, Column::make($clock(3), $memoList)->toElement());

// The same elements under a changed TextScalePolicy get the new caps.
$scaled = Column::make(Text::make('Body'), Text::make('Title')->__pamWithProperties([\Pam\Native\PropKey::FontSize->value => 28.0]))->toElement();
$scaled->__pamMarkReusable();
$sp2 = new TreeEncoder(false);
$sn2 = new TreeEncoder(true);
$check('memo-scale#plain', $sp2, $sn2, Column::make($clock(0), $scaled)->toElement());
\Pam\Native\TextScalePolicy::set(1.6, 1.3, 20.0);
$check('memo-scale#capped', $sp2, $sn2, Column::make($clock(1), $scaled)->toElement());
$check('memo-scale#steady', $sp2, $sn2, Column::make($clock(2), $scaled)->toElement());
\Pam\Native\TextScalePolicy::reset();
$check('memo-scale#reset', $sp2, $sn2, Column::make($clock(3), $scaled)->toElement());

printf(
    "NATIVE_ENCODER_EQUIVALENCE %s checks=%d failures=%d prebuilt=%d memo: php=%.1fms native=%.1fms list: php=%.1fms native=%.1fms (%.1fx) fuzz: php=%.1fms native=%.1fms\n",
    $failures === 0 ? 'OK' : 'FAILED',
    $checks,
    $failures,
    $prebuilt,
    $memoTiming['php'] / 1e6,
    $memoTiming['native'] / 1e6,
    $timing['php'] / 1e6,
    $timing['native'] / 1e6,
    $timing['php'] / max(1, $timing['native']),
    $fuzzTiming['php'] / 1e6,
    $fuzzTiming['native'] / 1e6,
);
exit($failures === 0 ? 0 : 1);
