<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Models;

use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Chatom\Forum\Taxonomy\Internal\Services\ForumTaxonomyGraph;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * A forum category — the security/visibility/IA boundary of the taxonomy
 * (category-first model). A category names WHERE a topic lives and, via the
 * category ACL, WHO may view/create/reply/moderate/manage_tags in it. Tags are
 * cross-cutting facets layered on top and NEVER change visibility.
 *
 * Categories form a tree via the nullable self-FK parent_id. `config` is a jsonb
 * escape hatch for per-category tunables (e.g. the category ACL role map resolved
 * by ForumCategoryAccess) without a column-per-knob explosion.
 *
 * @property int|string $id
 * @property int|string|null $parent_id
 * @property string $slug
 * @property string $title
 * @property int $position
 * @property array<string, mixed>|null $config
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumCategory extends Model
{
    use HasChatomKey, UsesForumSpace {
        UsesForumSpace::getConnectionName insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
        UsesForumSpace::chatomIdStrategyKey insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
    }
    use WritesTaxonomyTree;

    protected string $forumTable = 'categories';

    /**
     * Server-built allow-list (security canon): category rows are written by the
     * taxonomy store repository, never filled from raw request data.
     *
     * @var list<string>
     */
    protected $fillable = [
        'parent_id',
        'slug',
        'title',
        'position',
        'config',
    ];

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    protected static function booted(): void
    {
        self::saving(function (self $category): void {
            resolve(ForumTaxonomyGraph::class)->assertParent($category);
        });
    }

    /**
     * The parent category in the tree, or null for a root category.
     *
     * @return BelongsTo<ForumCategory, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(related: self::class, foreignKey: 'parent_id', ownerKey: 'id');
    }

    /**
     * Restrict to a single category by its public slug — the canonical lookup key
     * for filtering the topic list and for category-rule resolution.
     *
     * @param  Builder<ForumCategory>  $query
     * @return Builder<ForumCategory>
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
            'position' => 'integer',
            'config' => 'array',
        ];
    }
}
