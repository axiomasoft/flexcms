<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Space;
use Chatom\Telemetry\Enums\ProjectionCode;
use Packman\Attributes\Internal;

/**
 * PRJ-PUBLIC-READ: display is derived from the mark row. Apply writes nothing.
 */
#[Internal]
final readonly class PublicReadRebuilder implements ProjectionRebuilder
{
    public function __construct(private SpaceTransactions $transactions) {}

    public function projection(): ProjectionCode
    {
        return ProjectionCode::PublicRead;
    }

    public function rebuildable(): bool
    {
        return true;
    }

    public function catchUp(): bool
    {
        return true;
    }

    public function inspect(Space $space, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();
        $connection = $this->transactions->connection($space->spaceId());
        $members = $space->table('members');
        $marks = 0;

        foreach ($ids as $channelId) {
            $marks += $connection->table($members)
                ->where('channel_id', $channelId)
                ->whereNotNull('last_read_position')
                ->count();
        }

        return new RepairManifest(
            projection: ProjectionCode::PublicRead,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: 0,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
            extra: ['marks' => $marks],
        );
    }

    public function applyOne(Space $space, string $id): void
    {
        $connection = $this->transactions->connection($space->spaceId());
        $exists = $connection->table($space->table('channels'))
            ->where('id', $id)
            ->lockForUpdate()
            ->exists();

        if (! $exists) {
            throw RepairRefusedException::forMessage('unknown_id');
        }
    }
}
