<?php

declare(strict_types=1);

namespace Chatom\Pins\Internal\Http\Resources;

use Chatom\Http\Resources\Concerns\CollectsCursorPages;
use Chatom\Messages\Http\Resources\MessageResource;
use Chatom\Pins\Data\PinView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;
use Packman\Attributes\Internal;

#[Internal]
final class PinResource extends JsonResource
{
    use CollectsCursorPages;

    public function __construct(PinView $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var PinView $view */
        $view = $this->resource;

        return [
            'id' => $view->id,
            'channel_id' => $view->channel->value,
            'message_id' => $view->message->value,
            'message' => $view->messageView === null ? new MissingValue : MessageResource::make($view->messageView),
            'pinned_by' => ['type' => $view->pinnedBy->type, 'id' => $view->pinnedBy->id],
            'pinned_at' => $view->pinnedAt->format(DATE_ATOM),
        ];
    }
}
