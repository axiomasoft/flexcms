<?php

declare(strict_types=1);

namespace Chatom\Mentions\Internal\Http\Resources;

use Chatom\Http\Resources\Concerns\CollectsCursorPages;
use Chatom\Mentions\Data\MentionView;
use Chatom\Messages\Http\Resources\MessageResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;
use Packman\Attributes\Internal;

#[Internal]
final class MentionResource extends JsonResource
{
    use CollectsCursorPages;

    public function __construct(MentionView $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var MentionView $view */
        $view = $this->resource;

        return [
            'id' => $view->id,
            'message_id' => $view->message->value,
            'message' => $view->messageView === null ? new MissingValue : MessageResource::make($view->messageView),
            'created_at' => $view->createdAt->format(DATE_ATOM),
        ];
    }
}
