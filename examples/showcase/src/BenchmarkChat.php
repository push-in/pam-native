<?php

declare(strict_types=1);

namespace App;

use Pam\Native\Align;
use Pam\Native\Component;
use Pam\Native\Element;
use Pam\Native\Style;
use Pam\Native\System\Timers;
use Pam\Native\UI\Button;
use Pam\Native\UI\Column;
use Pam\Native\UI\Row;
use Pam\Native\UI\SafeAreaView;
use Pam\Native\UI\Screen;
use Pam\Native\UI\Text;
use Pam\Native\UI\View;
use Pam\Native\UI\VirtualizedList;

/**
 * The `chatStream` screen of `benchmarks/mobile/contract.json`
 * (`benchmarks/baseline/android/contract` draws it with Jetpack Compose).
 * A chat receiving messages from PHP: every 8 ms for 5 s a new message joins
 * an inverted list of keyed bubbles (newest first, resting on the newest
 * one), the timeline pattern of docs/complete-app.md.
 */
final class BenchmarkChat extends Component
{
    /** contract.json chatStream.updateIntervalMs */
    private const UPDATE_INTERVAL_MS = 8;

    /** contract.json chatStream.durationMs */
    private const STREAM_DURATION_MS = 5_000;

    /** contract.json chatStream.items: the history the chat opens with. */
    private const HISTORY = 40;

    /** Bubbles of one, two and three lines on a phone, in turn. */
    private const TEXTS = [
        'On my way.',
        'The build finished, the store upload is next. I will post the link here.',
        'Can you check the second screen? The list keeps its place when new rows arrive, and the keyboard no longer covers the field after the last change.',
        'Sounds good!',
    ];

    private int $received = 0;
    private bool $streaming = false;
    private bool $streamed = false;

    /** @var list<array{id: int, text: string}>|null newest first */
    private ?array $messages = null;

    public function render(): Element
    {
        $this->messages ??= self::history();
        $status = $this->streamed
            ? "Done: {$this->received} messages"
            : "Received {$this->received}";

        return Screen::make(
            SafeAreaView::make(Column::make(
                Row::make(
                    BenchmarkScenarios::back(),
                    Button::make('Start')
                        ->key('chat-start')
                        ->accessibilityLabel('benchmark-chat-start')
                        ->style(new Style(flexGrow: 1))
                        ->onPress(fn () => $this->start()),
                )->key('chat-actions')->style(new Style(height: 52, gap: 12)),
                Text::make($status)
                    ->key('chat-status')
                    ->accessibilityLabel($this->streamed ? 'benchmark-chat-done' : 'benchmark-chat-status')
                    ->style(new Style(height: 32, fontSize: 17)),
                VirtualizedList::of(
                    $this->messages,
                    static fn (array $message): Element => self::bubble($message['id'], $message['text']),
                )
                    ->key('chat-list')
                    ->accessibilityLabel('benchmark-chat-list')
                    ->inverted()
                    ->estimatedRowHeight(56)
                    ->style(new Style(flexGrow: 1)),
            )->style(new Style(flexGrow: 1, padding: 16, gap: 8, backgroundColor: 0xFFFFFFFF)))
                ->style(new Style(flexGrow: 1, backgroundColor: 0xFFFFFFFF)),
        );
    }

    /**
     * One message every 8 ms for 5 s, on a re-armed one-shot timer (as in
     * {@see BenchmarkStream}). Each run starts again from the same history.
     */
    private function start(): void
    {
        if ($this->streaming) {
            return;
        }
        $this->streaming = true;
        $this->streamed = false;
        $this->received = 0;
        $this->messages = self::history();
        $started = hrtime(true);
        $tick = function () use (&$tick, $started): void {
            $elapsedMs = (hrtime(true) - $started) / 1_000_000;
            $this->received++;
            $id = self::HISTORY + $this->received;
            array_unshift($this->messages, ['id' => $id, 'text' => self::text($id)]);
            if ($elapsedMs >= self::STREAM_DURATION_MS) {
                $this->streaming = false;
                $this->streamed = true;

                return;
            }
            Timers::timeout(self::UPDATE_INTERVAL_MS, $tick);
        };
        Timers::timeout(self::UPDATE_INTERVAL_MS, $tick);
    }

    /** @return list<array{id: int, text: string}> */
    private static function history(): array
    {
        $messages = [];
        for ($id = self::HISTORY; $id >= 1; $id--) {
            $messages[] = ['id' => $id, 'text' => self::text($id)];
        }

        return $messages;
    }

    private static function text(int $id): string
    {
        return "#{$id} ".self::TEXTS[$id % \count(self::TEXTS)];
    }

    /** Odd messages are received (left, grey), even ones sent (right, blue). */
    private static function bubble(int $id, string $text): Element
    {
        $sent = $id % 2 === 0;

        return Column::make(
            View::make(
                Text::make($text)
                    ->key('text')
                    ->style(new Style(fontSize: 16, lineHeight: 21, textColor: $sent ? 0xFFFFFFFF : 0xFF0F172A)),
            )
                ->key('bubble')
                ->style(new Style(
                    maxWidthPercent: 80,
                    paddingHorizontal: 12,
                    paddingVertical: 8,
                    borderRadius: 16,
                    alignSelf: $sent ? Align::End : Align::Start,
                    backgroundColor: $sent ? 0xFF2563EB : 0xFFE2E8F0,
                )),
        )
            ->key((string) $id)
            ->style(new Style(paddingVertical: 4));
    }
}
