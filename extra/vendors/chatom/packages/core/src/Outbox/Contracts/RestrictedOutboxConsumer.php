<?php

declare(strict_types=1);

namespace Chatom\Outbox\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Explicit local transactional participation in exact restricted facts. No outbound audience or transport grant.
 * Registered through the existing class-only outboxConsumer SPI; true still means durable local work exists.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RestrictedOutboxConsumer extends OutboxConsumer
{
    /** @return non-empty-list<string> Exact registered wire family keys. */
    public function families(): array;
}
