<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Http\Controllers;

use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Http\Internal\Controllers\Controller;
use Chatom\Http\Internal\Requests\BodylessRequest;
use Chatom\Http\Resources\CursorResourceCollection;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\Messages\Models\Message;
use Chatom\Pins\Internal\Http\Resources\PinResource;
use Chatom\Pins\Internal\Services\PinService;
use Chatom\Pins\Internal\Views\PinViewMapper;
use Chatom\Pins\Models\Pin;
use Chatom\Support\Internal\Values;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\CursorPaginator;
use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Thin HTTP entry for pins: pin/unpin through PinService (which owns the
 * membership + PinMessage grant rule via SenderAuthorization), the channel pin
 * list through PinService with a view-authorized membership check, message/channel
 * lookups through the read repository/service, responses through PinResource. No
 * Eloquent calls and no re-implemented authorization here.
 */
#[Internal]
final class PinController extends Controller
{
    public function __construct(
        private readonly PinService $pins,
        private readonly ChannelService $channels,
        private readonly MessageRepository $messages,
        private readonly PinViewMapper $views,
    ) {}

    /**
     * Pin a message in its channel (write). The pin rule is enforced by the service
     * (ActionNotAllowedException -> 403 for a member without the grant).
     */
    public function store(BodylessRequest $request, string $message): JsonResponse
    {
        $model = $this->resolveMessage($request, $message);

        $pin = $this->pins->pin(
            message: $model,
            actor: $this->actor($request),
        );

        return PinResource::make($this->views->map($pin))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Unpin a message from its channel (write, idempotent).
     */
    public function destroy(BodylessRequest $request, string $message): Response
    {
        $model = $this->resolveMessage($request, $message);

        $this->pins->unpin(
            message: $model,
            actor: $this->actor($request),
        );

        return response()->noContent();
    }

    /**
     * Cursor-paginated pins of a channel (read, view-authorized). Listing pins only
     * requires the actor to be able to view the channel.
     */
    public function index(Request $request, string $channel): CursorResourceCollection
    {
        $model = $this->resolveChannel($request, $channel);

        $pins = $this->pins->pinsFor(
            channel: $model,
            cursor: $this->cursor($request, $this->listScope($request, 'pins', Values::string($model->getKey()))),
            limit: $this->paginationLimit($request),
            viewer: $this->actor($request),
        );

        /** @var CursorPaginator<int, Pin> $pins */
        return CursorResourceCollection::project($pins, PinResource::class, $this->views->mapMany($pins->items()));
    }

    /**
     * Resolve a route-bound message through the read repository (space-aware), 404
     * on absence.
     */
    private function resolveMessage(Request $request, string $id): Message
    {
        return $this->visibleMessageOrFail($request, $this->messages->find(id: $id, space: $this->space($request)), $id);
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
