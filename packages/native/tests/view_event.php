<?php

declare(strict_types=1);

use Pam\Native\EventKind;
use Pam\Native\Internal\Wire;
use Pam\Native\ModuleResultStatus;
use Pam\Native\Modules\NativeModuleResult;
use Pam\Native\UI\CustomView;
use Pam\Native\UI\ViewEvent;

$assertViewEvent = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

// What a native view emits (Kotlin/Swift WireMap.encode) is what Wire::map writes.
$viewEvent = ViewEvent::fromPayload(Wire::map([
    'event' => 2,
    'durationMs' => 1250.5,
    'message' => 'ready',
    'looping' => true,
    'frames' => 60,
]));
$assertViewEvent($viewEvent->values() === [
    'durationMs' => 1250.5,
    'event' => 2,
    'frames' => 60,
    'looping' => true,
    'message' => 'ready',
], 'A view event exposes every decoded value.');
$assertViewEvent($viewEvent->int('event') === 2, 'int() reads an integer.');
$assertViewEvent($viewEvent->float('durationMs') === 1250.5, 'float() reads a float.');
$assertViewEvent($viewEvent->float('frames') === 60.0, 'float() widens an integer.');
$assertViewEvent($viewEvent->string('message') === 'ready', 'string() reads a string.');
$assertViewEvent($viewEvent->bool('looping') === true, 'bool() reads a boolean.');
$assertViewEvent($viewEvent->has('event') && !$viewEvent->has('missing'), 'has() tells present keys from missing ones.');

// fromValues() builds the same event without a payload (plugin tests, relays).
$builtViewEvent = ViewEvent::fromValues(['event' => 2, 'durationMs' => 1250.5]);
$assertViewEvent($builtViewEvent->int('event') === 2 && $builtViewEvent->float('durationMs') === 1250.5, 'fromValues() reads like a decoded event.');

// A missing key or another type gives the default, never a cast.
$assertViewEvent($viewEvent->int('missing') === 0 && $viewEvent->int('missing', -1) === -1, 'A missing integer gives the default.');
$assertViewEvent($viewEvent->int('durationMs', 7) === 7, 'int() does not truncate a float.');
$assertViewEvent($viewEvent->int('message', 7) === 7 && $viewEvent->int('looping', 7) === 7, 'int() does not cast strings or booleans.');
$assertViewEvent($viewEvent->string('event', 'none') === 'none', 'string() does not cast an integer.');
$assertViewEvent($viewEvent->float('message', 1.5) === 1.5 && $viewEvent->float('looping', 1.5) === 1.5, 'float() does not cast strings or booleans.');
$assertViewEvent($viewEvent->bool('frames') === false && $viewEvent->bool('missing', true) === true, 'bool() does not cast an integer.');

// An empty emit (no values) is a valid event with nothing in it.
$emptyViewEvent = ViewEvent::fromPayload('');
$assertViewEvent($emptyViewEvent->values() === [] && $emptyViewEvent->string('message', 'x') === 'x', 'An empty payload decodes to no values.');
$assertViewEvent(ViewEvent::fromPayload(Wire::map([]))->values() === [], 'An encoded empty map decodes to no values.');

// Malformed payloads fail loudly instead of reaching the handler as partial values.
$validPayload = Wire::map(['event' => 1]);
foreach ([
    'truncated' => substr($validPayload, 0, -1),
    'trailing bytes' => $validPayload."\x00",
    'unknown tag' => "\x01\x00\x01\x00a\x09",
    'invalid UTF-8' => "\x01\x00\x01\x00a\x01\x01\x00\x00\x00\xff",
    'duplicate key' => "\x02\x00\x01\x00a\x04\x01\x01\x00a\x04\x00",
    'over one megabyte' => str_repeat("\x00", Wire::MAX_VALUE_BYTES + 1),
] as $case => $malformedPayload) {
    $rejected = false;
    try {
        ViewEvent::fromPayload($malformedPayload);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    $assertViewEvent($rejected, "A {$case} view payload is rejected.");
}

// onViewEvent() decodes before the handler runs; onNativeEvent() still gets the raw string.
$viewEventInbox = new class {
    public ?ViewEvent $event = null;
    public ?string $raw = null;

    public function received(): ?ViewEvent
    {
        return $this->event;
    }
};
$decodedView = CustomView::make('acme.player')->onViewEvent(static function (ViewEvent $event) use ($viewEventInbox): void {
    $viewEventInbox->event = $event;
});
$decodedHandler = $decodedView->events()[EventKind::Native->value] ?? null;
if (!$decodedHandler instanceof Closure) {
    throw new RuntimeException('onViewEvent() registers the native event handler.');
}
$decodedHandler(Wire::map(['event' => 3]));
$assertViewEvent($viewEventInbox->event?->int('event') === 3, 'onViewEvent() hands the decoded event to the handler.');

$viewEventInbox->event = null;
$rejectedBeforeHandler = false;
try {
    $decodedHandler("\x01\x00");
} catch (InvalidArgumentException) {
    $rejectedBeforeHandler = true;
}
$assertViewEvent($rejectedBeforeHandler && $viewEventInbox->received() === null, 'A malformed payload never reaches an onViewEvent() handler.');

$rawView = CustomView::make('acme.player')->onNativeEvent(static function (string $payload) use ($viewEventInbox): void {
    $viewEventInbox->raw = $payload;
});
$rawHandler = $rawView->events()[EventKind::Native->value] ?? null;
if (!$rawHandler instanceof Closure) {
    throw new RuntimeException('onNativeEvent() registers the native event handler.');
}
$rawHandler('raw');
$assertViewEvent($viewEventInbox->raw === 'raw', 'onNativeEvent() keeps passing the raw payload.');

// A module answer without values reads as an empty map instead of failing.
$assertViewEvent((new NativeModuleResult(ModuleResultStatus::Success, ''))->values() === [], 'An empty module answer has no values.');
$assertViewEvent(
    (new NativeModuleResult(ModuleResultStatus::Success, Wire::map(['created' => true])))->values() === ['created' => true],
    'A module answer decodes its values.',
);
