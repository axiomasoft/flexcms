<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Http\Controllers;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Data\PaginationLimits;
use Chatom\Forum\Data\ForumSearchQuery;
use Chatom\Forum\Enums\ForumSearchOrder;
use Chatom\Forum\Internal\Http\Concerns\ResolvesForumSpace;
use Chatom\Forum\Search\Internal\Data\ForumSearchResults;
use Chatom\Forum\Search\Internal\Http\Requests\SearchRequest;
use Chatom\Forum\Search\Internal\Http\Resources\ForumSearchResultResource;
use Chatom\Forum\Search\Internal\Services\ForumSearchReads;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Routing\Controller as HttpController;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Thin HTTP entry for forum search. It resolves the request's facet SLUGS to ids
 * (category/tag) through the taxonomy read repositories, assembles a fully-resolved
 * ForumSearchQuery and hands it to the read-only ForumSearchService, which picks the
 * portable read path (recent cursor page, or a pgsql relevance top-N). Results render as
 * ForumSearchResultResource. No Eloquent calls live here.
 *
 * An unknown ?category=/?tag= slug resolves to a no-match sentinel (empty page), so a
 * bad facet narrows to nothing rather than being silently ignored — the same discipline
 * as the topic list.
 */
#[Internal]
final class ForumSearchController extends HttpController
{
    use ResolvesChatomHttp, ResolvesForumSpace {
        ResolvesForumSpace::space insteadof ResolvesChatomHttp;
    }

    public function __construct(
        private readonly ForumSearchReads $search,
    ) {}

    /**
     * Run a forum search (read). q is the free-text term (FTS on PostgreSQL, a portable
     * LIKE scan on sqlite/mysql); category/tag/author/solved are facets; sort picks the
     * order (default recent = cursor-paginated and stable across pages). Hidden/pending
     * posts are excluded from results (the search visibility gate), except in the
     * channels the viewer moderates, where MessageVisibility::forViewer() decides.
     */
    public function search(SearchRequest $request): JsonResponse
    {
        // Hits come only from topic channels the viewer may view, the boundary of a topic page, so a search never
        // reveals a topic it could not open.
        $cursor = $request->query('cursor');

        if ($cursor !== null && ! is_string($cursor)) {
            throw ValidationException::withMessages(['cursor' => ['The cursor must be a string.']]);
        }

        $author = $request->authorId();

        try {
            ['results' => $results, 'scope' => $scope] = $this->search->results(new ForumSearchQuery(
                space: SpaceId::from($this->space($request)),
                viewer: resolve(ActorDirectory::class)->refOf($this->actor($request)),
                term: $request->term(), categorySlug: $request->categorySlug(), tagSlug: $request->tagSlug(),
                author: $author === null ? null : (str_contains($author, ':') ? ActorRef::parse($author) : ActorRef::of(ActorRef::USER, $author)),
                solved: $request->solved(), sort: ForumSearchOrder::from($request->sort()->value),
                cursor: $cursor, limit: min(100, resolve(PaginationLimits::class)->clamp($this->paginationLimit($request) ?? 20)),
            ));
        } catch (InvalidArgumentException $error) {
            throw ValidationException::withMessages(['query' => [$error->getMessage()]]);
        }
        $request->attributes->set('chatom_cursor_scope', $scope);

        return $this->respond($results, $request);
    }

    /**
     * Render the results envelope: the cursor-paginated collection for the default recent
     * sort (preserving meta.next_cursor so the client can page), or a bare bounded
     * collection for the pgsql relevance top-N (which is deliberately not cursor-paged).
     */
    private function respond(ForumSearchResults $results, SearchRequest $request): JsonResponse
    {
        if ($results->isPaginated() && $results->page instanceof CursorPaginator) {
            return ForumSearchResultResource::collection($results->page)->response($request);
        }

        return ForumSearchResultResource::collection($results->topN ?? collect())->response($request);
    }
}
