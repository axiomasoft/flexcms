<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Persistence;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Internal\Support\StoredValue;
use Chatom\Forum\Votes\Internal\Data\ForumVoteTally;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVote;
use Chatom\Forum\Votes\Internal\Models\ForumMessageVoteStat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Packman\Attributes\Internal;

/**
 * Read side of the forum vote store: the in-transaction recompute of a post's up/down
 * tally FROM the vote rows, the batched per-viewer own-vote loader for the topic read
 * path, and the aggregate-stat lookups for resources. Opens no transactions and
 * performs no mutations.
 *
 * The tally recompute is the anti-drift seam: rather than incrementing a counter on
 * each vote (which double-counts under concurrency), the up/down counts are SELECTed
 * from the ballots in the same transaction as the write, exactly as ReactionService
 * recomputes reaction_summary.
 */
#[Internal]
final readonly class ForumVoteReadRepository
{
    /**
     * Recompute a post's up/down tally FROM the vote rows — the source of truth the
     * aggregate stat is rebuilt from inside the vote transaction. One grouped query
     * for the counts plus the latest ballot timestamp.
     */
    public function tally(string $messageId, bool $current = false): ForumVoteTally
    {
        if ($current) {
            // A repair may inherit an older MySQL snapshot. Locking reads see ballots committed before lockStats.
            $up = $down = 0;
            $lastVoteAt = null;
            $rows = ForumMessageVote::query()->forMessage($messageId)->toBase()
                ->select(['vote', 'updated_at'])->sharedLock()->cursor();

            foreach ($rows as $row) {
                $vote = StoredValue::integer($row->vote);
                $up += (int) ($vote === ForumMessageVote::UP);
                $down += (int) ($vote === ForumMessageVote::DOWN);
                $at = $this->parseTimestamp($row->updated_at);

                if ($at instanceof Carbon && (! $lastVoteAt instanceof Carbon || $at->greaterThan($lastVoteAt))) {
                    $lastVoteAt = $at;
                }
            }

            return new ForumVoteTally(upCount: $up, downCount: $down, lastVoteAt: $lastVoteAt);
        }

        $rows = ForumMessageVote::query()
            ->forMessage($messageId)
            ->toBase()
            ->selectRaw('vote, COUNT(*) as aggregate, MAX(updated_at) as last_vote_at')
            ->groupBy('vote')
            ->get();

        $up = 0;
        $down = 0;
        $lastVoteAt = null;

        foreach ($rows as $row) {
            $vote = StoredValue::integer($row->vote);
            if ($vote === ForumMessageVote::UP) {
                $up = StoredValue::integer($row->aggregate);
            } elseif ($vote === ForumMessageVote::DOWN) {
                $down = StoredValue::integer($row->aggregate);
            }
            $at = $this->parseTimestamp($row->last_vote_at);
            if ($at instanceof Carbon && (! $lastVoteAt instanceof Carbon || $at->greaterThan($lastVoteAt))) {
                $lastVoteAt = $at;
            }
        }

        return new ForumVoteTally(
            upCount: $up,
            downCount: $down,
            lastVoteAt: $lastVoteAt,
        );
    }

    /**
     * The signed value of the voter's current ballot on a post: +1, -1, or 0 when they
     * hold no ballot — the myVote the vote response and the read path project.
     */
    public function myVote(string $messageId, ActorRef $memberId): int
    {
        $vote = ForumMessageVote::query()
            ->forBallot($messageId, $memberId)
            ->value('vote');

        return $vote === null ? ForumMessageVote::CLEAR : StoredValue::integer($vote);
    }

    /**
     * The viewer's own vote for EVERY post on the page, in ONE batched query keyed by
     * message id — the read-path generalization of myVote (no per-post N+1). An
     * absent message id means the viewer has not voted on it (0), so the map stays
     * sparse; the caller defaults a missing key to 0.
     *
     * @param  array<int, string>  $messageIds
     * @return array<string, int> message id => signed vote (+1 | -1)
     */
    public function ownVotesForViewer(array $messageIds, ActorRef $memberId): array
    {
        $messageIds = array_values(array_unique(array_filter(
            $messageIds,
            static fn (string $id): bool => $id !== '',
        )));

        if ($messageIds === [] || $memberId->id === '') {
            return [];
        }

        $own = [];

        $rows = ForumMessageVote::query()
            ->whereIn('message_id', $messageIds)
            ->where('member_type', $memberId->type)->where('member_id', $memberId->id)
            ->get(['message_id', 'vote']);

        foreach ($rows as $row) {
            $own[StoredValue::string($row->getAttribute('message_id'))] = StoredValue::integer($row->getAttribute('vote'));
        }

        return $own;
    }

    /**
     * The aggregate scores for EVERY post on the page, in ONE batched query keyed by
     * message id — feeds the shared score/up_count/down_count exposed on the post
     * resource (no per-post N+1). A post with no stat row is absent (zero); the caller
     * defaults a missing key.
     *
     * @param  array<int, string>  $messageIds
     * @return array<string, ForumMessageVoteStat> message id => stat row
     */
    public function statsForMessages(array $messageIds): array
    {
        $messageIds = array_values(array_unique(array_filter(
            $messageIds,
            static fn (string $id): bool => $id !== '',
        )));

        if ($messageIds === []) {
            return [];
        }

        $stats = [];

        $rows = ForumMessageVoteStat::query()
            ->whereIn('message_id', $messageIds)
            ->get();

        foreach ($rows as $row) {
            $stats[(string) $row->message_id] = $row;
        }

        return $stats;
    }

    /**
     * Normalise a max('updated_at') aggregate (a Carbon on Eloquent date-cast, or a
     * raw timestamp string on some drivers) into a Carbon, or null when there are no
     * ballots.
     */
    private function parseTimestamp(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return Date::parse($value);
        }

        return null;
    }
}
