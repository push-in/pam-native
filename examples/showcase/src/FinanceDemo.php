<?php

declare(strict_types=1);

namespace App;

use Pam\Native\Animation\ScrollDriver;
use Pam\Native\Component;
use Pam\Native\System\Timers;
use Pam\Native\View;
use Pam\Native\Worklets\Worklet;
use Pam\Native\Worklets\WorkletTarget;

final class FinanceDemo extends Component
{
    private bool $balanceVisible = true;
    private string $balance = '$12,480.36';
    private string $visibilityAction = 'Hide balance';
    private bool $refreshing = false;

    public function render(): View
    {
        // The balance label and its button fade out over the first 80 dp of
        // the activity scroll, on the UI thread.
        return View::make('screens.finance', [
            'fadeOnScroll' => ScrollDriver::of('activity')
                ->drive(WorkletTarget::Opacity, Worklet::input()->interpolate(0, 80, 1, 0)->clamp(0, 1)),
        ]);
    }

    public function toggleBalance(): void
    {
        $this->balanceVisible = !$this->balanceVisible;
        $this->balance = $this->balanceVisible ? '$12,480.36' : '$••••••';
        $this->visibilityAction = $this->balanceVisible ? 'Hide balance' : 'Show balance';
    }

    /** Pull-to-refresh: `refreshing` is controlled, false ends the spinner. */
    public function refresh(): void
    {
        $this->refreshing = true;
        Timers::after(900, function (): void {
            $this->refreshing = false;
        });
    }

    public function back(): void
    {
        $this->popRoute();
    }
}
