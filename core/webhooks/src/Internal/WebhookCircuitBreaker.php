<?php

declare(strict_types=1);

namespace FlexCMS\Webhooks\Internal;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;

/**
 * Circuit breaker state machine for webhook subscriptions (closed -> open -> half_open -> closed).
 */
final readonly class WebhookCircuitBreaker
{
    public function __construct(
        private Connection $connection,
        private int $failureThreshold = 5,
        private int $openSeconds = 300,
    ) {}

    public function allowsDelivery(string $subscriptionId, ?DateTimeImmutable $now = null): bool
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $row = $this->connection->table('sys_api_webhook_subscriptions')
            ->where('id', $subscriptionId)
            ->first(['circuit_state', 'open_until']);

        if ($row === null) {
            return false;
        }

        $state = is_string($row->circuit_state ?? null) ? $row->circuit_state : 'closed';
        if ($state === 'closed' || $state === 'half_open') {
            return true;
        }

        $openUntil = is_string($row->open_until ?? null)
            ? new DateTimeImmutable($row->open_until)
            : null;

        if ($openUntil instanceof DateTimeImmutable && $openUntil <= $now) {
            $this->connection->table('sys_api_webhook_subscriptions')
                ->where('id', $subscriptionId)
                ->where('circuit_state', 'open')
                ->update(['circuit_state' => 'half_open']);

            return true;
        }

        return false;
    }

    public function recordSuccess(string $subscriptionId): void
    {
        $this->connection->table('sys_api_webhook_subscriptions')
            ->where('id', $subscriptionId)
            ->update([
                'circuit_state' => 'closed',
                'consecutive_failures' => 0,
                'open_until' => null,
            ]);
    }

    public function recordFailure(string $subscriptionId, ?DateTimeImmutable $now = null): string
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $row = $this->connection->table('sys_api_webhook_subscriptions')
            ->where('id', $subscriptionId)
            ->first(['consecutive_failures']);

        $current = $row !== null && is_int($row->consecutive_failures ?? null) ? $row->consecutive_failures : 0;
        $next = $current + 1;
        $shouldOpen = $next >= $this->failureThreshold;
        $newState = $shouldOpen ? 'open' : 'closed';
        $openUntil = $shouldOpen
            ? $now->add(new DateInterval("PT{$this->openSeconds}S"))->format('Y-m-d H:i:s.uP')
            : null;

        $this->connection->table('sys_api_webhook_subscriptions')
            ->where('id', $subscriptionId)
            ->update([
                'circuit_state' => $newState,
                'consecutive_failures' => $next,
                'open_until' => $openUntil,
            ]);

        return $newState;
    }
}
