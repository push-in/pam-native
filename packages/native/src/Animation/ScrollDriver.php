<?php

declare(strict_types=1);

namespace Pam\Native\Animation;

use InvalidArgumentException;
use Pam\Native\Worklets\Worklet;
use Pam\Native\Worklets\WorkletTarget;
use Stringable;

use function base64_encode;
use function count;
use function implode;

/**
 * Binds properties of a view to the scroll offset of another view, on the UI
 * thread: a header that fades or shrinks, a parallax image, a bar that
 * appears after the first screen. Each track is a {@see Worklet} whose input
 * is the offset (dp on Android, pt on iOS) of the `Scroll` or list whose
 * `nativeRef` is [source]. No PHP runs while the user scrolls.
 *
 *     ScrollDriver::of('feed')
 *         ->drive(WorkletTarget::Opacity, Worklet::input()->interpolate(0, 120, 1, 0)->clamp(0, 1))
 *         ->drive(WorkletTarget::TranslationY, Worklet::input()->interpolate(0, 120, 0, -40)->clamp(-40, 0));
 */
final readonly class ScrollDriver implements Stringable
{
    private const int MAX_TRACKS = 5;

    /** @param list<array{WorkletTarget, Worklet}> $tracks */
    private function __construct(
        public string $source,
        public ScrollAxis $axis,
        private array $tracks = [],
    ) {
    }

    public static function of(string $source, ScrollAxis $axis = ScrollAxis::Vertical): self
    {
        return new self(Drag::ref($source), $axis);
    }

    /** One worklet per target; the value is opacity, dp/pt, a scale factor or degrees. */
    public function drive(WorkletTarget $target, Worklet $worklet): self
    {
        foreach ($this->tracks as [$existing]) {
            if ($existing === $target) {
                throw new InvalidArgumentException('Scroll driver targets must be unique.');
            }
        }
        if (count($this->tracks) >= self::MAX_TRACKS) {
            throw new InvalidArgumentException('Scroll drivers support up to five tracks.');
        }

        return new self($this->source, $this->axis, [...$this->tracks, [$target, $worklet]]);
    }

    /**
     * The wire value: `<source>|<x or y>`, then one `<target>|<base64 PNW1>`
     * line per track.
     */
    public function encode(): string
    {
        if ($this->tracks === []) {
            throw new InvalidArgumentException('Scroll drivers require at least one track.');
        }
        $lines = [$this->source.'|'.($this->axis === ScrollAxis::Vertical ? 'y' : 'x')];
        foreach ($this->tracks as [$target, $worklet]) {
            $lines[] = $target->value.'|'.base64_encode($worklet->bytecode());
        }

        return implode("\n", $lines);
    }

    public function __toString(): string
    {
        return $this->encode();
    }
}
