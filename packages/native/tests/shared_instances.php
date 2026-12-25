<?php

declare(strict_types=1);

use Pam\Native\App;
use Pam\Native\Component;
use Pam\Native\Element;
use Pam\Native\Internal\Runtime;
use Pam\Native\Internal\TreeEncoder;
use Pam\Native\ModuleResultStatus;
use Pam\Native\UI\Row;
use Pam\Native\UI\Screen;
use Pam\Native\UI\Text;
use Pam\Native\UI\View;

$assert ??= static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
if (!function_exists('pam_native_commit')) {
    function pam_native_commit(string $frame): bool
    {
        return true;
    }
}
Runtime::shutdown();
$sharedResult = static function (Closure $callback): void {
    $request = Runtime::call('test.shared', 'noop', '', static function () use ($callback): void {
        $callback();
    });
    Runtime::dispatchModuleResult($request, ModuleResultStatus::Success->value, '');
};
// Full frame and event wiring of a component's current tree, from a fresh encoder.
$sharedEncoding = static function (Component $root): array {
    $encoded = (new TreeEncoder())->encode($root->__pamRendered());

    return [$encoded['frame'], array_keys($encoded['callbacks'])];
};
// The tree a full render produces now.
$sharedReference = static function (Component $root) use ($sharedEncoding): array {
    Runtime::requestRender();

    return $sharedEncoding($root);
};

// One component instance used by its owner and by a component the owner
// renders (or moved between two of them while memoized): its changes reach
// every component holding its element, so none keeps a stale copy.
final class GranularSharedClock extends Component
{
    public int $count = 0;

    public function render(): Element
    {
        return Text::make('clock='.$this->count)->toElement();
    }
}

final class GranularSharedInner extends Component
{
    public function __construct(public GranularSharedClock $clock, public bool $asElement = false)
    {
    }

    public function render(): Element
    {
        return Row::make(Text::make('inner'), $this->asElement ? $this->clock->toElement() : $this->clock)->toElement();
    }
}

final class GranularSharedOwner extends Component
{
    public string $variant = 'nested';
    public bool $second = false;
    public GranularSharedClock $clock;
    public GranularSharedInner $inner;
    public GranularSharedInner $innerElement;
    public GranularSharedInner $other;

    public function __construct()
    {
        $this->clock = new GranularSharedClock();
        $this->inner = new GranularSharedInner($this->clock);
        $this->innerElement = new GranularSharedInner($this->clock, true);
        $this->other = new GranularSharedInner($this->clock);
    }

    public function render(): Element
    {
        return Screen::make(...match ($this->variant) {
            'nested' => [View::make($this->clock), $this->inner],
            'nested-first' => [$this->inner, View::make($this->clock)],
            'nested-element' => [View::make($this->clock), $this->innerElement],
            'nested-thrice' => [$this->inner, View::make($this->clock), Row::make($this->clock->toElement())],
            default => [Text::make('moved'), $this->second ? $this->other : $this->inner],
        })->toElement();
    }
}

foreach (['nested', 'nested-first', 'nested-element', 'nested-thrice', 'moved'] as $variant) {
    $shared = new GranularSharedOwner();
    $shared->variant = $variant;
    App::run($shared);
    if ($variant === 'moved') {
        // The clock rendered under $inner; $other reuses its render.
        $sharedResult(static function () use ($shared): void {
            $shared->second = true;
        });
    }
    $sharedResult(static function () use ($shared): void {
        $shared->clock->count++;
    });
    $assert(
        str_contains($sharedEncoding($shared)[0], 'clock=1') && !str_contains($sharedEncoding($shared)[0], 'clock=0'),
        "A component used in several places ({$variant}) must not keep a stale copy.",
    );
    $assert($sharedEncoding($shared) === $sharedReference($shared), "A component used in several places ({$variant}) must equal a full render.");
    Runtime::shutdown();
}

echo "SHARED_INSTANCES_OK nested nested-first nested-element nested-thrice moved\n";
