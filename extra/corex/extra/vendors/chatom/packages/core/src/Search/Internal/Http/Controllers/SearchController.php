<?php

declare(strict_types=1);

namespace Chatom\Search\Internal\Http\Controllers;

use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Http\Internal\Contract\HistoryCursor;
use Chatom\Http\Internal\Contract\HttpError;
use Chatom\Http\Resources\CursorResourceCollection;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Data\FindMessages;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Search\Internal\Services\SearchService;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as HttpController;
use Packman\Attributes\Internal;

/**
 * Thin HTTP entry for channel-scoped message search: resolves the channel
 * through the space-aware channel service, requires the actor to be able to view
 * it (membership — a non-member gets 403 not_a_member), runs the query through
 * SearchService and returns the hits through MessageResource. No Eloquent calls
 * and no re-implemented authorization here; an empty query just yields an empty
 * result set (the service/driver enforce that).
 */
#[Internal]
final class SearchController extends HttpController
{
    use ResolvesChatomHttp;

    public function __construct(
        private readonly ChannelRepository $channels,
        private readonly SearchService $search,
        private readonly Messages $messageViews,
    ) {}

    /**
     * Search a channel's message bodies (read, view-authorized). Searching only
     * requires the actor to be able to view the channel.
     */
    public function index(Request $request, string $channel): CursorResourceCollection
    {
        $model = $this->resolveChannel($request, $channel);
        $cursor = $this->listingCursor($request, 'search', ['channel' => $channel, 'q' => $this->query($request)]);

        $found = $this->search->search(
            channel: $model,
            viewer: $this->actor($request),
            text: $this->query($request),
            limit: $this->paginationLimit($request),
            cursor: $cursor,
        );
        $scope = $request->attributes->get('chatom_cursor_scope');
        $next = $found->nextCursor !== null && is_string($scope) ? HistoryCursor::wrap($scope, $found->nextCursor) : null;

        return MessageResource::collection($this->messageViews->findMany(new FindMessages(
            messages: array_map(MessageId::from(...), $found->messageIds),
            space: SpaceId::from($model->chatomSpaceId()),
        )))->additional(['meta' => ['cursor' => $next, 'next_cursor' => $next, 'prev_cursor' => null],
            'links' => ['next' => $next === null ? null : $request->fullUrlWithQuery(['cursor' => $next]), 'prev' => null]]);
    }

    /**
     * The search term from the request query string, trimmed to a string (an
     * absent/empty term yields an empty result set downstream).
     */
    private function query(Request $request): string
    {
        $query = $request->input('q');

        if (! is_string($query)) {
            return '';
        }

        if (mb_strlen($query) > 512) {
            HttpError::validation(['q' => ['The search query may not exceed 512 characters.']]);
        }

        return $query;
    }

    /**
     * Resolve a route-bound channel through the service (space-aware read), 404 on
     * absence.
     */
    private function resolveChannel(Request $request, string $id): Channel
    {
        return $this->visibleChannelOrFail($request, $this->channels->find(id: $id, space: $this->space($request)), $id);
    }
}
