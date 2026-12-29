<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Enums;

use Packman\Attributes\Internal;

/**
 * Domain outcome of one pin transition (transition-contract).
 */
#[Internal]
enum PinTransitionCode: string
{
    case Created = 'created';
    case Unchanged = 'unchanged';
    case InvalidIntent = 'invalid_intent';
    case Unauthorized = 'unauthorized';

    public function writesState(): bool
    {
        return $this === self::Created;
    }

    public function emitsFact(): bool
    {
        return $this === self::Created;
    }
}
