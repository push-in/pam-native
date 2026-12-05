<?php

declare(strict_types=1);

namespace Pam\Native\Cli\Json;

use RuntimeException;

/**
 * A JSON decoding error worded like serde_json: the message, then
 * ` at line L column C` when the position is known (line 0 means unknown;
 * the column counts bytes on the line).
 */
final class JsonError extends RuntimeException
{
    public function __construct(public readonly string $text, public readonly int $errorLine = 0, public readonly int $errorColumn = 0)
    {
        parent::__construct($errorLine === 0 ? $text : $text . ' at line ' . $errorLine . ' column ' . $errorColumn);
    }
}
