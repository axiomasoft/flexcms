<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Models;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionLevel;
use Chatom\Forum\Subscriptions\Internal\Enums\ForumSubscriptionTarget;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * A subscriber's explicit watch on a forum target — one (member_id, target_type,
 * target_id) row in `chatom_forum_subscriptions` carrying a level (muted | normal |
 * tracking | watching). One table covers all three polymorphic targets (topic,
 * category, tag); the UNIQUE (member_id, target_type, target_id) keeps one
 * subscription per (member, target) as a database constraint — a create/update is an
 * UPSERT on that key.
 *
 * This slice persists the subscription DATA MODEL and honours `muted` on the
 * read-path unread indicator. Notification DELIVERY (fan-out to watchers, digests,
 * push) is DEFERRED to the later notifications slice — no writer here dispatches or
 * enqueues anything.
 *
 * @property int|string $id
 * @property string $member_type
 * @property string $member_id
 * @property ForumSubscriptionTarget $target_type
 * @property int|string $target_id
 * @property ForumSubscriptionLevel $level
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumSubscription extends Model
{
    use HasChatomKey, UsesForumSpace {
        UsesForumSpace::getConnectionName insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
        UsesForumSpace::chatomIdStrategyKey insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
    }

    protected string $forumTable = 'subscriptions';

    /**
     * Server-built allow-list (security canon): subscription rows are written by the
     * subscription store repository from a typed command, never filled from raw
     * request data.
     *
     * @var list<string>
     */
    protected $fillable = [
        'member_type',
        'member_id',
        'target_type',
        'target_id',
        'level',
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
            'target_type' => ForumSubscriptionTarget::class,
            'level' => ForumSubscriptionLevel::class,
        ];
    }

    /**
     * Restrict to a single subscriber's subscriptions — the list read behind
     * GET /forum/subscriptions.
     *
     * @param  Builder<ForumSubscription>  $query
     * @return Builder<ForumSubscription>
     */
    public function scopeForMember(Builder $query, ActorRef $memberId): Builder
    {
        return $query->where('member_type', $memberId->type)->where('member_id', $memberId->id);
    }

    /**
     * Restrict to the single subscription a member holds on a specific target — the
     * unique-row lookup behind update/delete.
     *
     * @param  Builder<ForumSubscription>  $query
     * @return Builder<ForumSubscription>
     */
    public function scopeForTarget(
        Builder $query,
        ActorRef $memberId,
        ForumSubscriptionTarget $targetType,
        string $targetId,
    ): Builder {
        return $query
            ->where('member_type', $memberId->type)->where('member_id', $memberId->id)
            ->where('target_type', $targetType->value)
            ->where('target_id', $targetId);
    }
}
