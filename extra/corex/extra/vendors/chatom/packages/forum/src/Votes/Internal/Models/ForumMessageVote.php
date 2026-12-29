<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Models;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * One up/down ballot on a forum post: a single (message_id, member_id) row in
 * `chatom_forum_message_votes`, with vote = +1 (up) or -1 (down). The composite
 * primary key (message_id, member_id) is the one-vote-per-user rule as a database
 * constraint — the unique key the race-safe upsert in PersistCastVote targets.
 *
 * A vote of 0 NEVER persists: it clears the row (toggle-off), so the mere PRESENCE
 * of a row always means a live up- or down-vote. The aggregate
 * (chatom_forum_message_vote_stats) is recomputed FROM these rows in the same
 * transaction, exactly as ReactionService recomputes reaction_summary — never
 * incremented blindly, so it cannot drift.
 *
 * The model owns no surrogate key (composite PK), so it disables incrementing and
 * declares no single keyType.
 *
 * @property int|string $message_id
 * @property string $member_type
 * @property string $member_id
 * @property int $vote
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumMessageVote extends Model
{
    use UsesForumSpace;

    protected string $forumTable = 'message_votes';

    public const int UP = 1;

    public const int DOWN = -1;

    public const int CLEAR = 0;

    public $incrementing = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'vote' => 'integer',
        ];
    }

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    /**
     * Restrict to the ballots of a single post — the message the vote belongs to.
     *
     * @param  Builder<ForumMessageVote>  $query
     * @return Builder<ForumMessageVote>
     */
    public function scopeForMessage(Builder $query, string $messageId): Builder
    {
        return $query->where('message_id', $messageId);
    }

    /**
     * Restrict to the ballot a single voter cast on a single post — the unique-row
     * lookup behind the toggle-off and read-back paths.
     *
     * @param  Builder<ForumMessageVote>  $query
     * @return Builder<ForumMessageVote>
     */
    public function scopeForBallot(Builder $query, string $messageId, ActorRef $memberId): Builder
    {
        return $query->where('message_id', $messageId)->where('member_type', $memberId->type)->where('member_id', $memberId->id);
    }
}
