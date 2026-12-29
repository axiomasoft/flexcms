<?php

declare(strict_types=1);

namespace Chatom\Agents\Triggers;

use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\TriggerPolicy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Bind this policy with the channel type your application selects. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ChannelTypeTrigger implements TriggerPolicy
{
    public function __construct(private string $channelType) {}

    public function shouldTrigger(AgentTrigger $trigger): bool
    {
        return $trigger->channelType === $this->channelType;
    }
}
