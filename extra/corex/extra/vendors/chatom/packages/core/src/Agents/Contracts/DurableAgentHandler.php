<?php

declare(strict_types=1);

namespace Chatom\Agents\Contracts;

use Chatom\Agents\Data\AgentInvocation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Opt-in at-least-once handler. External effects MUST use invocation.idempotencyKey
 * (and a stable semantic subkey for distinct effects); their receiver must deduplicate
 * atomically and retain the outcome for at least the delivery redrive horizon.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DurableAgentHandler
{
    public function handle(AgentInvocation $invocation, DurableAgentReply $reply): void;
}
