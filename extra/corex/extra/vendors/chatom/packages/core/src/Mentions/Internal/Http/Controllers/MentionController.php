<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Http\Controllers;

use Chatom\Http\Internal\Controllers\Controller;
use Chatom\Http\Resources\CursorResourceCollection;
use Chatom\Mentions\Internal\Http\Resources\MentionResource;
use Chatom\Mentions\Internal\Services\MentionService;
use Chatom\Mentions\Internal\Views\MentionViewMapper;
use Chatom\Mentions\Models\Mention;
use Illuminate\Http\Request;
use Illuminate\Pagination\CursorPaginator;
use Packman\Attributes\Internal;

/**
 * Thin HTTP entry for the mentions-inbox: the acting Actor's own
 * mentions, cursor-paginated, through MentionService and out via MentionResource.
 * No Eloquent calls here. Authorization is implicit: the inbox is scoped to the
 * actor (actor_id = the actor), so there is no extra grant beyond the chatom.user
 * middleware having resolved the actor (it 401s otherwise).
 */
#[Internal]
final class MentionController extends Controller
{
    public function __construct(
        private readonly MentionService $mentions,
        private readonly MentionViewMapper $views,
    ) {}

    /**
     * Cursor-paginated mentions of the acting Actor, newest first (read).
     */
    public function index(Request $request): CursorResourceCollection
    {
        $mentions = $this->mentions->forActor(
            actor: $this->actor($request),
            cursor: $this->listingCursor($request, 'mentions'),
            limit: $this->paginationLimit($request),
            space: $this->space($request),
        );

        /** @var CursorPaginator<int, Mention> $mentions */
        return CursorResourceCollection::project($mentions, MentionResource::class, $this->views->mapMany($mentions->items()));
    }
}
