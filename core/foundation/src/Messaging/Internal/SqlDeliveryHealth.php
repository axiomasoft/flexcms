<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Internal;

use DateTimeImmutable;
use DateTimeInterface;
use FlexCMS\Foundation\Messaging\Data\DeliveryHealth;
use FlexCMS\Outbox\Classic\ClassicOutboxSchema;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final readonly class SqlDeliveryHealth
{
    public function __construct(
        private ConnectionInterface $connection,
        private ClockInterface $clock,
        private string $table = ClassicOutboxSchema::EVENTS_TABLE,
    ) {}

    public function read(): DeliveryHealth
    {
        $table = $this->table;
        $now = $this->clock->now();
        $counts = [];

        $grouped = $this->connection->table($table)
            ->select('status')
            ->selectRaw('count(*) as total')
            ->groupBy('status')
            ->get();

        foreach ($grouped as $row) {
            assert(is_string($row->status) && (is_int($row->total) || is_numeric($row->total)));
            $counts[$row->status] = (int) $row->total;
        }

        $byContract = [];
        $oldest = null;

        $pending = $this->connection->table($table)
            ->select('event_type')
            ->selectRaw('min(created_at) as oldest')
            ->where('status', 'pending')
            ->where('available_at', '<=', $now)
            ->groupBy('event_type')
            ->get();

        foreach ($pending as $row) {
            assert(is_string($row->event_type));
            $age = $now->getTimestamp() - $this->date($row->oldest)->getTimestamp();
            $byContract[$row->event_type] = $age;
            $oldest = $oldest === null ? $age : max($oldest, $age);
        }

        ksort($byContract);

        $attempts = $this->connection->table($table)
            ->whereIn('status', ['pending', 'processing'])
            ->max('attempts');

        assert($attempts === null || is_int($attempts) || is_numeric($attempts));

        return new DeliveryHealth(
            oldestPendingSeconds: $oldest,
            oldestPendingSecondsByContract: $byContract,
            pendingCount: $counts['pending'] ?? 0,
            publishingCount: $counts['processing'] ?? 0,
            deadCount: $counts['failed'] ?? 0,
            maxAttempts: (int) ($attempts ?? 0),
            quarantinedCount: 0,
        );
    }

    private function date(mixed $value): DateTimeImmutable
    {
        assert(is_scalar($value) || $value === null || $value instanceof DateTimeInterface);

        return $value instanceof DateTimeInterface
            ? DateTimeImmutable::createFromInterface($value)
            : new DateTimeImmutable((string) $value);
    }
}
