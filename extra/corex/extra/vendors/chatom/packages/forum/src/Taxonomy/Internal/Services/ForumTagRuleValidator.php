<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Services;

use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumCategoryTagRule;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Chatom\Forum\Taxonomy\Internal\Persistence\ForumCategoryTagRuleReadRepository;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

/**
 * Read-only evaluator that validates a topic's APPLIED tags against the
 * category↔tag-group rules of the category it is placed in (required / min / max /
 * exclusive, per tag group). A violation throws a ValidationException (the controller
 * surfaces it as 422). No persistence, no Request — a pure evaluator (canon:
 * *Service read-only).
 *
 * It does NOT decide visibility and does NOT check the restricted-tag grant — those
 * are separate concerns (category ACL and ManageTags respectively). This service
 * answers only "is this tag combination structurally valid for this category".
 */
#[Internal]
final readonly class ForumTagRuleValidator
{
    public function __construct(
        private ForumCategoryTagRuleReadRepository $rules,
    ) {}

    /**
     * Validate the applied tags against the placement category's rules. A topic with
     * no category has no tag-group rules to satisfy, so any tag set passes the rule
     * check (the restricted-tag grant is still enforced elsewhere).
     *
     * @param  Collection<int, ForumTag>  $appliedTags
     *
     * @throws ValidationException
     */
    public function validate(?ForumCategory $category, Collection $appliedTags): void
    {
        if (! $category instanceof ForumCategory) {
            return;
        }

        $appliedIds = $appliedTags->map(static fn (ForumTag $tag): string => (string) $tag->id)->all();

        foreach ($this->rules->forCategory((string) $category->id) as $rule) {
            $group = $rule->tagGroup;

            if ($group === null) {
                continue;
            }

            /** @var array<int, string> $groupTagIds */
            $groupTagIds = $group->tags->map(static fn (ForumTag $tag): string => (string) $tag->id)->all();

            $matched = count(array_intersect($appliedIds, $groupTagIds));

            $this->assertRequired(rule: $rule, matched: $matched, groupName: $group->name);
            $this->assertMin(rule: $rule, matched: $matched, groupName: $group->name);
            $this->assertMax(rule: $rule, matched: $matched, groupName: $group->name);
            $this->assertExclusive(rule: $rule, matched: $matched, groupName: $group->name);
        }
    }

    private function assertRequired(ForumCategoryTagRule $rule, int $matched, string $groupName): void
    {
        if ($rule->required && $matched < 1) {
            $this->fail("At least one tag from the \"{$groupName}\" group is required.");
        }
    }

    private function assertMin(ForumCategoryTagRule $rule, int $matched, string $groupName): void
    {
        if ($rule->min_count !== null && $matched < $rule->min_count) {
            $this->fail("At least {$rule->min_count} tag(s) from the \"{$groupName}\" group are required.");
        }
    }

    private function assertMax(ForumCategoryTagRule $rule, int $matched, string $groupName): void
    {
        if ($rule->max_count !== null && $matched > $rule->max_count) {
            $this->fail("At most {$rule->max_count} tag(s) from the \"{$groupName}\" group are allowed.");
        }
    }

    private function assertExclusive(ForumCategoryTagRule $rule, int $matched, string $groupName): void
    {
        if ($rule->exclusive && $matched > 1) {
            $this->fail("Only one tag from the \"{$groupName}\" group may be applied.");
        }
    }

    /**
     * @throws ValidationException
     */
    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['tags' => $message]);
    }
}
