<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Http\Resources;

use Chatom\Channels\Data\ChannelView;
use Chatom\Http\Internal\Resources\Concerns\SendsRevisionTag;
use Chatom\Http\Resources\Concerns\CollectsCursorPages;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Attributes\Internal;

#[Internal]
final class ChannelResource extends JsonResource
{
    use CollectsCursorPages;
    use SendsRevisionTag;

    public function __construct(ChannelView $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ChannelView $view */
        $view = $this->resource;

        return [
            'id' => $view->id->value,
            'type' => $view->type,
            'name' => $view->name,
            'title' => $view->title,
            'frozen' => $view->frozen,
            'revision' => $view->revision,
            'member_count' => $view->memberCount,
            'settings' => $view->settings,
            'extra_data' => $view->extraData,
            'last_message_at' => $view->lastMessageAt?->format(DATE_ATOM),
            'archived_at' => $view->archivedAt?->format(DATE_ATOM),
            'locked_at' => $view->lockedAt?->format(DATE_ATOM),
            'created_at' => $view->createdAt->format(DATE_ATOM),
            'updated_at' => $view->updatedAt->format(DATE_ATOM),
        ];
    }
}
