<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Actors\Enums\ActorKind;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Data\ResolvedExtension;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Reactions\Data\ReactionView;
use Chatom\Storage\Data\FileReference;
use DateTimeImmutable;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class MessageView
{
    /**
     * @param  list<ReactionView>  $reactions
     * @param  array<string, mixed>|null  $extraData
     * @param  list<ResolvedExtension>  $nodes
     * @param  array<string, mixed>  $contributions
     * @param  array<string, mixed>  $extra
     * @param  array<string, int|array{count?: int, me?: bool}>|null  $reactionSummary
     * @param  list<FileReference>|null  $attachments  null = the message files capability is off or has no provider
     * @param  MessageId|null  $threadRoot  the top-level message of the thread of a reply (null for a message outside a thread)
     */
    public function __construct(
        public MessageId $id,
        public ChannelId $channel,
        public ActorRef $sender,
        public MessageType $type,
        public MessageStatus $status,
        public MessageDocument $content,
        public string $body,
        public bool $silent,
        public ?MessageId $replyTo,
        public ?MessageId $parent,
        public array $reactions,
        public ?string $clientMessageId,
        public int $position,
        public int $revision,
        ?array $extraData,
        public array $nodes,
        array $contributions,
        array $extra,
        public ?DateTimeImmutable $editedAt,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?array $reactionSummary = null,
        public ?ActorKind $senderKind = null,
        public ?array $attachments = null,
        public ?MessageId $threadRoot = null,
    ) {
        $this->extraData = $extraData === null ? null : ImmutableJson::object($extraData);
        $this->contributions = ImmutableJson::object($contributions);
        $this->extra = ImmutableJson::object($extra);
    }

    /** @var array<string, mixed>|null */
    public ?array $extraData;

    /** @var array<string, mixed> */
    public array $contributions;

    /** @var array<string, mixed> */
    public array $extra;
}
