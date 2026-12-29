<?php

declare(strict_types=1);

namespace Chatom\Forum\Ranking\Internal\Persistence;

use Chatom\Forum\Ranking\Internal\Services\ForumRankKey;
use Chatom\Forum\Topics\Internal\Models\ForumTopic;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * Write side of the topic ranking store: the dirty-flag flip on the hot path and the
 * recomputed-score persist on the reranker path. Opens no transactions and dispatches
 * no events — the dirty flip runs inside PersistCastVote's transaction, and the score
 * persist runs inside the reranker's per-chunk transaction; each owner owns its
 * lifecycle.
 *
 * The dirty flip NEVER writes hot_score/top_score (that is the reranker's job only),
 * so the vote/post request path stays off the ranking compute entirely — it merely
 * marks the topic for the out-of-band reranker to pick up.
 */
#[Internal]
final readonly class ForumRankingStoreRepository
{
    /**
     * Mark the topic behind a channel dirty so the reranker recomputes it. A single
     * scoped UPDATE, no read-then-write, no score column touched. Idempotent: flagging
     * an already-dirty topic is a no-op write. Missing topic (a non-forum channel) is
     * a zero-row no-op.
     */
    public function markDirtyByChannel(string $channelId): void
    {
        ForumTopic::query()
            ->whereKey($channelId)
            ->update(['needs_rerank' => true]);
    }

    /** Settle already locked deleted-channel topics in bulk without rewriting stored ranking data.
     * @param  list<string>  $channelIds
     */
    public function settleDeletedTopics(array $channelIds): void
    {
        foreach (array_chunk($channelIds, 200) as $chunk) {
            ForumTopic::query()->whereKey($chunk)->where('needs_rerank', true)->update(['needs_rerank' => false]);
        }
    }

    /** Settle an already locked deleted-channel topic without rewriting stored ranking data. */
    public function settleDeletedTopic(string $channelId): void
    {
        ForumTopic::query()->whereKey($channelId)->where('needs_rerank', true)->update(['needs_rerank' => false]);
    }

    /**
     * Persist a topic's recomputed scores: write hot/top, stamp score_updated_at and
     * clear needs_rerank in one scoped UPDATE keyed on the topic's channel_id. This is
     * the ONLY writer of hot_score/top_score. Idempotent for a fixed signal — the same
     * inputs produce the same scores, so re-running the reranker changes nothing new.
     */
    public function storeScores(
        string $channelId,
        float $hotScore,
        float $topScore,
        Carbon $scoredAt,
    ): void {
        ForumTopic::query()
            ->whereKey($channelId)
            ->update([
                'hot_score' => $hotScore,
                'top_score' => $topScore,
                'hot_rank_key' => ForumRankKey::fromFloat($hotScore),
                'top_rank_key' => ForumRankKey::fromFloat($topScore),
                'score_updated_at' => $scoredAt,
                'needs_rerank' => false,
            ]);
    }
}
