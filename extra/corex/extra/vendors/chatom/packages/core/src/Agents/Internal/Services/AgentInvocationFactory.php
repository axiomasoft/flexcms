<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Spaces\Internal\ScopeResolver;
use Packman\Attributes\Internal;

/**
 * Binds a handler invocation onto an immutable trigger. The tenant segment is read here and passed in;
 * the trigger constructor never resolves the container.
 */
#[Internal]
final readonly class AgentInvocationFactory
{
    public function __construct(private ScopeResolver $scopes) {}

    public function bind(AgentTrigger $trigger, string $handlerKey): AgentTrigger
    {
        return new AgentTrigger(
            $trigger->space,
            $trigger->channel,
            $trigger->message,
            $trigger->agent,
            $trigger->channelType,
            $trigger->depth,
            InvocationKeys::hash($this->scopes->tenantSegment(), $trigger, $handlerKey),
        );
    }
}
