<?php

declare(strict_types=1);

namespace Chatom\Forum\Moderation\Internal\Models;

use Chatom\Actors\Data\ActorRef;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * One member's STORED trust band: a single (member_id) row in
 * `chatom_forum_member_trust`. The `level` is the administered value the pre-publish
 * pipeline gates compare a poster against — higher = more trusted. A member with NO
 * row inherits config('chatom-forum.moderation.default_trust_level'), so existing / unseeded
 * members are ungated by design (the band is default-off).
 *
 * The level is administered. Engagement counters and last_recalc_at are
 * stored for later promotion work; they do not affect the current gates.
 *
 * The model's primary key is member_id (no surrogate id), so it disables incrementing
 * and marks the key non-numeric-safe (a uuid/ulid member id).
 *
 * @property string $member_type
 * @property string $member_id
 * @property int $level
 * @property int $posts_read
 * @property int $replies
 * @property int $likes_received
 * @property Carbon|null $last_recalc_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumMemberTrust extends Model
{
    use UsesForumSpace;

    protected string $forumTable = 'member_trust';

    protected function setKeysForSaveQuery($query): Builder
    {
        return $query->where('member_type', $this->getRawOriginal('member_type') ?? $this->getAttribute('member_type'))
            ->where('member_id', $this->getRawOriginal('member_id') ?? $this->getAttribute('member_id'));
    }

    protected $primaryKey = 'member_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'level' => 'integer',
            'posts_read' => 'integer',
            'replies' => 'integer',
            'likes_received' => 'integer',
            'last_recalc_at' => 'datetime',
        ];
    }

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    /**
     * Restrict to a single member's band — the unique-row lookup behind the trust read
     * and the administered upsert.
     *
     * @param  Builder<ForumMemberTrust>  $query
     * @return Builder<ForumMemberTrust>
     */
    public function scopeForMember(Builder $query, ActorRef $memberId): Builder
    {
        return $query->where('member_type', $memberId->type)->where('member_id', $memberId->id);
    }
}
