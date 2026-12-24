<?php

declare(strict_types=1);

// VirtualizedList::of() rows reused across renders (board #1095): a chat that
// receives one message builds one row, not the whole window, and every frame
// is the one a full rebuild sends.

use Pam\Native\App;
use Pam\Native\Component;
use Pam\Native\Element;
use Pam\Native\Internal\DependencyTracker;
use Pam\Native\Internal\LazyRows;
use Pam\Native\Internal\Runtime;
use Pam\Native\Internal\TreeEncoder;
use Pam\Native\ModuleResultStatus;
use Pam\Native\Signals\Signal;
use Pam\Native\Signals\Signals;
use Pam\Native\Theme;
use Pam\Native\UI\Column;
use Pam\Native\UI\Screen;
use Pam\Native\UI\Text;
use Pam\Native\UI\VirtualizedList;

Runtime::shutdown();
// Themed rows (the theme run.php set before; set here too when run alone):
// the encoders see the list's themed copy, which must keep reusing.
App::theme(Theme::pamLab());

final class RowReuseChat extends Component
{
    /** Row builder calls, all builders. */
    public static int $builds = 0;

    /** @var list<array{id: int, text: string}> newest first */
    public array $messages = [];

    /** static | bound | captured | indexed | signal | component | helper | callable */
    public string $builder = 'static';

    public string $suffix = '';

    /** Rows from a LazyRows without the reuse flag (as templates build them). */
    public bool $unflagged = false;

    public function __construct(private readonly Signal $tone)
    {
        for ($id = 30; $id >= 1; $id--) {
            $this->messages[] = ['id' => $id, 'text' => "message {$id}"];
        }
    }

    public function render(): Element
    {
        $suffix = $this->suffix;
        $tone = $this->tone;
        $row = match ($this->builder) {
            'static' => static function (array $message): Element {
                RowReuseChat::$builds++;

                return RowReuseChat::bubble($message);
            },
            'bound' => function (array $message): Element {
                self::$builds++;

                return self::bubble($message);
            },
            'captured' => static function (array $message) use ($suffix): Element {
                RowReuseChat::$builds++;

                return RowReuseChat::bubble($message, $suffix);
            },
            'indexed' => static function (array $message, int $index): Element {
                RowReuseChat::$builds++;

                return RowReuseChat::bubble($message, " at {$index}");
            },
            'signal' => static function (array $message) use ($tone): Element {
                RowReuseChat::$builds++;

                return RowReuseChat::bubble($message, ' '.$tone->value);
            },
            'component' => static function (array $message): Element {
                RowReuseChat::$builds++;

                return Column::make(new RowReuseBadge($message['id']))->key((string) $message['id'])->toElement();
            },
            // a plain fn declared where there is no $this, and a first-class
            // callable of a static method: both may read untracked state
            'helper' => self::helperBuilder(),
            'callable' => self::helperRow(...),
            default => throw new LogicException($this->builder),
        };

        if ($this->unflagged) {
            // The template path: LazyRows built without the reuse flag.
            $keys = array_map(static fn (array $message): string => (string) $message['id'], $this->messages);

            return Screen::make(VirtualizedList::__pamRows(new LazyRows($this->messages, $keys, $row))->inverted())->toElement();
        }

        return Screen::make(VirtualizedList::of($this->messages, $row)->inverted())->toElement();
    }

    /** Untracked state a row may read: a formatter, a locale. */
    public static string $format = '';

    private static function helperBuilder(): Closure
    {
        return fn (array $message): Element => self::helperRow($message);
    }

    /** @param array{id: int, text: string} $message */
    public static function helperRow(array $message): Element
    {
        self::$builds++;

        return self::bubble($message, self::$format);
    }

    /** @param array{id: int, text: string} $message */
    public static function bubble(array $message, string $suffix = ''): Element
    {
        return Column::make(Text::make($message['text'].$suffix)->key('text'))->key((string) $message['id'])->toElement();
    }

