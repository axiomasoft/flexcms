<?php

declare(strict_types=1);

namespace Chatom\Forum\Internal\Pipeline\Facts;

use Chatom\Forum\Taxonomy\Internal\Models\ForumCategory;
use Chatom\Forum\Taxonomy\Internal\Models\ForumTag;
use Illuminate\Database\Eloquent\Collection;
use Packman\Attributes\Internal;

/** Blackboard fact: the placement category and the tags of a topic about to open, resolved and grant-checked. */
#[Internal]
final readonly class ResolvedTaxonomy
{
    /** @param  Collection<int, ForumTag>  $tags */
    public function __construct(
        public ?ForumCategory $category,
        public Collection $tags,
    ) {}
}
