<?php

declare(strict_types=1);

// The showcase screens the Android macrobenchmark drives must commit a patch
// for each state change: `propertyPatches` presses the lab counter 30 times
// and reads PamNative.decode/mount from the trace, `phpStateStream` and
// `phpStateStreamBare` wait for the stream to finish. A screen that never renders again (a route closure
// returning an element is built once per route entry) left both metrics at 0.
// Runs in its own process: it boots the real showcase app (index.php, with
// the vendor directory `composer install --working-dir=examples/showcase`
// creates).

use Pam\Native\Internal\Runtime;
use Pam\Native\ModuleResultStatus;
use Pam\Native\Routing\Navigation;

$showcase = dirname(__DIR__, 3).'/examples/showcase';
if (!is_file($showcase.'/vendor/autoload.php')) {
    fwrite(STDERR, "Run `composer install --working-dir=examples/showcase` first.\n");
    exit(1);
}

$stateDirectory = sys_get_temp_dir().'/pam-showcase-screens-'.bin2hex(random_bytes(8));
if (!mkdir($stateDirectory, 0700, true)) throw new RuntimeException('Cannot isolate the showcase state.');
putenv('PAM_NATIVE_STATE_DIR='.$stateDirectory);
register_shutdown_function(static function () use ($stateDirectory): void {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($stateDirectory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($stateDirectory);
});

/** @var list<string> $committed */
$committed = [];
/** @var list<array{int, string, string}> $nativeCalls */
$nativeCalls = [];

function pam_native_commit(string $frame): bool
{
    $GLOBALS['committed'][] = $frame;

    return true;
}

function pam_native_call(int $requestId, string $module, string $method, string $payload): void
{
    $GLOBALS['nativeCalls'][] = [$requestId, $module, $method];
}

/** Trace sections the SDK opened (`+name`) and closed (`-`); see Runtime::phase(). */
$traced = [];
$tracing = false;

function pam_native_trace_begin(string $section): bool
{
    if ($GLOBALS['tracing']) {
        $GLOBALS['traced'][] = '+'.$section;
    }

    return $GLOBALS['tracing'];
}

function pam_native_trace_end(): void
{
    $GLOBALS['traced'][] = '-';
}

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, $message."\n");
        exit(1);
    }
};

/**
 * The node and event of the handler declared in $class whose source contains
 * $needle (element wrappers that decode payloads are looked through).
 *
 * @return array{int, int}
 */
$handler = static function (string $class, string $needle): array {
    foreach ((new ReflectionProperty(Runtime::class, 'eventCallbacks'))->getValue() as $key => $callback) {
        $closures = [$callback];
        while (($closure = array_pop($closures)) !== null) {
            $function = new ReflectionFunction($closure);
            if ($function->getClosureScopeClass()?->getName() === $class) {
                $lines = file((string) $function->getFileName()) ?: [];
                $source = implode('', array_slice(
                    $lines,
                    $function->getStartLine() - 1,
                    $function->getEndLine() - $function->getStartLine() + 1,
                ));
                if (str_contains($source, $needle)) {
                    [$node, $event] = explode(':', (string) $key);

                    return [(int) $node, (int) $event];
                }
            }
            foreach ($function->getClosureUsedVariables() as $variable) {
                if ($variable instanceof Closure) $closures[] = $variable;
            }
        }
    }
    throw new RuntimeException("No mounted handler of {$class} contains {$needle}.");
};

require $showcase.'/index.php';

// propertyPatches: the lab ("home") counter.
Navigation::push('home');
Runtime::render();
[$counterNode, $counterEvent] = $handler('App\Showcase', '$this->count++');
for ($press = 1; $press <= 30; $press++) {
    $before = count($committed);
    Runtime::dispatchEvent($counterNode, $counterEvent, '');
    $frames = array_slice($committed, $before);
    $assert(
        count($frames) === 1 && str_contains($frames[0], "Patch #{$press}"),
        "Press {$press} of the lab counter must commit one patch with \"Patch #{$press}\" (".count($frames).' committed).',
    );
}

