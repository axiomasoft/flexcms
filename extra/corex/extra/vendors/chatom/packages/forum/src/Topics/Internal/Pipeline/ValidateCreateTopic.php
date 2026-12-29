<?php

declare(strict_types=1);

namespace Chatom\Forum\Topics\Internal\Pipeline;

use Chatom\Forum\Internal\Pipeline\Facts\ResolvedTaxonomy;
use Chatom\Forum\Taxonomy\Internal\Services\ForumTagRuleValidator;
use Chatom\Operations\Pipeline\OperationContext;
use Chatom\Operations\Pipeline\Stage;
use Packman\Attributes\Internal;

/** forum.create-topic / Validate: the category <-> tag-group rules over the resolved taxonomy (a violation is a 422). */
#[Internal]
final readonly class ValidateCreateTopic implements Stage
{
    public function __construct(private ForumTagRuleValidator $ruleValidator) {}

    public function handle(OperationContext $context): void
    {
        $taxonomy = $context->get(ResolvedTaxonomy::class);

        $this->ruleValidator->validate(category: $taxonomy->category, appliedTags: $taxonomy->tags);
    }
}
