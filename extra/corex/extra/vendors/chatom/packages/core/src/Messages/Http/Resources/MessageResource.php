<?php

declare(strict_types=1);

namespace Chatom\Messages\Http\Resources;

use Chatom\Documents\Internal\Http\Resources\ExtensionResource;
use Chatom\Http\Internal\Resources\Concerns\SendsRevisionTag;
use Chatom\Http\Resources\Concerns\CollectsCursorPages;
use Chatom\Messages\Data\MessageView;
use Chatom\Storage\Data\FileReference;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Serializes an immutable message projection; performs no reads.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class MessageResource extends JsonResource
{
    use CollectsCursorPages;
    use SendsRevisionTag;

    /** @var array<string, mixed> */
    private array $spaceExtras;

    /** @param array<string, mixed>|null $viewerState */
    public function __construct(MessageView $resource, private ?array $viewerState = null)
    {
        parent::__construct($resource);
        $this->spaceExtras = $resource->extra;
    }

    /** @param array<string, mixed> $viewerState */
    public function withViewerState(array $viewerState): self
    {
        $this->viewerState = $viewerState;

        return $this;
    }

    /** @param array<string, mixed> $extras */
    public function withSpaceExtras(array $extras): self
    {
        $this->spaceExtras = $extras;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var MessageView $view */
        $view = $this->resource;

        return [
            'id' => $view->id->value,
            'channel_id' => $view->channel->value,
            'sender' => ['type' => $view->sender->type, 'id' => $view->sender->id],
            'type' => $view->type->value,
            'status' => $view->status->value,
            'content' => $view->content->toArray(),
            ...$view->contributions,
            ...($view->attachments === null ? [] : ['attachments' => array_map(static fn (FileReference $file): array => $file->toArray(), $view->attachments)]),
            'sender_kind' => $view->senderKind?->value,
            'nodes' => ExtensionResource::collection($view->nodes),
            'body' => $view->body,
            'silent' => $view->silent,
            'reply_to_id' => $view->replyTo?->value,
            'parent_id' => $view->parent?->value,
            'thread_root_id' => $view->threadRoot?->value,
            'reaction_summary' => $view->reactionSummary,
            'client_message_id' => $view->clientMessageId,
            'position' => $view->position,
            'revision' => $view->revision,
            'extra_data' => $view->extraData,
            'edited_at' => $view->editedAt?->format(DATE_ATOM),
            'created_at' => $view->createdAt->format(DATE_ATOM),
            'updated_at' => $view->updatedAt->format(DATE_ATOM),
            'viewer_state' => $this->viewerState === [] ? null : $this->viewerState,
            'extra' => $this->spaceExtras === [] ? null : $this->spaceExtras,
        ];
    }
}
