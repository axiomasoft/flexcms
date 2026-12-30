<?php

declare(strict_types=1);

namespace FlexCMS\Outbox\Consumer;

/**
 * Zero-PII outbox queue lag and backlog diagnostics returned by consumer_diagnostics_v1().
 * Consumer lag alone must never transition /ready to HTTP 503.
 */
final readonly class ConsumerDiagnostics
{
    public function __construct(
        public bool $databaseReachable,
        public int $unpublishedEventsCount = 0,
        public int $pendingDeliveriesCount = 0,
        public int $leasedDeliveriesCount = 0,
        public int $deadLetterDeliveriesCount = 0,
        public int $pendingIntentsCount = 0,
        public int $uncertainIntentsCount = 0,
        public int $oldestPendingAgeMs = 0,
        public int $totalOutOfOrderDeferrals = 0,
    ) {}

    public function isReady(): bool
    {
        return $this->databaseReachable;
    }

    public function readyStatusCode(): int
    {
        return $this->databaseReachable ? 200 : 503;
    }

    /**
     * @return array<string, int|bool>
     */
    public function toArray(): array
    {
        return [
            'ready' => $this->isReady(),
            'unpublished_events_count' => $this->unpublishedEventsCount,
            'pending_deliveries_count' => $this->pendingDeliveriesCount,
            'leased_deliveries_count' => $this->leasedDeliveriesCount,
            'dead_letter_deliveries_count' => $this->deadLetterDeliveriesCount,
            'pending_intents_count' => $this->pendingIntentsCount,
            'uncertain_intents_count' => $this->uncertainIntentsCount,
            'oldest_pending_age_ms' => $this->oldestPendingAgeMs,
            'total_out_of_order_deferrals' => $this->totalOutOfOrderDeferrals,
        ];
    }
}
