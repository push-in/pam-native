<?php

declare(strict_types=1);

namespace Pam\Native\Cli;

use RuntimeException;

/**
 * A command error: the CLI prints `pam-native: <message>` on stderr and
 * exits with status 1.
 */
final class Failure extends RuntimeException
{
}
