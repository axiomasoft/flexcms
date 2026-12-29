<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Services;

use Chatom\Forum\Search\Internal\Data\ForumSearchQuery;
use Chatom\Forum\Search\Internal\Data\ForumSearchResults;
use Chatom\Forum\Search\Internal\Enums\ForumSearchSort;
use Chatom\Forum\Search\Internal\Persistence\ForumSearchReadRepository;
use Illuminate\Validation\ValidationException;
use Packman\Attributes\Internal;

/**
 * Read-only evaluator that picks the forum search READ PATH from the resolved criteria,
 * so the controller never re-decides the sort. It persists nothing and takes no Request —
 * only a fully-resolved ForumSearchQuery (facets already lowered to ids upstream) plus
 * the cursor/limit.
 *
 * The sort choice is the whole job: `relevance` runs the PostgreSQL bounded top-N ONLY
 * when the driver supports FTS; on any non-pgsql driver relevance FALLS BACK to the
 * cursor-safe recent page, so the endpoint is portable and its default (recent) is always
 * cursor-paginated and stable across pages.
 */
#[Internal]
final readonly class ForumSearchService
{
    public function __construct(
        private ForumSearchReadRepository $repository,
    ) {}

    /**
     * Run the search and return the matching results as either a cursor page (recent, the
     * default) or a bounded relevance top-N (pgsql only). Relevance on a non-pgsql driver
     * degrades to the recent cursor page.
     */
    public function search(ForumSearchQuery $query, ?string $cursor, int $limit): ForumSearchResults
    {
        if ($query->sort === ForumSearchSort::Relevance && $this->repository->supportsRelevance()) {
            if ($cursor !== null) {
                throw ValidationException::withMessages(['cursor' => ['invalid_cursor']]);
            }

            return ForumSearchResults::bounded($this->repository->relevanceTopN($query, $limit));
        }

        return ForumSearchResults::paginated(
            $this->repository->paginate(query: $query, cursor: $cursor, limit: $limit),
        );
    }
}
