<?php

declare(strict_types=1);

namespace Chatom\Forum\Votes\Internal\Models;

use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * The recomputed up/down aggregate of a single forum post — one row per voted
 * message in `chatom_forum_message_vote_stats`, keyed by message_id. It is NEVER
 * incremented blindly: PersistCastVote recomputes it FROM the vote rows inside the
 * vote transaction (exactly as ReactionService recomputes reaction_summary), so the
 * aggregate cannot drift from the ballots even under concurrency.
 *
 * `wilson` is the 80% lower confidence bound (z = 1.281551565545), the comment-best
 * sort key (?sort=best). `needs_rerank` is raised on every vote so a queued reranker
 * can pick dirty rows in a later ranking slice; this slice only sets the flag.
 *
 * @property int|string $message_id
 * @property int $up_count
 * @property int $down_count
 * @property int $score
 * @property float $wilson
 * @property float|null $controversy
 * @property Carbon|null $last_vote_at
 * @property bool $needs_rerank
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumMessageVoteStat extends Model
{
    use UsesForumSpace;

    protected string $forumTable = 'message_vote_stats';

    protected $primaryKey = 'message_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'up_count' => 'integer',
            'down_count' => 'integer',
            'score' => 'integer',
            'wilson' => 'float',
            'controversy' => 'float',
            'last_vote_at' => 'datetime',
            'needs_rerank' => 'boolean',
        ];
    }

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }
}
