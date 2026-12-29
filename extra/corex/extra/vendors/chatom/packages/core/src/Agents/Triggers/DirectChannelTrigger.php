<?php

declare(strict_types=1);

namespace Chatom\Agents\Triggers;

use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\TriggerPolicy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class DirectChannelTrigger implements TriggerPolicy
{
    public function shouldTrigger(AgentTrigger $trigger): bool
    {
        return $trigger->channelType === 'direct';
    }
}
