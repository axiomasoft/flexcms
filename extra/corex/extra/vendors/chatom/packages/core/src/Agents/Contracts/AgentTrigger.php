<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Messages\Data\MessageView;
use Chatom\Spaces\Data\SpaceId;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AgentTrigger
{
    /**
     * @param  string  $invocationKey  precomputed digest; empty means the invocation is not bound.
     *                                 First-party code receives it from AgentInvocationFactory.
     */
    public function __construct(
        public SpaceId $space,
        public ChannelId $channel,
        public MessageView $message,
        public ActorRef $agent,
        public string $channelType = 'messaging',
        public int $depth = 0,
        private string $invocationKey = '',
    ) {}

    public function invocationKey(): string
    {
        if ($this->invocationKey === '') {
            throw new LogicException('Invocation is not bound');
        }

        return $this->invocationKey;
    }
}
