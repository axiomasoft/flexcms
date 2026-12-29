<?php

declare(strict_types=1);

namespace Chatom\Members\Internal\Http\Resources;

use Chatom\Http\Resources\Concerns\CollectsCursorPages;
use Chatom\Members\Data\MemberView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Attributes\Internal;

#[Internal]
final class MemberResource extends JsonResource
{
    use CollectsCursorPages;

    public function __construct(MemberView $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var MemberView $view */
        $view = $this->resource;

        return [
            'channel_id' => $view->channel->value,
            'member' => ['type' => $view->actor->type, 'id' => $view->actor->id],
            'role' => $view->role->value,
            'notifications' => $view->notifications === 'all',
            'joined_at' => $view->joinedAt->format(DATE_ATOM),
            'left_at' => $view->leftAt?->format(DATE_ATOM),
            'muted_until' => $view->mutedUntil?->format(DATE_ATOM),
            'last_read_at' => $view->lastReadAt?->format(DATE_ATOM),
            'last_read_message_id' => $view->lastReadMessage?->value,
        ];
    }
}
