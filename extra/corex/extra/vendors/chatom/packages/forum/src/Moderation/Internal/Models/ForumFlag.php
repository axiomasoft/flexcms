<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Models;

use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * A community flag (report) on a forum post — one (message_id, flagger_member_id) row
 * in `chatom_forum_flags`. Any MEMBER of the topic channel may flag a post once: the
 * UNIQUE (message_id, flagger_member_id) makes "one flag per user per post" a database
 * constraint, so a repeated flag is an idempotent upsert (it never stacks a second
 * report for the same reporter, and re-flagging a resolved post re-opens their report).
 *
 * A flag is OPEN while resolved_at is null and RESOLVED once a moderator clears it
 * (directly via the queue, or implicitly when the post is hidden). resolved_by_member_id
 * records who resolved it. The queue reads the open set; the moderation audit
 * (chatom_forum_moderation) records the moderator ACTION separately — a flag is the
 * community signal, the audit row is the moderator decision.
 *
 * @property int|string $id
 * @property int|string $message_id
 * @property string $flagger_member_type
 * @property string $flagger_member_id
 * @property string $reason
 * @property Carbon|null $resolved_at
 * @property string|null $resolved_by_member_type
 * @property string|null $resolved_by_member_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumFlag extends Model
{
    use HasChatomKey, UsesForumSpace {
        UsesForumSpace::getConnectionName insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
        UsesForumSpace::chatomIdStrategyKey insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
    }

    protected string $forumTable = 'flags';

    /**
     * Server-built allow-list (security canon): flag rows are written by the store
     * repository from a typed command, never mass-filled from raw request data.
     *
     * @var list<string>
     */
    protected $fillable = [
        'message_id',
        'flagger_member_type',
        'flagger_member_id',
        'reason',
        'resolved_at',
        'resolved_by_member_type',
        'resolved_by_member_id',
    ];

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * Restrict to flags on a single post — the resolve-on-hide sweep and the
     * once-per-user lookup both scope here.
     *
     * @param  Builder<ForumFlag>  $query
     * @return Builder<ForumFlag>
     */
    public function scopeForMessage(Builder $query, string $messageId): Builder
    {
        return $query->where('message_id', $messageId);
    }

    /**
     * Restrict to still-OPEN flags (resolved_at is null) — the moderation queue read
     * and the "resolve any open flags on hide" sweep.
     *
     * @param  Builder<ForumFlag>  $query
     * @return Builder<ForumFlag>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }

    /**
     * Restrict to the flags a set of posts carry — the batched queue read for a topic's
     * posts.
     *
     * @param  Builder<ForumFlag>  $query
     * @param  array<int, string>  $messageIds
     * @return Builder<ForumFlag>
     */
    public function scopeForMessages(Builder $query, array $messageIds): Builder
    {
        return $query->whereIn('message_id', $messageIds);
    }
}
