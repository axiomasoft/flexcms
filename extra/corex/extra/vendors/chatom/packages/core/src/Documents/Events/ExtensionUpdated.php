<?php

declare(strict_types=1);

namespace Chatom\Documents\Events;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Internal\ImmutableJson;
use Chatom\Messages\Data\MessageId;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ExtensionUpdated
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $viewerState
     */
    public function __construct(
        public SpaceId $space,
        public ChannelId $channel,
        public MessageId $message,
        public string $instanceId,
        public string $type,
        public int $version,
        array $data,
        public ActorRef $actor,
        public ?string $idempotencyKey = null,
        ?array $viewerState = null,
    ) {
        $this->data = ImmutableJson::object($data);
        $this->viewerState = $viewerState === null ? null : ImmutableJson::object($viewerState);
    }

    /** @var array<string, mixed> */
    public array $data;

    /** @var array<string, mixed>|null */
    public ?array $viewerState;
}
