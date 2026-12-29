<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Repair;

use Chatom\Channels\Data\ChannelId;
use Chatom\Forum\Enums\ForumProjection;
use Chatom\Forum\Internal\Settings\ForumSettings;
use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Contracts\MessageReadLocks;
use Chatom\Repair\Contracts\Projection;
use Chatom\Repair\Contracts\ProjectionRebuilder;
use Chatom\Repair\Data\RepairManifest;
use Chatom\Repair\Data\RepairScope;
use Chatom\Repair\Enums\RepairOutcome;
use Chatom\Repair\Exceptions\RepairRefusedException;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Space;
use Packman\Attributes\Internal;

/**
 * PRJ-FORUM-RANK: recompute rank keys from stored scores. Does not invent scores.
 */
#[Internal]
final readonly class ForumRankRebuilder implements ProjectionRebuilder
{
    public function __construct(private ForumSettings $forumSettings) {}

    public function projection(): Projection
    {
        return ForumProjection::Rank;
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

        foreach ($ids as $channelId) {
            $topic = ForumTopic::query()->whereKey($channelId)->first();

            if (! $topic instanceof ForumTopic) {
                $drifted++;

                continue;
            }

            $hot = ForumRankKey::fromFloat($topic->hot_score);
            $top = ForumRankKey::fromFloat($topic->top_score);

            if ($topic->hot_rank_key !== $hot || $topic->top_rank_key !== $top) {
                $drifted++;
            }
        }

        return new RepairManifest(
            projection: ForumProjection::Rank,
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
        if ($space->getId() !== $this->forumSettings->space) {
            throw RepairRefusedException::forMessage('wrong_space');
        }

        resolve(MessageReadLocks::class)->forTransaction(SpaceId::from($space->getId()), [ChannelId::from($id)]);
        $topic = ForumTopic::query()->whereKey($id)->lockForUpdate()->first();

        if (! $topic instanceof ForumTopic) {
            throw RepairRefusedException::forMessage('unknown_id');
        }

        $topic->forceFill([
            'hot_rank_key' => ForumRankKey::fromFloat($topic->hot_score),
            'top_rank_key' => ForumRankKey::fromFloat($topic->top_score),
        ])->save();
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
