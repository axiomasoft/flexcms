<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Events;

use DateTimeImmutable;
use FlexStore\Storefront\Data\ReceiverReceipt;

/**
 * Host-side per-attempt delivery context (replaces CurrentDelivery when Commerz vendor is read-only).
 * Lives strictly for the duration of a single OutboxConsumer::consume() invocation and is always cleared in finally.
 */
final class DeliveryContext
{
    /**
     * @var list<array{
     *     eventId: string,
     *     attempt: int,
     *     restoreEpoch: string,
     *     now: DateTimeImmutable,
     *     receipt: ?ReceiverReceipt,
     *     traces: list<array<string, mixed>>
     * }>
     */
    private array $stack = [];

    /**
     * @param  list<array<string, mixed>>  $collectedTraces
     * @return array{receipt: ?ReceiverReceipt, traces: list<array<string, mixed>>}
     */
    public function run(
        string $eventId,
        int $attempt,
        string $restoreEpoch,
        DateTimeImmutable $now,
        callable $work,
        array &$collectedTraces = [],
    ): array {
        if ($attempt < 1) {
            throw DeliveryException::permanent('missing_delivery_context');
        }
        $this->stack[] = [
            'eventId' => $eventId,
            'attempt' => $attempt,
            'restoreEpoch' => $restoreEpoch,
            'now' => $now,
            'receipt' => null,
            'traces' => [],
        ];
        try {
            $work();
            $frame = $this->stack[array_key_last($this->stack)];

            return ['receipt' => $frame['receipt'], 'traces' => $frame['traces']];
        } finally {
            $popped = array_pop($this->stack);
            if ($popped !== null) {
                foreach ($popped['traces'] as $trace) {
                    $collectedTraces[] = $trace;
                }
            }
        }
    }

    public function attemptFor(string $eventId): int
    {
        return $this->requireFrame($eventId)['attempt'];
    }

    public function restoreEpochFor(string $eventId): string
    {
        return $this->requireFrame($eventId)['restoreEpoch'];
    }

    public function nowFor(string $eventId): DateTimeImmutable
    {
        return $this->requireFrame($eventId)['now'];
    }

    public function recordReceipt(string $eventId, ReceiverReceipt $receipt): void
    {
        $idx = $this->requireIndex($eventId);
        $this->stack[$idx]['receipt'] = $receipt;
    }

    /** @param array<string, mixed> $trace */
    public function recordTrace(string $eventId, array $trace): void
    {
        $idx = $this->requireIndex($eventId);
        $this->stack[$idx]['traces'][] = $trace;
    }

    public function isActive(): bool
    {
        return $this->stack !== [];
    }

    /** @return array{eventId: string, attempt: int, restoreEpoch: string, now: DateTimeImmutable, receipt: ?ReceiverReceipt, traces: list<array<string, mixed>>} */
    private function requireFrame(string $eventId): array
    {
        return $this->stack[$this->requireIndex($eventId)];
    }

    private function requireIndex(string $eventId): int
    {
        $idx = array_key_last($this->stack);
        if ($idx === null || $this->stack[$idx]['eventId'] !== $eventId) {
            throw DeliveryException::permanent('missing_delivery_context');
        }

        return $idx;
    }
}
