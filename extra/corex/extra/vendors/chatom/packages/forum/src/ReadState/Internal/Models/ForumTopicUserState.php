<?php

declare(strict_types=1);

namespace Chatom\Forum\ReadState\Internal\Models;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * One viewer's read watermark on one topic: a single (member_id, channel_id) row in
 * `chatom_forum_topic_user_state`. last_seen_post_number is a FORWARD-ONLY
 * high-watermark — the highest post ordinal the viewer has read — never moved
 * backwards. The composite primary key (member_id, channel_id) is the
 * one-row-per-(viewer, topic) rule as a database constraint, the unique key the
 * race-safe forward-only upsert in PersistMarkRead targets.
 *
 * This is forum read-tracking, DISTINCT from chat's core last_read pointer
 * (channel_members.last_read_at): a forum derives unread/new-since from a high-water
 * post ordinal, not a single message cursor. The aggregate the indicator compares
 * against (the topic's latest post ordinal) is read from the forum messages, never
 * stored here.
 *
 * The model owns no surrogate key (composite PK), so it disables incrementing and
 * declares no single keyType.
 *
 * @property string $member_type
 * @property string $member_id
 * @property int|string $channel_id
 * @property int $last_seen_post_number
 * @property int|string|null $last_seen_message_id
 * @property string|null $last_seen_created_at
 * @property Carbon|null $last_read_at
 * @property string $notification_level
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumTopicUserState extends Model
{
    use UsesForumSpace;

    protected string $forumTable = 'topic_user_state';

    public $incrementing = false;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_seen_post_number' => 'integer',
            'last_read_at' => 'datetime',
        ];
    }

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    /**
     * Restrict to a single viewer's watermarks — the member whose read state this is.
     *
     * @param  Builder<ForumTopicUserState>  $query
     * @return Builder<ForumTopicUserState>
     */
    public function scopeForMember(Builder $query, ActorRef $memberId): Builder
    {
        return $query->where('member_type', $memberId->type)->where('member_id', $memberId->id);
    }

    /**
     * Restrict to the watermark of a single viewer on a single topic — the unique-row
     * lookup behind the forward-only upsert.
     *
     * @param  Builder<ForumTopicUserState>  $query
     * @return Builder<ForumTopicUserState>
     */
    public function scopeForWatermark(Builder $query, ActorRef $memberId, string $channelId): Builder
    {
        return $query->where('member_type', $memberId->type)->where('member_id', $memberId->id)->where('channel_id', $channelId);
    }
}
