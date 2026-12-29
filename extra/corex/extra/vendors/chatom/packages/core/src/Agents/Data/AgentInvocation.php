<?php

declare(strict_types=1);

namespace Chatom\Agents\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Immutable invocation input; no container, model, credentials or mutable binding. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AgentInvocation
{
    public string $idempotencyKey;

    public function __construct(
        public ?TenantKey $tenant,
        public SpaceId $space,
        public ChannelId $channel,
        public AgentMessageSnapshot $message,
        public ActorRef $agent,
        public string $handlerKey,
        public int $handlerVersion,
        public string $invocationKey,
        public string $channelType = 'messaging',
        public int $depth = 0,
    ) {
        $this->idempotencyKey = 'chatom.agent:'.$invocationKey;
    }
}
