<?php

declare(strict_types=1);

namespace App;

use Pam\Native\Animation\ScrollDriver;
use Pam\Native\Component;
use Pam\Native\Element;
use Pam\Native\Style;
use Pam\Native\UI\Column;
use Pam\Native\UI\FlatList;
use Pam\Native\UI\SafeAreaView;
use Pam\Native\UI\Screen;
use Pam\Native\UI\Text;
use Pam\Native\Worklets\Worklet;
use Pam\Native\Worklets\WorkletTarget;

/**
 * Probe for board #1067 (not for main): the same 10,000-row list under a
 * 56 dp header that is static (`plain`), follows the list on the UI thread
 * (`driven`, ScrollDriver) or is recomputed by PHP from every scroll event
 * (`php`, the pre-#1067 way). Fade 1 -> 0.2 and lift 0 -> -40 dp over
 * 4000 dp, so every scroll step of the benchmark changes the header.
 */
final class ScrollHeaderBench extends Component
{
    private float $offset = 0.0;

    /** @var list<string>|null */
    private ?array $rows = null;

    public function __construct(private readonly string $mode)
    {
    }

    public function render(): Element
    {
        $this->rows ??= array_map(static fn (int $row): string => "Header bench row #{$row}", range(1, 10_000));
        $progress = min(1.0, max(0.0, $this->offset / 4000.0));
        $header = Column::make(Text::make('Inbox')->key('header-title')->style(new Style(fontSize: 20, textColor: 0xFFFFFFFF)))
            ->key('header')
            ->style(new Style(
                height: 56,
                padding: 12,
                backgroundColor: 0xFF0F172A,
                opacity: $this->mode === 'php' ? 1.0 - 0.8 * $progress : null,
                translationY: $this->mode === 'php' ? -40.0 * $progress : null,
            ));
        if ($this->mode === 'driven') {
            $header = $header->scrollDriven(ScrollDriver::of('header-feed')
                ->drive(WorkletTarget::Opacity, Worklet::input()->interpolate(0, 4000, 1, 0.2)->clamp(0.2, 1))
                ->drive(WorkletTarget::TranslationY, Worklet::input()->interpolate(0, 4000, 0, -40)->clamp(-40, 0)));
        }
        $list = FlatList::make($this->rows)
            ->key('header-list')
            ->accessibilityLabel('benchmark-header-list')
            ->rowHeight(48)
            ->prefetch(12)
            ->nativeRef('header-feed')
            ->style(new Style(flexGrow: 1));
        if ($this->mode === 'php') {
            $list = $list->onScroll(function (mixed $offset): void {
                $this->offset = (float) $offset;
            });
        }

        return Screen::make(SafeAreaView::make(Column::make(
            BenchmarkScenarios::back(),
            $header,
            $list,
        )->style(new Style(flexGrow: 1, gap: 8, backgroundColor: 0xFFFFFFFF)))->style(new Style(flexGrow: 1)));
    }
}
