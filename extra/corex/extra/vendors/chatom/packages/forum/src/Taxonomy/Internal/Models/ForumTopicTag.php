<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Models;

use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * The applied-tags pivot binding a topic (by its channel_id) to a tag, with
 * composite PK (channel_id, tag_id). channel_id is a cascade FK to
 * forum_topics.channel_id and tag_id a cascade FK to forum_tags.id, so the row dies
 * with either side.
 *
 * Applying a row is gated by ManageTags only when the tag is_restricted; it NEVER
 * affects who may SEE the topic.
 *
 * @property int|string $channel_id
 * @property int|string $tag_id
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumTopicTag extends Model
{
    use UsesForumSpace;

    protected string $forumTable = 'topic_tags';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    /**
     * Restrict to the applied tags of a single topic (by channel id).
     *
     * @param  Builder<ForumTopicTag>  $query
     * @return Builder<ForumTopicTag>
     */
    public function scopeForTopic(Builder $query, string $channelId): Builder
    {
        return $query->where('channel_id', $channelId);
    }
}
