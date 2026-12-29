<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Models;

use Chatom\Forum\Moderation\Internal\Models\UsesForumSpace;
use Chatom\Spaces\Models\Concerns\HasChatomKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

/**
 * One taxonomy constraint a category places on a tag-group: whether a tag from the
 * group is required, the allowed count window (min/max), whether the group is
 * exclusive (at most one tag), and the display order. The applied tags of a topic
 * placed in the category are validated against the full rule set on create/update —
 * a violation is a 422, never a silent drop.
 *
 * @property int|string $id
 * @property int|string $category_id
 * @property int|string $tag_group_id
 * @property bool $required
 * @property int|null $min_count
 * @property int|null $max_count
 * @property bool $exclusive
 * @property int $display_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static> query()
 */
#[Internal]
final class ForumCategoryTagRule extends Model
{
    use HasChatomKey, UsesForumSpace {
        UsesForumSpace::getConnectionName insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
        UsesForumSpace::chatomIdStrategyKey insteadof \Chatom\Spaces\Models\Concerns\HasChatomKey;
    }

    protected string $forumTable = 'category_tag_rules';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'category_id',
        'tag_group_id',
        'required',
        'min_count',
        'max_count',
        'exclusive',
        'display_order',
    ];

    public function getTable(): string
    {
        return $this->forumSpace()?->table($this->forumTable) ?? 'chatom_forum_'.$this->forumTable;
    }

    protected static function booted(): void
    {
        self::saving(function (self $rule): void {
            $min = $rule->min_count;
            $max = $rule->max_count;

            if (($min !== null && $min < 0) || ($max !== null && $max < 0) || ($min !== null && $max !== null && $max < $min)) {
                throw ValidationException::withMessages([
                    'min_count' => ['Tag-rule bounds must be non-negative and max_count must be at least min_count.'],
                ]);
            }
        });
    }

    /**
     * The tag-group this rule constrains.
     *
     * @return BelongsTo<ForumTagGroup, $this>
     */
    public function tagGroup(): BelongsTo
    {
        return $this->belongsTo(related: ForumTagGroup::class, foreignKey: 'tag_group_id', ownerKey: 'id');
    }

    /**
     * Restrict to the rules of a single category, in display order — the rule set
     * applied when validating a topic's tags against its category.
     *
     * @param  Builder<ForumCategoryTagRule>  $query
     * @return Builder<ForumCategoryTagRule>
     */
    public function scopeForCategory(Builder $query, string $categoryId): Builder
    {
        return $query->where('category_id', $categoryId)->orderBy('display_order');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'required' => 'boolean',
            'min_count' => 'integer',
            'max_count' => 'integer',
            'exclusive' => 'boolean',
            'display_order' => 'integer',
        ];
    }
}
