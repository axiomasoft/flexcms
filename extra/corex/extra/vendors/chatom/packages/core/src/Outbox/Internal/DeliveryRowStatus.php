<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Packman\Attributes\Internal;

/**
 * Stored delivery-row status. Distinct from {@see DeliveryOutcome}, which is the handler result
 * that this row status is derived from. The database value is the backed string.
 */
#[Internal]
enum DeliveryRowStatus: string
{
    case Pending = 'pending';
    case Leased = 'leased';
    case Succeeded = 'succeeded';
    case Cancelled = 'cancelled';
    case Dead = 'dead';
    case Settled = 'settled';

    /** @return list<string> */
    public static function values(self ...$cases): array
    {
        return array_map(static fn (self $case): string => $case->value, array_values($cases));
    }
}
