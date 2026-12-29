<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Packman\Attributes\Internal;

/**
 * Stored outbox-event status. `open` and `pending` are still claimable.
 * `fanned` and `settled` are terminal for that event id. The database value is the backed string.
 */
#[Internal]
enum OutboxRowStatus: string
{
    case Open = 'open';
    case Pending = 'pending';
    case Fanned = 'fanned';
    case Settled = 'settled';

    /** @return list<string> */
    public static function values(self ...$cases): array
    {
        return array_map(static fn (self $case): string => $case->value, array_values($cases));
    }

    public function claimable(): bool
    {
        return $this === self::Open || $this === self::Pending;
    }
}
