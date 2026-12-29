<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Data;

use Chatom\Forum\Search\Internal\Models\ForumSearchDocument;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Collection;
use Packman\Attributes\Internal;

/**
 * The outcome of a forum search: EITHER a cursor-paginated page (the default recent
 * sort, portable and stable across pages) OR a bounded, non-paginated relevance top-N
 * (PostgreSQL only). Exactly one of the two is set — {@see isPaginated()} tells the
 * controller which envelope to render, so the two read paths (cursor vs bounded list)
 * surface through one return type without the controller re-deciding the sort.
 */
#[Internal]
final readonly class ForumSearchResults
{
    /**
     * @param  CursorPaginator<int, ForumSearchDocument>|null  $page
     * @param  Collection<int, ForumSearchDocument>|null  $topN
     */
    private function __construct(
        public ?CursorPaginator $page,
        public ?Collection $topN,
    ) {}

    /**
     * @param  CursorPaginator<int, ForumSearchDocument>  $page
     */
    public static function paginated(CursorPaginator $page): self
    {
        return new self(page: $page, topN: null);
    }

    /**
     * @param  Collection<int, ForumSearchDocument>  $topN
     */
    public static function bounded(Collection $topN): self
    {
        return new self(page: null, topN: $topN);
    }

    public function isPaginated(): bool
    {
        return $this->page instanceof CursorPaginator;
    }
}
