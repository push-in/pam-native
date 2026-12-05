<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Json;

/** A JSON unsigned integer above PHP_INT_MAX, kept as its decimal digits. */
final class U64
{
    public function __construct(public readonly string $digits)
    {
    }
}