// phpStateStream (and phpStateStreamBare): one patch per 8 ms timer until
// the 5 s stream is done.
Navigation::push('stream');
Runtime::render();
/** @return array{int, string} the ticks and the last frame */
$stream = static function (string $start) use ($handler, $assert): array {
    [$startNode, $startEvent] = $handler('App\BenchmarkStream', $start);
    $GLOBALS['nativeCalls'] = [];
    Runtime::dispatchEvent($startNode, $startEvent, '');
    $ticks = 0;
    $done = false;
    $frames = [];
    while (!$done && ($call = array_shift($GLOBALS['nativeCalls'])) !== null) {
        $assert($call[1] === 'timers', "The stream may only call the timers module, not {$call[1]}.");
        // A bare tick takes well under 1 ms here: the cap only stops a stream that never ends.
        $assert(++$ticks <= 200_000, 'The 5 s stream must finish (it runs an 8 ms timer).');
        $before = count($GLOBALS['committed']);
        Runtime::dispatchModuleResult($call[0], ModuleResultStatus::Success->value, '');
        $frames = array_slice($GLOBALS['committed'], $before);
        $assert(count($frames) === 1, "Stream tick {$ticks} must commit one patch (".count($frames).' committed).');
        $done = str_contains($frames[0], 'benchmark-stream-done');
    }
    $assert($done, 'The stream must end on the benchmark-stream-done label the benchmark waits for.');
    // The last tick re-arms before its callback runs, and the callback cancels it.
    $assert(
        array_column($GLOBALS['nativeCalls'], 2) === ['after', 'cancel'],
        'A finished stream must cancel its timer and arm no other.',
    );

    return [$ticks, $frames[0]];
};

// Outside a trace capture the bridge answers false: nothing is closed either.
[$ticks, $end] = $stream('$this->start(false)');
$assert($traced === [], 'No trace section may be opened or closed without a capture.');
[$bareTicks, $bareEnd] = $stream('$this->start(true)');
// The list stays mounted through a stream: the last patch only changes the
// status. A bare stream takes it off the screen, so its last patch mounts the
// rows again (the next iteration's setup waits for benchmark-stream-list).
$assert(!str_contains($end, 'Virtualized native row #1'), 'A stream must keep the list mounted.');
$assert(
    str_contains($bareEnd, 'Virtualized native row #1'),
    'A bare stream must take the list off the screen and mount it again when done.',
);

// During a capture each render pass of a tick opens its phases in order and
// closes each one before the next (the bridge nests them in PamNative.php.flush).
$tracing = true;
[$startNode, $startEvent] = $handler('App\BenchmarkStream', '$this->start(true)');
$GLOBALS['nativeCalls'] = [];
Runtime::dispatchEvent($startNode, $startEvent, '');
$traced = [];
$call = array_shift($GLOBALS['nativeCalls']);
Runtime::dispatchModuleResult($call[0], ModuleResultStatus::Success->value, '');
$tracing = false;
$assert(
    $traced === [
        '+PamNative.php.detect', '-',
        '+PamNative.php.render', '-',
        '+PamNative.php.theme', '-', // the showcase has an app theme
        '+PamNative.php.encode', '-',
    ],
    'A traced tick must open and close detect, render, theme and encode in order: '.implode(' ', $traced),
);

// chatStream: one patch per 8 ms timer, each carrying the message it adds,
// until the 5 s stream is done; the newest message is in the last one.
Navigation::push('chat-stream');
Runtime::render();
[$chatNode, $chatEvent] = $handler('App\BenchmarkChat', '$this->start()');
$nativeCalls = [];
Runtime::dispatchEvent($chatNode, $chatEvent, '');
$messages = 0;
$largestPatch = 0;
$chatDone = false;
while (!$chatDone && ($call = array_shift($nativeCalls)) !== null) {
    $assert($call[1] === 'timers', "The chat may only call the timers module, not {$call[1]}.");
    $assert(++$messages <= 200_000, 'The 5 s chat stream must finish (it runs an 8 ms timer).');
    $before = count($committed);
    Runtime::dispatchModuleResult($call[0], ModuleResultStatus::Success->value, '');
    $frames = array_slice($committed, $before);
    $assert(count($frames) === 1, "Chat tick {$messages} must commit one patch (".count($frames).' committed).');
    $id = 40 + $messages;
    $assert(str_contains($frames[0], "#{$id} "), "Chat tick {$messages} must mount message #{$id}.");
    $largestPatch = max($largestPatch, strlen($frames[0]));
    $chatDone = str_contains($frames[0], 'benchmark-chat-done');
}
$assert($chatDone, 'The chat stream must end on the benchmark-chat-done label the benchmark waits for.');
$assert(array_column($nativeCalls, 2) === ['after', 'cancel'], 'A finished chat stream must cancel its timer and arm no other.');
$assert(str_contains($frames[0], "Done: {$messages} messages"), 'The chat must report the messages it received.');
// A message joins a windowed list as one keyed row: the patch must not grow
// with the history (the whole list re-sent every 8 ms is what this guards).
$assert($largestPatch < 4_096, "A chat tick must patch one row, not the list ({$largestPatch} bytes).");

echo "Showcase benchmark screens: 30 counter patches, {$ticks} stream patches, {$bareTicks} bare stream patches, {$messages} chat patches (largest {$largestPatch} bytes).\n";
