<?php

declare(strict_types=1);

namespace Chatom\Operations\Pipeline;

use Chatom\Actors\Contracts\Actor;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Immutable facts for one mutating operation. Nested sends get a new
 * instance. Never holds Request, Container, query builders or live connections.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class OperationSnapshot
{
    /**
     * @param  array<string, bool>  $capabilities
     */
    public function __construct(
        public string $operationId,
        public string $spaceId,
        public string $connection,
        public Actor $actor,
        public string $channelId,
        public array $capabilities = [],
    ) {}
}
