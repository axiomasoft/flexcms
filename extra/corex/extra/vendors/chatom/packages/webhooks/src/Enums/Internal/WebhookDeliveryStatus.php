<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Enums\Internal;

use Packman\Attributes\Internal;

/**
 * Stored `webhook_deliveries.status`. The database value is the backed string.
 * Callers keep writing that string; the enum is what stops a typo from becoming a stuck row.
 */
#[Internal]
enum WebhookDeliveryStatus: string
{
    case Pending = 'pending';
    case Retryable = 'retryable';
    case Failed = 'failed';
    case Leased = 'leased';
    case Delivered = 'delivered';
    case Dead = 'dead';
    case Suppressed = 'suppressed';

    /** @return list<string> */
    public static function values(self ...$cases): array
    {
        return array_map(static fn (self $case): string => $case->value, array_values($cases));
    }
}
