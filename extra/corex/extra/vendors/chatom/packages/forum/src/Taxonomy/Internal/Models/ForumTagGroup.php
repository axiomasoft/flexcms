<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Models;

use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * A named bundle of tags. Category↔tag rules (required/min/max/exclusive) are
 * expressed PER GROUP, not per individual tag, so a category can say e.g. "exactly
 * one tag from the 'topic type' group is required". `parent_tag_id` optionally roots
 * the group under a parent tag (a facet tree's node).
 *
 * @property int|string $id
 * @property string $name
 * @property string|null $parent_tag_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumTagGroup extends Model
{
    use HasChatomKey, UsesForumSpace {
        UsesForumSpace::getConnectionName insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
        UsesForumSpace::chatomIdStrategyKey insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
    }

    protected string $forumTable = 'tag_groups';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'parent_tag_id',
    ];

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    /**
     * The optional parent tag this group is rooted under.
     *
     * @return BelongsTo<ForumTag, $this>
     */
    public function parentTag(): BelongsTo
    {
        return $this->belongsTo(related: ForumTag::class, foreignKey: 'parent_tag_id', ownerKey: 'id');
    }

    /**
     * The tags that belong to this group, via the membership pivot.
     *
     * @return BelongsToMany<ForumTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(
            related: ForumTag::class,
            table: (new ForumTagGroupMember)->getTable(),
            foreignPivotKey: 'tag_group_id',
            relatedPivotKey: 'tag_id',
        );
    }
}
