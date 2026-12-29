<?php

declare(strict_types=1);

namespace Chatom\Forum\Subscriptions\Internal\Enums;

use Packman\Attributes\Internal;

/**
 * The kind of thing a forum subscription watches (plan §notif). One table covers all
 * three polymorphic targets via (target_type, target_id):
 *
 *   topic    → a single topic; target_id is the topic's CHANNEL id
 *   category → a whole category; target_id is a forum_categories id
 *   tag      → a facet tag; target_id is a forum_tags id
 *
 * The target-existence (and membership, for a topic) is validated by the create/update
 * Authorize stage before the row is written.
 */
#[Internal]
enum ForumSubscriptionTarget: string
{
    case Topic = 'topic';
    case Category = 'category';
    case Tag = 'tag';

    /**
     * The target for a request value, or null when absent/unknown.
     */
    public static function fromRequest(?string $value): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::tryFrom($value);
    }
}
