<?php

declare(strict_types=1);

namespace App;

use Pam\Native\Element;
use Pam\Native\Routing\Navigation;
use Pam\Native\Style;
use Pam\Native\UI\Button;
use Pam\Native\UI\Column;
use Pam\Native\UI\Image;
use Pam\Native\UI\Row;
use Pam\Native\UI\SafeAreaView;
use Pam\Native\UI\Screen;
use Pam\Native\UI\Text;
use Pam\Native\UI\VirtualizedList;

/**
 * The `listWithImages` screen of `benchmarks/mobile/contract.json` (the
 * `phpStateStream` one is {@see BenchmarkStream}).
 * `benchmarks/baseline/android/contract` draws the same screens with Jetpack
 * Compose, so keep both in step.
 */
final class BenchmarkScenarios
{
    /** contract.json listWithImages.photos */
    private const PHOTOS = 32;

    public static function images(): Element
    {
        return Screen::make(
            SafeAreaView::make(Column::make(
                Row::make(
                    self::back(),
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

    public static function back(): Button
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
