<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Models;

use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

/**
 * Membership pivot binding a tag to a tag-group, with composite PK
 * (tag_group_id, tag_id). A plain pivot row — no surrogate key, no timestamps.
 *
 * @property int|string $tag_group_id
 * @property int|string $tag_id
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumTagGroupMember extends Model
{
    use UsesForumSpace;

    protected string $forumTable = 'tag_group_members';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }
}
