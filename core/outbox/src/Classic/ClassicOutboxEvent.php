<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Classic;

/**
 * Immutable claimed row from `sys_outbox_events`.
 */
final readonly class ClassicOutboxEvent
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $eventId,
        public int $seq,
        public string $installationId,
        public string $scopeType,
        public string $scopeId,
        public string $orderingKey,
        public string $eventType,
        public array $payload,
        public string $status,
        public int $attempts,
        public ?string $leaseOwner,
        public ?string $leaseExpiresAtRaw,
        public string $availableAtRaw,
        public ?string $lastError,
        public string $createdAtRaw,
    ) {}
}
