<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Enums;

use Packman\Attributes\Internal;

/**
 * Domain outcome of one read.mark transition (transition-contract).
 */
#[Internal]
enum ReadMarkTransitionCode: string
{
    case Created = 'created';
    case Unchanged = 'unchanged';
    case Rejected = 'rejected';

    public function emitsFact(): bool
    {
        return $this === self::Created;
    }
}
