<?php

declare(strict_types=1);

namespace Chatom\Forum\Taxonomy\Internal\Enums;

use Packman\Attributes\Internal;

/**
 * The semantic kind of a forum tag. Tags are cross-cutting facets/workflow — NOT a
 * security boundary (the CATEGORY is, per the category-first model). The type is a
 * pure classification used by the UI and by tag-group rules; it never changes a
 * topic's visibility.
 *
 *   - facet:           a free cross-cutting label (the default).
 *   - topic_type:      classifies the topic kind (question, announcement, …).
 *   - pseudo_category:  a tag rendered like a category in navigation without being
 *                      a security boundary.
 *   - workflow:        a moderation/lifecycle state (solved, needs-review, …).
 *   - audience:        targets a reader segment (beginners, maintainers, …).
 */
#[Internal]
enum ForumTagType: string
{
    case Facet = 'facet';
    case TopicType = 'topic_type';
    case PseudoCategory = 'pseudo_category';
    case Workflow = 'workflow';
    case Audience = 'audience';
}
