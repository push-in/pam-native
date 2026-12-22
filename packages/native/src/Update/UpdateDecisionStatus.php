<?php

declare(strict_types=1);

namespace Pam\Native\Update;

enum UpdateDecisionStatus: int
{
    case Approved = 1;
    case InvalidSignature = 2;
    case Incompatible = 3;
    case OutsideRollout = 4;
    case AlreadyCurrent = 5;
    case InvalidManifest = 6;
    // Append-only: applications may store or report these values.
    /** The manifest's sequence is not above the newest one this installation activated. */
    case Rollback = 7;
    /** The manifest belongs to another channel than the installation's. */
    case WrongChannel = 8;
    /** The manifest's expiresAt has passed. */
    case Expired = 9;
}
