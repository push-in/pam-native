<?php

declare(strict_types=1);

namespace Pam\Native\Animation;

/** Which offset of a scroll view a {@see ScrollDriver} reads. */
enum ScrollAxis: int
{
    case Horizontal = 0;
    case Vertical = 1;
}
