<?php

declare(strict_types=1);

namespace Chatom\Forum\Ranking\Internal\Services;

use Chatom\Channels\Data\ChannelId;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Ranking\Internal\Data\TopicSignal;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingReadRepository;
use Chatom\Forum\Ranking\Internal\Persistence\ForumRankingStoreRepository;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageReadLockScope;
use Chatom\Messages\Data\MessageReferenceId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Packman\Attributes\Internal;

/**
 * Evaluate and store Forum scores under an existing channel scope. Callers obtain
 * channel locks before locking topic rows. CurrentLocked aggregates reduce bounded batches
 * of current stream/stat rows, including commits after an older outer snapshot. No new
 * channel lock or independently committed transaction is introduced here.
 */
#[Internal]
final readonly class RecomputeTopicScoresService
{
    public function __construct(
        private ForumRankingReadRepository $reads,
        private ForumRankingStoreRepository $store,
        private HotScore $hotScore,
    ) {}

    /**
     * Recompute and persist the scores for every topic in the batch, stamping them all
     * with the same $scoredAt so a single sweep is internally consistent. Returns the
     * number of live topics rescored. Deleted-channel topics only settle their dirty mark;
     * stored scores/keys/score timestamps remain intact. An empty batch is a zero no-op.
     *
     * $scope covers every topic channel and is mandatory for current aggregate reads.
     *
     * @param  Collection<int, ForumTopic>  $topics
     */
    public function recompute(Collection $topics, MessageReadLockScope $scope, ?Carbon $scoredAt = null): int
    {
        if ($topics->isEmpty()) {
            return 0;
        }

        $deletedChannels = array_fill_keys($this->reads->deletedChannelIds($scope), true);
        $deletedTopics = $topics->filter(static fn (ForumTopic $topic): bool => isset($deletedChannels[(string) $topic->channel_id]));
        $topics = $topics->reject(static fn (ForumTopic $topic): bool => isset($deletedChannels[(string) $topic->channel_id]));

        $scoredAt ??= Date::now();

        $channelIds = $topics
            ->map(static fn (ForumTopic $topic): string => StoredValue::string($topic->getKey()))
            ->all();

        $signals = $this->reads->signalsFor(channelIds: array_values($channelIds), scope: $scope, loadedTopics: $topics);

        // An accepted answer that is deleted, pending or hidden earns no bonus (it stays accepted, so a restore
        // brings the bonus back on the next rerank).
        $visibleAccepted = $topics->isEmpty() ? [] : array_flip($this->reads->visibleMessageIds(
            array_values($topics
                ->map(static fn (ForumTopic $topic): ?MessageReferenceId => $topic->accepted_message_id !== null
                    ? new MessageReferenceId(ChannelId::from((string) $topic->channel_id), MessageId::from((string) $topic->accepted_message_id)) : null)
                ->filter()
                ->values()
                ->all()),
            scope: $scope,
        ));

        $rescored = 0;

        foreach ($topics as $topic) {
            $channelId = StoredValue::string($topic->getKey());

            // Every batched channel has a signal (signalsFor fills a key per id); a
            // channel with no posts/votes defaults to zero signal, so the topic still
            // gets a deterministic score.
            $signal = $signals[$channelId] ?? new TopicSignal(voteScore: 0, replyCount: 0);

            $quality = $this->hotScore->quality(
                voteScore: $signal->voteScore,
                replyCount: $signal->replyCount,
                hasAcceptedAnswer: $topic->accepted_message_id !== null && isset($visibleAccepted[StoredValue::string($topic->accepted_message_id)]),
            );

            $createdAt = $topic->created_at ?? $scoredAt;

            $this->store->storeScores(
                channelId: $channelId,
                hotScore: $this->hotScore->hot(quality: $quality, createdAt: $createdAt),
                topScore: $quality,
                scoredAt: $scoredAt,
            );

            $rescored++;
        }

        // Only after live aggregates/writes succeed; the caller holds each tombstone
        // channel lock and its current topic lock until the whole chunk commits.
        if ($deletedTopics->isNotEmpty()) {
            $deletedIds = array_values(array_map(
                static fn (ForumTopic $topic): string => StoredValue::string($topic->channel_id),
                $deletedTopics->all(),
            ));
            $this->store->settleDeletedTopics($deletedIds);
        }

        return $rescored;
    }
}
