<?php

declare(strict_types=1);

namespace Chatom\Presence\Internal\Http\Controllers;

use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Internal\Contracts\ChannelRepository;
use Chatom\Channels\Models\Channel;
use Chatom\Http\Concerns\ResolvesChatomHttp;
use Chatom\Presence\Internal\Http\Requests\PresenceWriteRequest;
use Chatom\Realtime\Contracts\Realtime;
use Chatom\Realtime\Data\StartTyping;
use Chatom\Realtime\Data\StopTyping;
use Chatom\Spaces\Data\SpaceId;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller as HttpController;
use Packman\Attributes\Internal;

/**
 * Thin HTTP entry for typing indicators (ephemeral): start/stop touch the
 * PresenceStore key through TypingService and broadcast over the configured
 * driver (Null = silent). Channel lookup goes through the service; no Eloquent
 * calls here.
 */
#[Internal]
final class TypingController extends HttpController
{
    use ResolvesChatomHttp;

    public function __construct(
        private readonly ChannelRepository $channels,
        private readonly Realtime $realtime,
        private readonly ActorDirectory $actors,
    ) {}

    /**
     * Mark the actor as typing in a channel (ephemeral, view-authorized).
     */
    public function start(PresenceWriteRequest $request, string $channel): Response
    {
        $model = $this->resolveChannel($request, $channel);
        /** @var int|string $channelId Persisted channel primary key. */
        $channelId = $model->getKey();

        $actor = $this->actor($request);
        $space = $this->space($request);

        $this->realtime->startTyping(new StartTyping(
            channel: ChannelId::from($channelId),
            actor: $this->actors->refOf($actor),
            space: $space === null ? null : SpaceId::from($space),
        ));

        return response()->noContent();
    }

    /**
     * Clear the actor's typing state in a channel (ephemeral, view-authorized).
     */
    public function stop(PresenceWriteRequest $request, string $channel): Response
    {
        $model = $this->resolveChannel($request, $channel);
        /** @var int|string $channelId Persisted channel primary key. */
        $channelId = $model->getKey();

        $actor = $this->actor($request);
        $space = $this->space($request);

        $this->realtime->stopTyping(new StopTyping(
            channel: ChannelId::from($channelId),
            actor: $this->actors->refOf($actor),
            space: $space === null ? null : SpaceId::from($space),
        ));

        return response()->noContent();
    }

    private function resolveChannel(Request $request, string $id): Channel
    {
        return $this->visibleChannelOrFail($request, $this->channels->find(id: $id, space: $this->space($request)), $id);
    }
}
