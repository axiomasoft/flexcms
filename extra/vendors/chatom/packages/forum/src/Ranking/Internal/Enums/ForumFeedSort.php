<?php

declare(strict_types=1);

namespace Chatom\Forum\Ranking\Internal\Enums;

use Packman\Attributes\Internal;

/**
 * The topic feed sort modes behind GET /forum/topics?sort= (plan §ranking). Each maps
 * to an ORDER BY over REAL, non-null, cursor-addressable columns on forum_topics (or
 * the joined channels table for latest) so the cursor is portable across
 * PostgreSQL/MySQL/SQLite and stable across pages — NEVER an orderByRaw or a SELECT
 * alias as the cursor key (that breaks the cursor on PG/MySQL).
 *
 *   hot    → (hot_score DESC, channel_id DESC)     the default Reddit-hot feed
 *   top    → (top_score DESC, channel_id DESC)     all-time cumulative quality
 *   latest → (updated_at DESC, channel_id DESC)    most-recent topic activity
 *   new    → (created_at DESC, channel_id DESC)    newest topics first
 *
 * When ?sort is absent the repository keeps the CURRENT default (created_at DESC),
 * unchanged from before this slice — this enum is only consulted when a sort is given.
 */
#[Internal]
enum ForumFeedSort: string
{
    case Hot = 'hot';
    case Top = 'top';
    case Latest = 'latest';
    case New = 'new';

    /**
     * The sort for a request value, or null when absent/unknown — an unknown ?sort
     * falls back to the unchanged default order rather than erroring.
     */
    public static function fromRequest(?string $value): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::tryFrom($value);
    }
}
