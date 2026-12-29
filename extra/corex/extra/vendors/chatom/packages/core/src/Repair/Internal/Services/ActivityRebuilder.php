<?php

declare(strict_types=1);

namespace Chatom\Repair\Internal\Services;

use Chatom\Messages\Internal\Enums\PositionSource;
use Chatom\Messages\Internal\Reads\ReadVisibilityRule as MessageVisibility;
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
 * PRJ-ACTIVITY: last_message_id/at from the greatest remaining commit position.
 */
#[Internal]
final readonly class ActivityRebuilder implements ProjectionRebuilder
{
    public function __construct(private SpaceTransactions $transactions) {}

    public function projection(): ProjectionCode
    {
        return ProjectionCode::Activity;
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
        $drifted = 0;

        foreach ($ids as $id) {
            $row = $connection->table($channels)->where('id', $id)->first();
            $latest = $this->latest($space, $id);
            $expectedId = ($latest === null ? null : (get_object_vars($latest)['id'] ?? null));
            $expectedAt = $latest === null ? $row?->created_at : (get_object_vars($latest)['created_at'] ?? null);

            if (Values::string($row?->last_message_id) !== Values::string($expectedId)
                || Values::string($row?->last_message_at) !== Values::string($expectedAt)) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ProjectionCode::Activity,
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
        $locked = $connection->table($channels)->where('id', $id)->lockForUpdate()->first();

        if ($locked === null) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $latest = $this->latest($space, $id);

        $connection->table($channels)->where('id', $id)->update([
            'last_message_id' => ($latest === null ? null : (get_object_vars($latest)['id'] ?? null)),
            // A channel the stream shows nothing of is as active as it was created, as the live refresh leaves it.
            'last_message_at' => ($latest === null ? $locked->created_at : (get_object_vars($latest)['created_at'] ?? null)),
        ]);
    }

    private function latest(Space $space, string $channelId): ?object
    {
        $query = $this->transactions->connection($space->spaceId())
            ->table($space->table('messages'))
            ->where('channel_id', $channelId)
            ->where('position_source', PositionSource::Commit->value);
        // Channel activity is shared by every member: the latest message the stream shows.
        MessageVisibility::stream()->constrain($query);

        return $query->orderByDesc('position')->orderByDesc('id')->first(['id', 'created_at']);
    }
}