    public function receive(int $id): void
    {
        array_unshift($this->messages, ['id' => $id, 'text' => "message {$id}"]);
    }
}

final class RowReuseBadge extends Component
{
    public static int $unmounts = 0;

    public function __construct(public int $id = 0)
    {
    }

    public function render(): Element
    {
        return Text::make("badge {$this->id}")->toElement();
    }

    public function unmount(): void
    {
        self::$unmounts++;
    }
}

$reuseTone = Signals::signal('calm');
$reuseResult = static function (Closure $callback): void {
    $request = Runtime::call('test.reuse', 'noop', '', static function () use ($callback): void {
        $callback();
    });
    Runtime::dispatchModuleResult($request, ModuleResultStatus::Success->value, '');
};
$reuseFrameHas = static fn (string $text): bool => str_contains((string) Runtime::lastFrame(), $text);
/** Row builds of one state change. */
$reuseBuilds = static function (Closure $change) use ($reuseResult): int {
    $before = RowReuseChat::$builds;
    $reuseResult($change);

    return RowReuseChat::$builds - $before;
};

$chat = new RowReuseChat($reuseTone);
App::run($chat);
$assert(RowReuseChat::$builds === 30 && $reuseFrameHas('message 30'), 'The chat must build its 30 rows once at boot.');

