<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Enums;

use Packman\Attributes\Internal;

/**
 * Domain outcome of one membership transition (transition-contract).
 * HTTP mapping is owned by a later item; these strings are stable product codes.
 */
#[Internal]
enum MembershipTransitionCode: string
{
    case Created = 'created';
    case Unchanged = 'unchanged';
    case InvalidIntent = 'invalid_intent';
    case Unauthorized = 'unauthorized';
    case Frozen = 'frozen';
    case StaleRevision = 'stale_revision';

    public function writesState(): bool
    {
        return $this === self::Created;
    }

    public function emitsFact(): bool
    {
        return $this === self::Created;
    }
}
