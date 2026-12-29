<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Packman\Attributes\Internal;

/**
 * Write side of the forum vote store: the race-safe single-ballot upsert/clear and
 * the recomputed-aggregate upsert. Opens no transactions and dispatches no events —
 * it runs inside PersistCastVote's transaction and that stage owns the lifecycle.
 *
 * The one-vote-per-user rule is the database's job (composite PK message_id,
 * member_id). The write paths NEVER read-then-write a counter: a vote is set through
 * updateOrCreate keyed on the unique pair (a duplicate concurrent cast updates the
 * same row, it cannot double-count), and the aggregate is RECOMPUTED from the vote
 * rows rather than incremented, so it cannot drift under concurrency.
 */
#[Internal]
final readonly class ForumVoteStoreRepository
{
    /**
     * Set (or switch) the voter's ballot to $value (+1 or -1). An UPSERT keyed on the
     * unique (message_id, member_id) pair is race-safe: a concurrent cast by the same
     * voter collides on the composite key and UPDATES the same row instead of inserting
     * a second, so a voter can never hold two ballots and counters never double-count.
     *
     * The model carries a COMPOSITE primary key (message_id, member_id) and no
     * surrogate id, so Eloquent's PK-based save() cannot identify the row for an update
     * (it would key on a single missing `id`). The query-builder upsert sidesteps that
     * by naming the unique-by columns explicitly.
     */
    /**
     * Ensure the post's stat row exists and lock it: concurrent ballots on one post queue here, so the desired-state
     * check and the tally recompute after it see every committed ballot. Runs inside the operation's transaction.
     */
    public function lockStats(string $messageId): ?ForumMessageVoteStat
    {
        ForumMessageVoteStat::query()->firstOrCreate(['message_id' => $messageId]);

        return ForumMessageVoteStat::query()->whereKey($messageId)->lockForUpdate()->first();
    }

    public function setVote(string $messageId, ActorRef $memberId, int $value): void
    {
        $now = Date::now();

        ForumMessageVote::query()->upsert(
            values: [
                [
                    'message_id' => $messageId,
                    'member_type' => $memberId->type, 'member_id' => $memberId->id,
                    'vote' => $value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            ],
            uniqueBy: ['message_id', 'member_type', 'member_id'],
            update: ['vote', 'updated_at'],
        );
    }

    /**
     * Clear the voter's ballot (value=0). Idempotent: deleting an absent
     * ballot is a no-op.
     */
    public function clearVote(string $messageId, ActorRef $memberId): void
    {
        ForumMessageVote::query()
            ->forBallot($messageId, $memberId)
            ->delete();
    }

    /**
     * Upsert the recomputed aggregate for a post from already-computed values. The
     * counts/score/wilson are computed FROM the vote rows by the read repository, never
     * incremented here, so the stat row cannot drift. needs_rerank is raised on every
     * vote so a later queued reranker can pick dirty rows.
     */
    public function upsertStats(
        string $messageId,
        int $upCount,
        int $downCount,
        int $score,
        float $wilson,
        ?Carbon $lastVoteAt,
    ): ForumMessageVoteStat {
        return ForumMessageVoteStat::query()->updateOrCreate(
            attributes: [
                'message_id' => $messageId,
            ],
            values: [
                'up_count' => $upCount,
                'down_count' => $downCount,
                'score' => $score,
                'wilson' => $wilson,
                'last_vote_at' => $lastVoteAt,
                'needs_rerank' => true,
            ],
        );
    }

    public function updateLockedStats(
        ForumMessageVoteStat $stat,
        int $upCount,
        int $downCount,
        int $score,
        float $wilson,
        ?Carbon $lastVoteAt,
    ): ForumMessageVoteStat {
        $stat->fill([
            'up_count' => $upCount,
            'down_count' => $downCount,
            'score' => $score,
            'wilson' => $wilson,
            'last_vote_at' => $lastVoteAt,
            'needs_rerank' => true,
        ]);
        $stat->save();

        return $stat;
    }
}
