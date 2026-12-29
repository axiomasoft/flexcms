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
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Enums\ProjectionCode;
use Packman\Attributes\Internal;

/**
 * PRJ-MEMBER-COUNT: recount active seats. Catch-up is the live count.
 */
#[Internal]
final readonly class MemberCountRebuilder implements ProjectionRebuilder
{
    public function __construct(private SpaceTransactions $transactions) {}

    public function projection(): ProjectionCode
    {
        return ProjectionCode::MemberCount;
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
        $channels = $space->table('channels');
        $members = $space->table('members');
        $drifted = 0;

        foreach ($ids as $id) {
            $stored = Values::integer($connection->table($channels)->where('id', $id)->value('member_count'));
            $actual = $connection->table($members)
                ->where('channel_id', $id)
                ->whereNull('left_at')
                ->count();

            if ($stored !== $actual) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::MemberCount,
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: $drifted,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
        );
    }

    public function applyOne(Space $space, string $id): void
    {
        $connection = $this->transactions->connection($space->spaceId());
        $channels = $space->table('channels');
        $members = $space->table('members');

        $locked = $connection->table($channels)->where('id', $id)->lockForUpdate()->first();

        if ($locked === null) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $actual = $connection->table($members)
            ->where('channel_id', $id)
            ->whereNull('left_at')
            ->count();

        $connection->table($channels)->where('id', $id)->update(['member_count' => $actual]);
    }
}
