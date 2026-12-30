<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Contracts;

use FlexCMS\Kernel\Events\EventEnvelope;

/**
 * Immutable leased delivery passed to ConsumerHandlerInterface during fenced consumption.
 */
final readonly class ConsumedDelivery
{
    /**
     * @param  array<string, mixed>  $headers
     */
    public function __construct(
        public string $deliveryId,
        public string $deliveryCreatedAtRaw,
        public string $eventId,
        public string $eventCreatedAtRaw,
        public string $leaseToken,
        public ?int $workerFencingToken,
        public int $attempts,
        public int $outOfOrderDeferrals,
        public EventEnvelope $envelope,
        public array $headers = [],
        public ?string $workerLeaseKey = null,
    ) {}
}
