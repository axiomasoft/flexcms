<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Models;

use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTopicTag;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;
use Packman\Attributes\Internal;

/**
 * The forum-specific 1:1 sidecar of a `forum_topic` channel. It does NOT own its
 * own surrogate key: channel_id is BOTH the primary key and a cascade FK to
 * channels.id, so a topic is exactly the forum facet of its channel and dies with
 * it. All conversational state (posts, members, last-message pointer) stays on the
 * channel/message core; this row holds only the forum overlay — slug, the first
 * post pointer, the accepted-answer pointer, ranking scores and moderation
 * timestamps.
 *
 * @property int|string $channel_id
 * @property string $slug
 * @property int|string|null $first_message_id
 * @property int|string|null $accepted_message_id
 * @property Carbon|null $accepted_at
 * @property string|null $accepted_by_member_type
 * @property string|null $accepted_by_member_id
 * @property string $forum_mode
 * @property string|null $sort_mode
 * @property int $view_count
 * @property Carbon|null $pinned_at
 * @property Carbon|null $closed_at
 * @property int|string|null $category_id
 * @property float $hot_score
 * @property float $top_score
 * @property string $hot_rank_key
 * @property string $top_rank_key
 * @property bool $needs_rerank
 * @property Carbon|null $score_updated_at
 * @property array<string, mixed>|null $seo_meta
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumTopic extends Model
{
    use HasChatomKey, UsesForumSpace {
        UsesForumSpace::getConnectionName insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
        UsesForumSpace::chatomIdStrategyKey insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
    }

    protected string $forumTable = 'topics';

    protected $primaryKey = 'channel_id';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * Explicit allow-list (security canon). Every attribute is built server-side by
     * PersistCreateTopic / the forum store repository — request data never reaches
     * this model — but an explicit list keeps that guarantee enforced if a future
     * caller ever passes an attribute bag through fill().
     *
     * @var list<string>
     */
    protected $fillable = [
        'channel_id',
        'slug',
        'first_message_id',
        'accepted_message_id',
        'accepted_at',
        'accepted_by_member_type',
        'accepted_by_member_id',
        'forum_mode',
        'sort_mode',
        'view_count',
        'pinned_at',
        'closed_at',
        'category_id',
        'hot_score',
        'top_score',
        'hot_rank_key',
        'top_rank_key',
        'needs_rerank',
        'score_updated_at',
        'seo_meta',
    ];

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    /**
     * Restrict to a single topic by its public slug — the canonical read key for
     * the GET endpoint. A reusable predicate so the slug lookup lives in one place.
     *
     * @param  Builder<ForumTopic>  $query
     * @return Builder<ForumTopic>
     */
    public function scopeWithSlug(Builder $query, string $slug): Builder
    {
        return $query->where('slug', $slug);
    }

    /**
     * The category this topic is placed in — the security/visibility boundary of
     * the taxonomy. Nullable: an uncategorised topic lives at the root.
     *
     * @return BelongsTo<ForumCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(related: ForumCategory::class, foreignKey: 'category_id', ownerKey: 'id');
    }

    /**
     * The applied tags of this topic, via the topic-tags pivot keyed by channel_id.
     * Tags are facets only — they NEVER change the topic's visibility.
     *
     * @return BelongsToMany<ForumTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(
            related: ForumTag::class,
            table: (new ForumTopicTag)->getTable(),
            foreignPivotKey: 'channel_id',
            relatedPivotKey: 'tag_id',
            parentKey: 'channel_id',
            relatedKey: 'id',
        );
    }

    /**
     * Restrict the list to topics placed in the category with the given id — the
     * category filter behind GET /forum/topics?category=.
     *
     * @param  Builder<ForumTopic>  $query
     * @return Builder<ForumTopic>
     */
    public function scopeInCategory(Builder $query, string $categoryId): Builder
    {
        return $query->where('category_id', $categoryId);
    }

    /**
     * Restrict the list to topics carrying the tag with the given id — the tag
     * filter behind GET /forum/topics?tag=. A tag filters which topics appear; it
     * NEVER widens or narrows VISIBILITY (that is the category ACL's job).
     *
     * @param  Builder<ForumTopic>  $query
     * @return Builder<ForumTopic>
     */
    public function scopeWithTag(Builder $query, string $tagId): Builder
    {
        return $query->whereHas('tags', function (Builder $tags) use ($tagId): void {
            $tags->whereKey($tagId);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'accepted_at' => 'datetime',
            'view_count' => 'integer',
            'pinned_at' => 'datetime',
            'closed_at' => 'datetime',
            'hot_score' => 'float',
            'top_score' => 'float',
            'needs_rerank' => 'boolean',
            'score_updated_at' => 'datetime',
            'seo_meta' => 'array',
        ];
    }
}
