<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\MessageContentData;
use Chatom\Messages\Contracts\MessagePipeData;
use Chatom\Messages\Enums\MessageType;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Packman\Attributes\Internal;

/**
 * Command describing a message to send. The single input shape for the send
 * pipeline; the sender is a Actor object (not an id) so members of any
 * model resolve uniformly.
 *
 * The canonical body is the `content` JSON document. `body` is the
 * server-derived plaintext projection — a caller may still pass a plain string
 * (back-compat) and the pipeline wraps it into a single-paragraph document.
 */
#[Internal]
final readonly class SendMessageInput implements MessageContentData, MessagePipeData, OperationCommand
{
    /**
     * @param  string  $body  plaintext: the caller's plain-string body on input,
     *                        and the document's derived plaintext after ValidateContent
     * @param  MessageDocument|null  $content  the canonical document; null on a
     *                                         plain-string send (wrapped by the pipeline)
     * @param  array<string, list<object>>  $contributions
     * @param  array<string, mixed>  $extraData
     * @param  list<ActorRef>  $mentions  filled by ParseMentions from the document's mention nodes; callers pass none
     * @param  string|null  $threadRootId  filled by ValidateReferences from the validated parent; callers pass none
     */
    public function __construct(
        public string $channelId,
        public Actor $sender,
        public string $body,
        public ?MessageDocument $content = null,
        public MessageType $type = MessageType::Regular,
        public ?string $space = null,
        public ?string $replyToId = null,
        public ?string $parentId = null,
        public array $contributions = [],
        public array $extraData = [],
        public ?string $clientMessageId = null,
        public array $mentions = [],
        public bool $silent = false,
        public ?string $threadRootId = null,
    ) {}

    public function hasContributions(): bool
    {
        return array_any($this->contributions, fn (array $items): bool => $items !== []);
    }

    public function channelId(): string
    {
        return $this->channelId;
    }

    public function sender(): Actor
    {
        return $this->sender;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function content(): ?MessageDocument
    {
        return $this->content;
    }

    public function storedContent(): ?MessageDocument
    {
        return null;
    }

    public function clientMessageId(): ?string
    {
        return $this->clientMessageId;
    }

    public function extraData(): array
    {
        return $this->extraData;
    }

    public function type(): MessageType
    {
        return $this->type;
    }

    public function space(): ?string
    {
        return $this->space;
    }

    public function parentId(): ?string
    {
        return $this->parentId;
    }

    public function contributions(): array
    {
        return $this->contributions;
    }

    public function targetSpace(): ?string
    {
        return $this->space;
    }

    public function identity(): array
    {
        return ['actor' => $this->sender, 'channel' => $this->channelId, 'receipt' => $this->clientMessageId];
    }

    /**
     * An immutable copy with the given fields overridden. Pipes that enrich the
     * command (ValidateContent setting the canonical content and deriving the
     * plaintext body, ParseMentions filling mentions) return a fresh DTO via this
     * helper rather than mutating the readonly original — the pipeline then
     * carries the enriched copy forward.
     *
     * @param  list<ActorRef>|null  $mentions
     */
    public function with(
        ?string $body = null,
        ?MessageDocument $content = null,
        ?array $mentions = null,
    ): self {
        return new self(
            channelId: $this->channelId,
            sender: $this->sender,
            body: $body ?? $this->body,
            content: $content ?? $this->content,
            type: $this->type,
            space: $this->space,
            replyToId: $this->replyToId,
            parentId: $this->parentId,
            contributions: $this->contributions,
            extraData: $this->extraData,
            clientMessageId: $this->clientMessageId,
            mentions: $mentions ?? $this->mentions,
            silent: $this->silent,
            threadRootId: $this->threadRootId,
        );
    }

    /** An immutable copy carrying the thread root derived from the validated parent (null for a top-level message). */
    public function withThreadRoot(?string $threadRootId): self
    {
        return new self(
            channelId: $this->channelId,
            sender: $this->sender,
            body: $this->body,
            content: $this->content,
            type: $this->type,
            space: $this->space,
            replyToId: $this->replyToId,
            parentId: $this->parentId,
            contributions: $this->contributions,
            extraData: $this->extraData,
            clientMessageId: $this->clientMessageId,
            mentions: $this->mentions,
            silent: $this->silent,
            threadRootId: $threadRootId,
        );
    }
}
