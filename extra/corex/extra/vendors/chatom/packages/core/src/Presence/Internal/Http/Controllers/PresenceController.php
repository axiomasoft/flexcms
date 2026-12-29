<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Http\Controllers;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Presence\Internal\Http\Requests\PresenceWriteRequest;
use Chatom\Realtime\Contracts\Realtime;
use Chatom\Realtime\Data\Heartbeat;
use Chatom\Realtime\Data\OnlineIn;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller as HttpController;
use Packman\Attributes\Internal;

/**
 * Thin HTTP entry for presence (ephemeral): heartbeat refreshes the actor's
 * online key through PresenceService; online lists the channel members currently
 * online. Channel lookup goes through the service; no Eloquent calls here.
 */
#[Internal]
final class PresenceController extends HttpController
{
    use ResolvesChatomHttp;

    public function __construct(
        private readonly ChannelRepository $channels,
        private readonly Realtime $realtime,
        private readonly ActorDirectory $actors,
    ) {}

    /**
     * Refresh the actor's online heartbeat (ephemeral).
     */
    public function heartbeat(PresenceWriteRequest $request): Response
    {
        $this->realtime->heartbeat(new Heartbeat($this->actors->refOf($this->actor($request))));

        return response()->noContent();
    }

    /**
     * The ids of a channel's members currently online (read, view-authorized).
     */
    public function online(Request $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);
        /** @var int|string $channelId Persisted channel primary key. */
        $channelId = $model->getKey();
        $space = $this->space($request);

        return new JsonResponse([
            'channel_id' => (string) $channelId,
            'online' => array_map(
                static fn (ActorRef $actor): array => ['type' => $actor->type, 'id' => $actor->id],
                $this->realtime->online(new OnlineIn(
                    ChannelId::from($channelId),
                    $space === null ? null : SpaceId::from($space),
                )),
            ),
        ]);
    }

    private function resolveChannel(Request $request, string $id): Channel
    {
        return $this->visibleChannelOrFail($request, $this->channels->find(id: $id, space: $this->space($request)), $id);
    }
}
