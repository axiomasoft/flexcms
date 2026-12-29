<?php

declare(strict_types=1);

namespace Chatom\Forum\Search\Internal\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Forum\Search\Internal\Enums\ForumSearchSort;
use Packman\Attributes\Internal;

/**
 * The resolved forum-search criteria the read repository executes — the facets already
 * lowered from request slugs to ids by the controller, so the repository takes only
 * ids/scalars (never a Request, never a raw slug). A null facet means "not filtered";
 * a facet whose slug resolved to nothing is represented by ForumSearchQuery::noMatch()
 * (an impossible id) so an unknown ?category=/?tag= yields an empty page rather than
 * silently widening the result.
 *
 * A plain readonly command DTO (mirrors CastVoteCommand): it is always BUILT with named
 * arguments from the already-resolved request, never hydrated via ::from(), so it needs
 * no laravel-data base.
 */
#[Internal]
final readonly class ForumSearchQuery
{
    /** @param list<string>|null $channelIds */
    public function __construct(
        public string $term,
        public ?string $categoryId,
        public ?string $tagId,
        public ?ActorRef $authorId,
        public ?bool $solved,
        public ForumSearchSort $sort,
        public ActorRef $viewer,
        public ?array $channelIds = null,
    ) {}

    /**
     * The sentinel id used when a filter slug resolves to no category/tag: it cannot
     * equal any real key, so the search returns an empty page rather than ignoring the
     * facet.
     */
    public static function noMatch(): string
    {
        return '__chatom_forum_search_no_match__';
    }
}
