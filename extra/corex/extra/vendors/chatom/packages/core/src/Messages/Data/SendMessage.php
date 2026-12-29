<?php

declare(strict_types=1);

namespace Chatom\Messages\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Errors\Exceptions\InvalidCommandException;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\ReadonlyValues;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class SendMessage
{
    /**
     * @param  array<string, mixed>  $extraData
     * @param  array<string, list<object>>  $contributions
     */
    public function __construct(
        public ChannelId $channel,
        public ActorRef $sender,
        public MessageDocument $content,
        public ?SpaceId $space = null,
        public ?string $clientMessageId = null,
        public bool $silent = false,
        public ?MessageId $replyTo = null,
        public ?MessageId $parent = null,
        public MessageType $type = MessageType::Regular,
        array $extraData = [],
        array $contributions = [],
    ) {
        if ($clientMessageId !== null && ($clientMessageId === '' || strlen($clientMessageId) > 128)) {
            throw InvalidCommandException::field(self::class, 'clientMessageId', 'must be 1..128 bytes');
        }

        $this->extraData = ImmutableJson::object($extraData);
        $this->contributions = ReadonlyValues::groups($contributions);
    }

    /** @var array<string, mixed> */
    public array $extraData;

    /** @var array<string, list<object>> */
    public array $contributions;

    public static function text(ChannelId $channel, ActorRef $sender, string $body, ?SpaceId $space = null): self
    {
        return new self(
            channel: $channel,
            sender: $sender,
            content: MessageDocument::fromPlainText($body),
            space: $space,
        );
    }

    public function withClientMessageId(string $clientMessageId): self
    {
        return new self(
            channel: $this->channel,
            sender: $this->sender,
            content: $this->content,
            space: $this->space,
            clientMessageId: $clientMessageId,
            silent: $this->silent,
            replyTo: $this->replyTo,
            parent: $this->parent,
            type: $this->type,
            extraData: $this->extraData,
            contributions: $this->contributions,
        );
    }
}
