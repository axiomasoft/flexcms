<?php

declare(strict_types=1);

namespace Chatom\Agents\Internal\Services;

use Chatom\Agents\Contracts\AgentTrigger;
use Packman\Attributes\Internal;

/** Canonical invocation digest. Callers supply the tenant segment; this method does not read the container or the clock. */
#[Internal]
final class InvocationKeys
{
    private function __construct() {}

    public static function hash(string $tenantSegment, AgentTrigger $trigger, string $handlerKey): string
    {
        return hash('sha256', json_encode([
            'v' => 1,
            'tenant' => $tenantSegment,
            'space' => $trigger->space->value,
            'message' => (string) $trigger->message->id,
            'agent_type' => $trigger->agent->type,
            'agent_id' => $trigger->agent->id,
            'handler' => $handlerKey,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
