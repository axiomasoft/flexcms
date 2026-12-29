<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Enums;

use Packman\Attributes\Internal;

/**
 * How a message row received its channel position.
 */
#[Internal]
enum PositionSource: string
{
    case Commit = 'commit';
    case Backfill = 'backfill';
}
