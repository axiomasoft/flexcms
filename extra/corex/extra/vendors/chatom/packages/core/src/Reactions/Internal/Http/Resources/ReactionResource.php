<?php

declare(strict_types=1);

namespace Chatom\Reactions\Internal\Http\Resources;

use Chatom\Reactions\Data\ReactionEntryView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Attributes\Internal;

#[Internal]
final class ReactionResource extends JsonResource
{
    public function __construct(ReactionEntryView $resource)
    {
        parent::__construct($resource);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var ReactionEntryView $view */
        $view = $this->resource;

        return [
            'id' => $view->id,
            'message_id' => $view->message->value,
            'reactor' => ['type' => $view->actor->type, 'id' => $view->actor->id],
            'emoji' => $view->emoji,
            'created_at' => $view->createdAt?->format(DATE_ATOM),
        ];
    }
}
