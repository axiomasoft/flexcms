<?php

declare(strict_types=1);

namespace Chatom\Outbox\Data;

use Chatom\Outbox\Contracts\OutboxConsumer;
use InvalidArgumentException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Declarative identity. The registrar supplies the owner; compilation never constructs the handler. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class OutboxConsumerDefinition
{
    /** @param class-string<OutboxConsumer> $handler */
    public function __construct(
        public string $key,
        public string $handler,
    ) {
        if ($key === '' || trim($key) !== $key || strlen($key) > 255) {
            throw new InvalidArgumentException('CONTRIBUTION_IDENTITY_INVALID');
        }
    }
}
