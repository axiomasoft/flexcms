<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Data;

use Chatom\Actors\Contracts\Actor;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\MessageContentData;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Internal\Pipeline\Contracts\OperationCommand;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;

/**
 * Command describing an edit to an existing message.
 *
 * The canonical body is the `content` JSON document, mirroring the send
 * path: a caller may pass a structured `content` document or a plain `body`
 * string (back-compat, wrapped into a single-paragraph document by the request).
 * MessageService::edit() re-validates the document and re-derives the plaintext
 * `body` through the SAME DocumentValidator + PlainTextRenderer the send path
 * uses, then updates BOTH `content` and `body` atomically so the canonical doc
 * never desyncs from the derived plaintext.
 */
#[Internal]
final readonly class EditMessageInput implements MessageContentData, OperationCommand
{
    /**
     * @param  MessageDocument|null  $content  the canonical document; null on a
     *                                         plain-string edit (wrapped by the request)
     * @param  array<string, mixed>|null  $extraData  null = leave extra data untouched
     * @param  array<string, mixed>  $attributes
     * @param  MessageDocument|null  $stored  the document as stored when the edit started: the only source of unknown nodes an edit may carry
     */
    public function __construct(
        public string $body,
        public ?MessageDocument $content = null,
        public ?array $extraData = null,
        public ?int $expectedRevision = null,
        public string $messageId = '',
        public string $channelId = '',
        public ?string $space = null,
        public ?Actor $actor = null,
        public array $attributes = [],
        public ?MessageDocument $stored = null,
    ) {}

    public function targetSpace(): ?string
    {
        return $this->space;
    }

    public function content(): ?MessageDocument
    {
        return $this->content;
    }

    public function storedContent(): ?MessageDocument
    {
        return $this->stored;
    }

    public function clientMessageId(): ?string
    {
        return null;
    }

    public function extraData(): ?array
    {
        return $this->extraData;
    }

    /**
     * The stored document is evidence, not payload: it is the only source of unknown nodes an edit may keep, so a
     * normalized copy that brings another one would let the final ValidateEdit accept an injected node.
     */
    public function identity(): array
    {
        return [
            'actor' => $this->actor,
            'channel' => $this->channelId,
            'message' => $this->messageId,
            'stored' => $this->stored instanceof MessageDocument ? hash('sha256', json_encode($this->stored->toArray(), JSON_THROW_ON_ERROR)) : null,
        ];
    }

    public function forOperation(Message $message, Actor $actor, string $space): self
    {
        $stored = $message->content;

        return new self(
            body: $this->body, content: $this->content, extraData: $this->extraData, expectedRevision: $this->expectedRevision,
            messageId: Values::string($message->getKey()), channelId: Values::string($message->channel_id), space: $space, actor: $actor,
            stored: is_array($stored) && ($stored['type'] ?? null) === 'doc' ? MessageDocument::fromArray($stored) : null,
        );
    }

    /** @param array<string, mixed> $attributes */
    public function normalized(MessageDocument $document, string $body, array $attributes = []): self
    {
        return new self(
            body: $body, content: $document, extraData: $this->extraData, expectedRevision: $this->expectedRevision,
            messageId: $this->messageId, channelId: $this->channelId, space: $this->space, actor: $this->actor, attributes: $attributes,
            stored: $this->stored,
        );
    }

    /**
     * @param  array<string, mixed>|null  $extraData
     */
    public static function forMessage(
        Message $message,
        string $body,
        ?MessageDocument $content = null,
        ?array $extraData = null,
    ): self {
        return new self(
            body: $body,
            content: $content,
            extraData: $extraData,
            expectedRevision: ($message->fresh() ?? $message)->revision,
        );
    }

    /**
     * @param  array{body: string, extra_data?: array<string, mixed>|null, extraData?: array<string, mixed>|null, ...<string, mixed>}  $attributes
     */
    public static function from(array $attributes): self
    {
        $content = $attributes['content'] ?? null;

        $revision = $attributes['revision'] ?? $attributes['expected_revision'] ?? $attributes['expectedRevision'] ?? null;

        return new self(
            body: $attributes['body'],
            content: $content instanceof MessageDocument ? $content : null,
            extraData: $attributes['extra_data'] ?? $attributes['extraData'] ?? null,
            expectedRevision: is_numeric($revision) ? (int) $revision : null,
        );
    }
}
