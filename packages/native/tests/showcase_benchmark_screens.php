<?php

declare(strict_types=1);

// The showcase screens the Android macrobenchmark drives must commit a patch
// for each state change: `propertyPatches` presses the lab counter 30 times
// and reads PamNative.decode/mount from the trace, `phpStateStream` waits for
// the stream to finish. A screen that never renders again (a route closure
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
/** @var list<array{int, string}> $nativeCalls */
$nativeCalls = [];

function pam_native_commit(string $frame): bool
{
    $GLOBALS['committed'][] = $frame;

    return true;
}

function pam_native_call(int $requestId, string $module, string $method, string $payload): void
{
    $GLOBALS['nativeCalls'][] = [$requestId, $module];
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

// phpStateStream: one patch per 8 ms timer until the 5 s stream is done.
Navigation::push('stream');
Runtime::render();
[$startNode, $startEvent] = $handler('App\BenchmarkStream', '$this->streaming');
$nativeCalls = [];
Runtime::dispatchEvent($startNode, $startEvent, '');
$ticks = 0;
$done = false;
while (!$done && ($call = array_shift($nativeCalls)) !== null) {
    $assert($call[1] === 'timers', "The stream may only call the timers module, not {$call[1]}.");
    $assert(++$ticks <= 5_000, 'The 5 s stream must finish (it re-arms an 8 ms timer).');
    $before = count($committed);
    Runtime::dispatchModuleResult($call[0], ModuleResultStatus::Success->value, '');
    $frames = array_slice($committed, $before);
    $assert(count($frames) === 1, "Stream tick {$ticks} must commit one patch (".count($frames).' committed).');
    $done = str_contains($frames[0], 'benchmark-stream-done');
}
$assert($done, 'The stream must end on the benchmark-stream-done label the benchmark waits for.');
$assert($nativeCalls === [], 'A finished stream must not arm another timer.');

echo "Showcase benchmark screens: 30 counter patches, {$ticks} stream patches.\n";
