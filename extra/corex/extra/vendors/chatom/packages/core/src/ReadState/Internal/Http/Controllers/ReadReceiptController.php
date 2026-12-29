<?php

declare(strict_types=1);

namespace Chatom\ReadState\Internal\Http\Controllers;

use Chatom\Channels\Internal\Services\ChannelService;
use Chatom\Channels\Models\Channel;
use Chatom\Http\Internal\Controllers\Controller;
use Chatom\Messages\Internal\Contracts\MessageRepository;
use Chatom\ReadState\Internal\Http\Requests\MarkReadRequest;
use Chatom\ReadState\Internal\Services\ReadReceiptService;
use Chatom\Support\Internal\Values;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Packman\Attributes\Internal;

/**
 * Thin HTTP entry for read receipts (cursor model): markRead advances the
 * member's cursor through ReadReceiptService; unread reports the count. Channel
 * lookups go through the service, message lookups through the read repository.
 * No Eloquent calls here.
 */
#[Internal]
final class ReadReceiptController extends Controller
{
    public function __construct(
        private readonly ReadReceiptService $readState,
        private readonly ChannelService $channels,
        private readonly MessageRepository $messages,
    ) {}

    /**
     * Mark a channel read up to a message (write, view-authorized).
     */
    public function store(MarkReadRequest $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);

        $actor = $this->actor($request);

        $upToId = $request->upToMessageId();
        $upTo = $upToId === null
            ? null
            : $this->messages->find(id: $upToId, space: $this->space($request));

        $this->readState->markRead(
            channel: $model,
            reader: $actor,
            upTo: $upTo,
            requestedMessageId: $upToId,
        );

        return new JsonResponse([
            'channel_id' => Values::string($model->getKey()),
            'unread_count' => $this->readState->unreadCount(channel: $model, actor: $actor),
        ]);
    }

    /**
     * The actor's unread count in a channel (read, view-authorized).
     */
    public function unread(Request $request, string $channel): JsonResponse
    {
        $model = $this->resolveChannel($request, $channel);

        $actor = $this->actor($request);

        return new JsonResponse([
            'channel_id' => Values::string($model->getKey()),
            'unread_count' => $this->readState->unreadCount(channel: $model, actor: $actor),
        ]);
    }

    private function resolveChannel(Request $request, string $id): Channel
    {
        return $this->visibleChannelOrFail($request, $this->channels->find(id: $id, space: $this->space($request)), $id);
    }
}