// A received message builds that row only.
$assert(
    $reuseBuilds(static fn () => $chat->receive(31)) === 1 && $reuseFrameHas('message 31'),
    'A static row builder must build only the new row when a message arrives.',
);
// A state change outside the list reuses every row.
$assert($reuseBuilds(static fn () => $chat->suffix = 'unused') === 0, 'Rows whose inputs did not change must be reused.');
// An item that changed (same key) is built again, the others are reused.
$assert(
    $reuseBuilds(static function () use ($chat): void {
        $chat->messages[3] = ['id' => $chat->messages[3]['id'], 'text' => 'edited'];
    }) === 1 && $reuseFrameHas('edited'),
    'A row whose item changed must be built again, alone.',
);
// A closure bound to the component may read its state: never reused.
$assert(
    $reuseBuilds(static fn () => $chat->builder = 'bound') === 31
        && $reuseBuilds(static fn () => $chat->receive(32)) === 32,
    'A non-static row builder must build every row on every render.',
);
// Only a closure written `static` is reused: a plain fn without $this and a
// callable of a static method may read untracked state (a static property).
foreach (['helper', 'callable'] as $untracked) {
    $reuseBuilds(static fn () => $chat->builder = $untracked);
    $rows = count($chat->messages);
    $assert(
        $reuseBuilds(static function () use ($chat, $untracked): void {
            RowReuseChat::$format = ' (format 2)';
            $chat->suffix = "unused by {$untracked}";
        }) === $rows && $reuseFrameHas('message 1 (format 2)'),
        "A {$untracked} row builder that is not a static closure must build every row on every render.",
    );
    RowReuseChat::$format = '';
}
$reuseBuilds(static fn () => $chat->builder = 'static');
// Captured variables are part of the builder: a new value rebuilds every row.
$reuseBuilds(static fn () => $chat->builder = 'captured');
$assert(
    $reuseBuilds(static fn () => $chat->receive(33)) === 1
        && $reuseBuilds(static fn () => $chat->suffix = ' (read)') === 33
        && $reuseFrameHas('message 1 (read)'),
    'A builder whose captured variables changed must build every row again.',
);
// A builder that takes the index: rows whose index moved are built again.
$reuseBuilds(static fn () => $chat->builder = 'indexed');
$assert(
    $reuseBuilds(static fn () => $chat->receive(34)) === 34 && $reuseFrameHas('message 1 at 33'),
    'An index-reading builder must rebuild the rows a prepend moved.',
);
$assert(
    $reuseBuilds(static function () use ($chat): void {
        $chat->messages[] = ['id' => 0, 'text' => 'message 0'];
    }) === 1,
    'An index-reading builder must reuse the rows whose index did not move.',
);
// A row that reads tracked state (a signal) is not a function of its item.
$reuseBuilds(static fn () => $chat->builder = 'signal');
$assert(
    $reuseBuilds(static fn () => $chat->receive(35)) === 36,
    'Rows that read a signal must be built on every render.',
);
$assert(
    $reuseBuilds(static fn () => $reuseTone->value = 'loud') === 36 && $reuseFrameHas('message 1 loud'),
    'A signal read by the rows must update them.',
);
// A global invalidation (requestRender, a theme or window change) rebuilds.
$reuseBuilds(static fn () => $chat->builder = 'static');
// Template rows read their component's scope: a list without the reuse flag
// builds every row even with a static builder.
$reuseBuilds(static fn () => $chat->unflagged = true);
$assert(
    $reuseBuilds(static fn () => $chat->suffix = 'template') === 36,
    'A list built without the reuse flag (template rows) must build every row on every render.',
);
$reuseBuilds(static fn () => $chat->unflagged = false);
$before = RowReuseChat::$builds;
Runtime::requestRender();
$assert(RowReuseChat::$builds - $before === 36, 'requestRender() must build every row again.');
// The memoization switch turns reuse off too, for as long as it is off.
DependencyTracker::memoization(false);
$assert(
    $reuseBuilds(static fn () => $chat->receive(36)) === 37 && $reuseBuilds(static fn () => $chat->receive(37)) === 38,
    'Disabled memoization must build every row on every render.',
);
DependencyTracker::memoization(true);
// Rows that mount components are built on every render: their components
// stay mounted (joined to the owner again), none is left behind.
$reuseBuilds(static fn () => $chat->builder = 'component');
$assert(
    $reuseBuilds(static fn () => $chat->receive(38)) === 39
        && RowReuseBadge::$unmounts === 0 && $reuseFrameHas('badge 38')
        && str_contains((new TreeEncoder())->encode($chat->__pamRendered())['frame'], 'badge 1'),
    'Rows that mount components must be built again and keep their components mounted.',
);
$reuseBuilds(static fn () => $chat->builder = 'static');
// What was reused encodes like a full rebuild.
$reusedEncoding = (new TreeEncoder())->encode($chat->__pamRendered())['frame'];
Runtime::requestRender();
$assert(
    (new TreeEncoder())->encode($chat->__pamRendered())['frame'] === $reusedEncoding,
    'Reused rows must encode like rows built again.',
);
Runtime::shutdown();

// Every frame of a message stream is byte-identical with and without reuse
// (a bound builder is never reused and builds the same rows).
/** @return list<string> */
$reuseStream = static function (string $builder) use ($reuseResult, $reuseTone): array {
    $stream = new RowReuseChat($reuseTone);
    $stream->builder = $builder;
    App::run($stream);
    $frames = [(string) Runtime::lastFrame()];
    for ($id = 31; $id <= 90; $id++) {
        $reuseResult(static fn () => $stream->receive($id));
        $frames[] = (string) Runtime::lastFrame();
    }
    $reuseResult(static function () use ($stream): void {
        $stream->messages[10]['text'] = 'edited in place';
        array_splice($stream->messages, 20, 1);
    });
    $frames[] = (string) Runtime::lastFrame();
    Runtime::shutdown();

    return $frames;
};
$reusedFrames = $reuseStream('static');
$builtFrames = $reuseStream('bound');
$assert(
    count($reusedFrames) === 62 && $reusedFrames === $builtFrames,
    'A stream of messages must send the same frames with reused rows as with rows built again.',
);

echo "LAZY_ROW_REUSE_OK new-row-only unchanged edited bound unbound captured indexed signal unflagged epoch memo-off component equivalence stream\n";
