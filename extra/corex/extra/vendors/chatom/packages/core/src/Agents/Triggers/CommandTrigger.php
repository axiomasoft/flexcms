<?php

declare(strict_types=1);

namespace Chatom\Agents\Triggers;

use Chatom\Agents\Contracts\AgentTrigger;
use Chatom\Agents\Contracts\TriggerPolicy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Bind this policy with a command including its prefix, e.g. /echo. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class CommandTrigger implements TriggerPolicy
{
    public function __construct(private string $command) {}

    public function shouldTrigger(AgentTrigger $trigger): bool
    {
        return $this->command !== '' && preg_match('/^'.preg_quote($this->command, '/').'(?:\\s|$)/u', $trigger->message->body) === 1;
    }
}
