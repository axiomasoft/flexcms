<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Events;

use DateTimeImmutable;

/**
 * Pure domain event contract emitted by domain aggregates and projected onto transactional outbox envelopes.
 */
interface DomainEvent
{
    public function eventId(): string;

    public function eventType(): string;

    public function schemaVersion(): int;

    public function occurredAt(): DateTimeImmutable;

    public function orderingKey(): string;

    /**
     * @return array<string, mixed>
     */
    public function payload(): array;
}
