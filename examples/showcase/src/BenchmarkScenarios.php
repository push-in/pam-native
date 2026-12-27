<?php

declare(strict_types=1);

namespace App;

use Pam\Native\Animation\Animation;
use Pam\Native\Animation\Easing;
use Pam\Native\Element;
use Pam\Native\KeyboardAvoidingBehavior;
use Pam\Native\Routing\Navigation;
use Pam\Native\Style;
use Pam\Native\UI\Button;
use Pam\Native\UI\Column;
use Pam\Native\UI\Image;
use Pam\Native\UI\Input;
use Pam\Native\UI\KeyboardAvoidingView;
use Pam\Native\UI\NativeList;
use Pam\Native\UI\Row;
use Pam\Native\UI\SafeAreaView;
use Pam\Native\UI\Screen;
use Pam\Native\UI\Text;
use Pam\Native\UI\VirtualizedList;

/**
 * The `listWithImages`, `keyboardOpen` and `animation` screens of
 * `benchmarks/mobile/contract.json` (the `phpStateStream` one is
 * {@see BenchmarkStream}).
 * `benchmarks/baseline/android/contract` draws the same screens with Jetpack
 * Compose, so keep both in step.
 */
final class BenchmarkScenarios
{
    /** contract.json listWithImages.photos */
    private const PHOTOS = 32;

    /** contract.json animation.items */
    private const ANIMATED_CARDS = 12;

    /** contract.json animation: each half of the loop (out, then back). */
    private const ANIMATION_HALF_MS = 600;

    /**
     * `keyboardOpen`: a message field under a 10,000-row list that resizes
     * with the keyboard. The benchmark opens the keyboard, types and closes
     * it; no PHP runs per keystroke (the field has no change handler).
     */
    public static function keyboard(): Element
    {
        return Screen::make(
            SafeAreaView::make(KeyboardAvoidingView::make(Column::make(
                Row::make(
                    self::back(),
                    Text::make('Keyboard')
                        ->key('keyboard-title')
                        ->style(new Style(flexGrow: 1, fontSize: 20)),
                )->key('keyboard-actions')->style(new Style(height: 52, gap: 12)),
                NativeList::make(array_map(
                    static fn (int $row): string => "Message row #{$row}",
                    range(1, 10_000),
                ))
                    ->key('keyboard-list')
                    ->accessibilityLabel('benchmark-keyboard-list')
                    ->rowHeight(48)
                    ->style(new Style(flexGrow: 1)),
                Input::make()
                    ->key('keyboard-input')
                    ->placeholder('Message')
                    ->accessibilityLabel('benchmark-keyboard-input')
                    ->style(new Style(height: 52, fontSize: 16, paddingHorizontal: 12, borderRadius: 10, backgroundColor: 0xFFF1F5F9)),
            )->style(new Style(flexGrow: 1, padding: 16, gap: 8, backgroundColor: 0xFFFFFFFF)), KeyboardAvoidingBehavior::Resize)
                ->style(new Style(flexGrow: 1)))
                ->style(new Style(flexGrow: 1, backgroundColor: 0xFFFFFFFF)),
        );
    }

    /**
     * `animation`: 12 cards that scale, fade and lift forever on the UI
     * thread (out in 600 ms, back in 600 ms, ease in-out); PHP only starts it.
     */
    public static function animation(): Element
    {
        $loop = Animation::timing(['scale' => 1.15, 'opacity' => 0.6, 'translateY' => -12], self::ANIMATION_HALF_MS, Easing::EaseInOut)
            ->then(Animation::timing(['scale' => 1, 'opacity' => 1, 'translateY' => 0], self::ANIMATION_HALF_MS, Easing::EaseInOut))
            ->repeat();
        $cards = [];
        for ($card = 1; $card <= self::ANIMATED_CARDS; $card++) {
            $cards[] = Column::make(Text::make("Card {$card}")->key('label')->style(new Style(fontSize: 16)))
                ->key("card-{$card}")
                ->animation($loop)
                ->style(new Style(height: 48, padding: 12, borderRadius: 12, backgroundColor: 0xFFE2E8F0));
        }

        return Screen::make(
            SafeAreaView::make(Column::make(
                Row::make(
                    self::back(),
                    Text::make('Animation')
                        ->key('animation-title')
                        ->accessibilityLabel('benchmark-animation-running')
                        ->style(new Style(flexGrow: 1, fontSize: 20)),
                )->key('animation-actions')->style(new Style(height: 52, gap: 12)),
                ...$cards,
            )->style(new Style(flexGrow: 1, padding: 16, gap: 8, backgroundColor: 0xFFFFFFFF)))
                ->style(new Style(flexGrow: 1, backgroundColor: 0xFFFFFFFF)),
        );
    }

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
