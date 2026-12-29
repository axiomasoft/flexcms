<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TriggerPolicy
{
    public function shouldTrigger(AgentTrigger $trigger): bool;
}
