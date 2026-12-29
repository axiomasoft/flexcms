<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Persistence;

use Chatom\Forum\Taxonomy\Internal\Models\ForumCategoryTagRule;
use Illuminate\Database\Eloquent\Collection;
use Packman\Attributes\Internal;

/**
 * Read side of the category↔tag-group rules. Loads the rule set a category places on
 * topic tags, with each rule's group tags eager-loaded so the validator can match
 * applied tags against the group without an N+1. Opens no transactions, no mutations.
 */
#[Internal]
final readonly class ForumCategoryTagRuleReadRepository
{
    /**
     * The rules of a category, in display order, with each rule's tag-group and that
     * group's member tags eager-loaded — the full input the TagRuleValidator needs to
     * enforce required/min/max/exclusive per group.
     *
     * @return Collection<int, ForumCategoryTagRule>
     */
    public function forCategory(string $categoryId): Collection
    {
        return ForumCategoryTagRule::query()
            ->forCategory($categoryId)
            ->with('tagGroup.tags')
            ->get();
    }
}
