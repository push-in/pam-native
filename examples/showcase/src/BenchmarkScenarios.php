<?php

declare(strict_types=1);

namespace App;

use Pam\Native\Element;
use Pam\Native\Routing\Navigation;
use Pam\Native\Style;
use Pam\Native\System\Timers;
use Pam\Native\UI\Button;
use Pam\Native\UI\Column;
use Pam\Native\UI\Image;
use Pam\Native\UI\NativeList;
use Pam\Native\UI\Row;
use Pam\Native\UI\SafeAreaView;
use Pam\Native\UI\Screen;
use Pam\Native\UI\Text;
use Pam\Native\UI\View;
use Pam\Native\UI\VirtualizedList;

/**
 * The `phpStateStream` and `listWithImages` screens of
 * `benchmarks/mobile/contract.json`. `benchmarks/baseline/android/contract`
 * draws the same screens with Jetpack Compose, so keep both in step.
 */
final class BenchmarkScenarios
{
    /** contract.json phpStateStream.updateIntervalMs */
    private const UPDATE_INTERVAL_MS = 8;

    /** contract.json phpStateStream.durationMs */
    private const STREAM_DURATION_MS = 5_000;

    /** contract.json listWithImages.photos */
    private const PHOTOS = 32;

    private int $updates = 0;
    private float $progress = 0.0;
    private bool $streaming = false;
    private bool $streamed = false;

    /** @var list<string>|null */
    private ?array $rows = null;

    public function stream(): Element
    {
        $status = $this->streamed
            ? "Done: {$this->updates} updates"
            : "Update {$this->updates}";

        return Screen::make(
            SafeAreaView::make(Column::make(
                Row::make(
                    $this->back(),
                    Button::make('Start')
                        ->key('stream-start')
                        ->accessibilityLabel('benchmark-stream-start')
                        ->style(new Style(flexGrow: 1))
                        ->onPress($this->start(...)),
                )->key('stream-actions')->style(new Style(height: 52, gap: 12)),
                Text::make($status)
                    ->key('stream-status')
                    ->accessibilityLabel($this->streamed ? 'benchmark-stream-done' : 'benchmark-stream-status')
                    ->style(new Style(height: 32, fontSize: 17)),
                Row::make(
                    View::make()
                        ->key('stream-progress-done')
                        ->style(new Style(flexGrow: $this->progress, backgroundColor: 0xFF22C55E)),
                    View::make()
                        ->key('stream-progress-left')
                        ->style(new Style(flexGrow: 1.0 - $this->progress)),
                )->key('stream-progress')->style(new Style(height: 8, backgroundColor: 0xFFE2E8F0)),
                NativeList::make($this->rows())
                    ->key('stream-list')
                    ->accessibilityLabel('benchmark-stream-list')
                    ->rowHeight(48)
                    ->prefetch(12)
                    ->style(new Style(flexGrow: 1)),
            )->style(new Style(flexGrow: 1, padding: 16, gap: 8, backgroundColor: 0xFFFFFFFF)))
                ->style(new Style(flexGrow: 1, backgroundColor: 0xFFFFFFFF)),
        );
    }

    public function images(): Element
    {
        return Screen::make(
            SafeAreaView::make(Column::make(
                Row::make(
                    $this->back(),
                    Text::make('10,000 rows with photos')
                        ->key('images-title')
                        ->style(new Style(flexGrow: 1, fontSize: 20)),
                )->key('images-actions')->style(new Style(height: 52, gap: 12)),
                VirtualizedList::of(
                    range(1, 10_000),
                    static fn (int $row): Element => Row::make(
                        Image::make(sprintf('asset://assets/photos/p%02d.jpg', ($row - 1) % self::PHOTOS + 1))
                            ->key('photo')
                            ->style(new Style(width: 56, height: 56, borderRadius: 8)),
                        Text::make("Photo row #{$row}")
                            ->key('label')
                            ->style(new Style(flexGrow: 1, fontSize: 16)),
                    )->style(new Style(height: 64, gap: 12, paddingVertical: 4)),
                    static fn (int $row): int => $row,
                )
                    ->key('images-list')
                    ->accessibilityLabel('benchmark-images-list')
                    ->rowHeight(64)
                    ->style(new Style(flexGrow: 1)),
            )->style(new Style(flexGrow: 1, padding: 16, gap: 8, backgroundColor: 0xFFFFFFFF)))
                ->style(new Style(flexGrow: 1, backgroundColor: 0xFFFFFFFF)),
        );
    }

    /**
     * One state change every 8 ms for 5 s. `Timers::every()` stops at 16 ms
     * (60 Hz), so the stream re-arms a one-shot timer, as an app that wants
     * 120 Hz has to.
     */
    private function start(): void
    {
        if ($this->streaming) {
            return;
        }
        $this->streaming = true;
        $this->streamed = false;
        $this->updates = 0;
        $this->progress = 0.0;
        $started = hrtime(true);
        $tick = function () use (&$tick, $started): void {
            $elapsedMs = (hrtime(true) - $started) / 1_000_000;
            $this->updates++;
            $this->progress = min(1.0, $elapsedMs / self::STREAM_DURATION_MS);
            if ($elapsedMs >= self::STREAM_DURATION_MS) {
                $this->streaming = false;
                $this->streamed = true;

                return;
            }
            Timers::timeout(self::UPDATE_INTERVAL_MS, $tick);
        };
        Timers::timeout(self::UPDATE_INTERVAL_MS, $tick);
    }

    /** @return list<string> */
    private function rows(): array
    {
        return $this->rows ??= array_map(
            static fn (int $index): string => "Virtualized native row #{$index}",
            range(1, 10_000),
        );
    }

    private function back(): Button
    {
        return Button::make('Back')
            ->key('back')
            ->accessibilityLabel('benchmark-back')
            ->style(new Style(width: 96))
            ->onPress(static function (): void {
                Navigation::back();
            });
    }
}
