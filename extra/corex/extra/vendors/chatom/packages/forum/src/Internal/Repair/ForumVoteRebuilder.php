<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Repair;

use Chatom\Forum\Enums\ForumProjection;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Chatom\Forum\Votes\Internal\Persistence\ForumVoteReadRepository;
use Chatom\Forum\Votes\Internal\Persistence\ForumVoteStoreRepository;
use Chatom\Forum\Votes\Internal\Services\WilsonScore;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/**
 * PRJ-FORUM-VOTE: recompute stats from ballots. Never toggles by summary.
 */
#[Internal]
final readonly class ForumVoteRebuilder implements ProjectionRebuilder
{
    public function __construct(
        private ForumVoteReadRepository $reads,
        private ForumVoteStoreRepository $store,
        private WilsonScore $wilson,
        private ForumSettings $forumSettings,
    ) {}

    public function projection(): Projection
    {
        return ForumProjection::Vote;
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
        if ($space->getId() !== $this->forumSettings->space) {
            return $this->wrongSpace($space, $scope);
        }

        $ids = $scope->remainingIds();
        $drifted = 0;

        foreach ($ids as $messageId) {
            $tally = $this->reads->tally($messageId);
            $stat = ForumMessageVoteStat::query()->whereKey($messageId)->first();
            $expectedScore = $tally->score();

            if (! $stat instanceof ForumMessageVoteStat
                || $stat->up_count !== $tally->upCount || $stat->down_count !== $tally->downCount
                || $stat->score !== $expectedScore
                // PDO stringifies floats with the writer's PHP precision, which may differ from this CLI.
                || abs($stat->wilson - $this->wilson->lowerBound(up: $tally->upCount, down: $tally->downCount)) > 1.0e-12
                || $stat->last_vote_at?->format('Y-m-d H:i:s.u') !== $tally->lastVoteAt?->format('Y-m-d H:i:s.u')) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ForumProjection::Vote,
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
        $this->assertSpace($space);

        if ($id === '') {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        // Serialize with the vote path before reading ballots, not just when replacing the stats.
        $this->store->lockStats($id);
        $tally = $this->reads->tally($id, current: true);
        $this->store->upsertStats(
            messageId: $id,
            upCount: $tally->upCount,
            downCount: $tally->downCount,
            score: $tally->score(),
            wilson: $this->wilson->lowerBound(up: $tally->upCount, down: $tally->downCount),
            lastVoteAt: $tally->lastVoteAt,
        );
    }

    private function assertSpace(Space $space): void
    {
        if ($space->getId() !== $this->forumSettings->space) {
            throw RepairRefusedException::forMessage('wrong_space');
        }
    }

    private function wrongSpace(Space $space, RepairScope $scope): RepairManifest
    {
        $ids = $scope->remainingIds();

        return new RepairManifest(
            projection: $this->projection(),
            spaceId: $space->getId(),
            ids: $ids,
            count: count($ids),
            drifted: 0,
            digest: RepairManifest::digestForScope($scope),
            outcome: RepairOutcome::DryRun,
            reason: 'wrong_space',
        );
    }
}
