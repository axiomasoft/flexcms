<?php

declare(strict_types=1);

namespace Chatom\Agents\Data;

use Chatom\Agents\Contracts\DurableAgentHandler;
use Chatom\Agents\Contracts\TriggerPolicy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AgentDefinition
{
    /**
     * @param  class-string<DurableAgentHandler>  $handler
     * @param  class-string<TriggerPolicy>  $trigger
     * @param  list<string>  $allowedAgentOrigins  actor types whose agent messages may trigger this definition
     * @param  non-empty-list<int>  $supportedVersions  Captured invocation contracts, independent of software builds.
     */
    public function __construct(
        public string $actorType,
        public string $handler,
        public string $trigger,
        public int $maxDepth = 3,
        public array $allowedAgentOrigins = [],
        public ?string $handlerKey = null,
        public int $version = 1,
        public array $supportedVersions = [1],
    ) {}
}
