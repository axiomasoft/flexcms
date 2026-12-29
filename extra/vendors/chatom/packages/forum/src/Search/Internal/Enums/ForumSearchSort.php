<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Enums;

use Packman\Attributes\Internal;

/**
 * The sort modes behind GET /forum/search?sort= (plan §notif_search_seo).
 *
 *   recent    → (created_at DESC, message_id DESC)   the DEFAULT, cursor-safe order
 *   relevance → FTS rank DESC, tie-broken by (created_at DESC, message_id DESC)
 *
 * CURSOR SAFETY is the load-bearing constraint. `recent` orders over REAL, non-null,
 * cursor-addressable columns on chatom_forum_search_document (created_at, message_id
 * PK), so it cursorPaginates portably and stably across PostgreSQL/MySQL/SQLite.
 *
 * `relevance` is PostgreSQL-ONLY (it needs ts_rank over the tsvector) and is NOT
 * cursor-paginated: a rank is a computed expression, not a stored cursor-addressable
 * column, so it degrades to a bounded top-N (no cursor). On any non-pgsql driver a
 * relevance request FALLS BACK to `recent` — the portable default — so the endpoint
 * behaves identically everywhere the tests run. The default therefore always stays the
 * cursor-safe `recent`.
 */
#[Internal]
enum ForumSearchSort: string
{
    case Recent = 'recent';
    case Relevance = 'relevance';

    /**
     * The sort for a request value, defaulting to the cursor-safe Recent when absent
     * or unknown — an unrecognised ?sort never errors and never breaks the cursor.
     */
    public static function fromRequest(?string $value): self
    {
        if ($value === null || $value === '') {
            return self::Recent;
        }

        return self::tryFrom($value) ?? self::Recent;
    }
}
