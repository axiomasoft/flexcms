<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Models;

use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Chatom\Forum\Taxonomy\Internal\Enums\ForumTagType;
use Chatom\Forum\Taxonomy\Internal\Services\ForumTaxonomyGraph;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * A forum tag — a cross-cutting facet/workflow label applied to topics. Tags are
 * NOT a security boundary: a tag NEVER changes who may SEE a topic (the category
 * does). `is_restricted` gates only who may APPLY the tag — applying it requires the
 * forum_topic ManageTags grant; lacking it is a 403, but viewers still see the topic
 * regardless of its tags.
 *
 * Tags form a tree via the nullable self-FK parent_id; `type` classifies the tag
 * (facet/topic_type/pseudo_category/workflow/audience) for UI and rule grouping.
 *
 * @property int|string $id
 * @property int|string|null $parent_id
 * @property string $slug
 * @property string $title
 * @property ForumTagType $type
 * @property bool $is_restricted
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumTag extends Model
{
    use HasChatomKey, UsesForumSpace {
        UsesForumSpace::getConnectionName insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
        UsesForumSpace::chatomIdStrategyKey insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
    }
    use WritesTaxonomyTree;

    protected string $forumTable = 'tags';

    /**
     * Server-built allow-list (security canon): tag rows are written by the
     * taxonomy store repository, never filled from raw request data.
     *
     * @var list<string>
     */
    protected $fillable = [
        'parent_id',
        'slug',
        'title',
        'type',
        'is_restricted',
    ];

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    protected static function booted(): void
    {
        self::saving(function (self $tag): void {
            resolve(ForumTaxonomyGraph::class)->assertParent($tag);
        });
    }

    /**
     * The parent tag in the tree, or null for a root tag.
     *
     * @return BelongsTo<ForumTag, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(related: self::class, foreignKey: 'parent_id', ownerKey: 'id');
    }

    /**
     * Restrict to a single tag by its public slug — the canonical lookup key for
     * filtering the topic list.
     *
     * @param  Builder<ForumTag>  $query
     * @return Builder<ForumTag>
     */
    public function scopeWithSlug(Builder $query, string $slug): Builder
    {
        return $query->where('slug', $slug);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ForumTagType::class,
            'is_restricted' => 'boolean',
        ];
    }
}
