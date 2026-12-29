<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Services;

use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Moves committed receipt rows between retention states.
 *
 * In-flight and rolled-back rows are left alone. A purged row is not moved
 * back to deleted. The key is never removed here.
 */
#[Internal]
final readonly class ReceiptRetention
{
    public function __construct(private SpaceTransactions $transactions) {}

    public function mark(Space $space, string $resourceType, string $resourceId, string $retention): void
    {
        if (! in_array($retention, ['resource_deleted', 'resource_purged'], true)) {
            throw new InvalidArgumentException("Unknown receipt retention [{$retention}].");
        }

        $query = $this->transactions->connection($space->spaceId())
            ->table($space->table('receipts'))
            ->where('resource_type', $resourceType)
            ->where('resource_id', $resourceId)
            ->where('state', 'committed');

        if ($retention === 'resource_deleted') {
            $query->where('retention', 'active');
        } else {
            $query->whereIn('retention', ['active', 'resource_deleted']);
        }

        $query->update([
            'retention' => $retention,
            'updated_at' => now(),
        ]);
    }
}
