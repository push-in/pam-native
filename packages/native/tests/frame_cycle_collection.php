<?php

declare(strict_types=1);

use Pam\Native\App;
use Pam\Native\Component;
use Pam\Native\Element;
use Pam\Native\Internal\Runtime;
use Pam\Native\ModuleResultStatus;
use Pam\Native\UI\Text;

// The frame-aligned cycle collector adapts its root budget: live data that
// comes back to the root buffer after every change (a copied list of tens of
// thousands of items) does not make it traverse the same state after every
// frame, and real cyclic garbage is still collected.
$assert ??= static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
if (!function_exists('pam_native_commit')) {
    function pam_native_commit(string $frame): bool
    {
        return true;
    }
}

final class FrameCycleCollectionScreen extends Component
{
    public int $tick = 0;

    public function render(): Element
    {
        return Text::make('tick '.$this->tick)->toElement();
    }
}

Runtime::shutdown();
$frameGcSetting = getenv('PAM_NATIVE_FRAME_GC');
$frameGcEnabled = gc_enabled();
gc_enable();
gc_collect_cycles();
putenv('PAM_NATIVE_FRAME_GC=10001');

$frameGcScreen = new FrameCycleCollectionScreen();
App::run($frameGcScreen);
$assert(!gc_enabled(), 'the runtime collects cycles between frames itself');
$assert(Runtime::cycleCollection() === ['enabled' => true, 'base' => 10_001, 'budget' => 10_001], 'the budget starts at the configured base');

// 15,000 live arrays: every tick copies the list and drops the copy, so all
// of them come back to the root buffer, as when a component changes a list
// the framework still holds from the last render.
$frameGcLive = [];
for ($index = 0; $index < 15_000; $index++) {
    $frameGcLive[] = ['id' => $index, 'text' => "message {$index}"];
}
$frameGcGarbage = 0;
$frameGcTick = static function () use ($frameGcScreen, &$frameGcLive, &$frameGcGarbage): void {
    $request = Runtime::call('test.frame-gc', 'noop', '', static function () use ($frameGcScreen, &$frameGcLive, &$frameGcGarbage): void {
        $copy = $frameGcLive;
        $copy[] = ['id' => -1, 'text' => 'new'];
        unset($copy);
        for ($cycle = 0; $cycle < $frameGcGarbage; $cycle++) {
            $node = new stdClass();
            $node->self = $node;
        }
        unset($node);
        $frameGcScreen->tick++;
    });
    Runtime::dispatchModuleResult($request, ModuleResultStatus::Success->value, '');
};

$runs = gc_status()['runs'];
$collected = gc_status()['collected'];
for ($tick = 0; $tick < 40; $tick++) {
    $frameGcTick();
}
$liveRuns = gc_status()['runs'] - $runs;
$budget = Runtime::cycleCollection()['budget'];
// A fixed budget would collect after each of the 40 frames, freeing nothing.
$assert($liveRuns === 1, "live roots above the base budget are traversed once, not after every frame ({$liveRuns} collections)");
$assert(gc_status()['collected'] === $collected, 'the live list was not garbage');
$assert($budget >= 15_000 + 10_001 && $budget <= 40_000, "an unproductive collection moves the budget to its roots plus the base ({$budget})");
$assert(gc_status()['roots'] < $budget, 'the live roots stay buffered under the new budget');

// Cyclic garbage on top: 1,000 self-referencing objects per frame are
// collected once the base budget of new roots is buffered, and that
// productive collection lowers the budget a step.
$frameGcGarbage = 1_000;
$runs = gc_status()['runs'];
$collected = gc_status()['collected'];
$maxRoots = 0;
for ($tick = 0; $tick < 30 && gc_status()['runs'] === $runs; $tick++) {
    $frameGcTick();
    $maxRoots = max($maxRoots, gc_status()['roots']);
}
$freed = gc_status()['collected'] - $collected;
$assert(gc_status()['runs'] - $runs === 1, 'cyclic garbage is still collected between frames');
$assert($tick <= 12, "after about the base budget of new roots ({$tick} frames)");
$assert($freed >= 10_000, "the collection freed the cycles ({$freed})");
$assert($maxRoots < $budget + 1_000, "the root buffer never grows past the budget by more than a frame ({$maxRoots})");
$lowered = Runtime::cycleCollection()['budget'];
$assert($lowered === $budget - intdiv(10_001, 4), "a productive collection lowers the budget a step ({$budget} -> {$lowered})");

// Garbage alone, with the live list gone: productive collections bring the
// budget back to the base and never below it.
$frameGcLive = [];
for ($tick = 0; $tick < 200; $tick++) {
    $frameGcTick();
}
$assert(Runtime::cycleCollection()['budget'] === 10_001, 'productive collections bring the budget back to the base');

Runtime::shutdown();
$assert(gc_enabled(), 'shutdown restores PHP\'s collector');
$assert(Runtime::cycleCollection()['enabled'] === false, 'shutdown stops the frame collector');

// The next boot starts from the base again; 0 keeps PHP's own scheduling.
App::run(new FrameCycleCollectionScreen());
$assert(Runtime::cycleCollection()['budget'] === 10_001, 'a new boot starts from the base budget');
Runtime::shutdown();
putenv('PAM_NATIVE_FRAME_GC=0');
App::run(new FrameCycleCollectionScreen());
$assert(gc_enabled() && Runtime::cycleCollection()['enabled'] === false, 'PAM_NATIVE_FRAME_GC=0 keeps PHP\'s own scheduling');
Runtime::shutdown();

putenv($frameGcSetting === false ? 'PAM_NATIVE_FRAME_GC' : 'PAM_NATIVE_FRAME_GC='.$frameGcSetting);
if (!$frameGcEnabled) {
    gc_disable();
}
unset($frameGcScreen, $frameGcLive, $frameGcTick);

echo "FRAME_CYCLE_COLLECTION_OK\n";
