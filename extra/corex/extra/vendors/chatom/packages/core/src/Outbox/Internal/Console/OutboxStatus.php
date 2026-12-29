<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal\Console;

use Chatom\Outbox\Internal\DeliveryClock;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\DeliveryRows;
use Chatom\Outbox\Internal\DeliveryRowStatus;
use Chatom\Outbox\Internal\DeliveryStorage;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Packman\Attributes\Internal;
use stdClass;

/**
 * Read-only delivery diagnosis. Payload, scope and lease tokens stay out of the report.
 *
 * @phpstan-type StatusRow array{delivery_id: string, event_id: ?string, consumer: string, destination_key: string, destination_hash: string, attempt: int, status: string, lease: string, error_code: ?string, safe_action: string, handler_version: int, scope_stale: bool, redrive_expired: bool}
 * @phpstan-type PlannedRow array{delivery_id: string, event_id: ?string, consumer: string, destination_key: string, destination_hash: string, attempt: int, status: string, lease: string, error_code: ?string, safe_action: string, handler_version: int, scope_stale: bool, redrive_expired: bool, outcome: string, eligible: bool, reason: ?string}
 * @phpstan-type MissingRow array{delivery_id: string, outcome: 'missing', eligible: false, reason: 'missing', safe_action: 'inspect'}
 * @phpstan-type RedriveRow PlannedRow|MissingRow
 */
#[Internal]
final readonly class OutboxStatus
{
    public const int LIMIT_CAP = 500;

    public const int REDRIVE_HORIZON_SECONDS = 30 * 86400;

    public function __construct(
        private DeliveryLeases $leases,
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private RelayTenant $tenants,
    ) {}

    /**
     * @param  list<string>  $ids
     * @return list<StatusRow>
     */
    public function inspect(SpaceId $space, ?string $consumer, ?string $status, int $limit, array $ids = []): array
    {
        if (! $this->ready($space)) {
            return [];
        }
        $query = $this->leases->rows($space)->oldest()->orderBy('id')->limit($limit);

        if ($consumer !== null) {
            $query->where('consumer_key', $consumer);
        }

        if ($status !== null) {
            $query->where('status', $status);
        }

        if ($ids !== []) {
            $query->whereIn('delivery_id', $ids);
        }

        $matched = $query->get($this->columns());

        if ($matched->isEmpty()) {
            return [];
        }

        [$now, $horizon] = $this->clockWindow($space);
        $rows = [];

        foreach ($matched as $row) {
            $rows[] = $this->present($row, $now, $horizon);
        }

        return $rows;
    }

    /**
     * @param  list<string>  $ids
     * @return list<RedriveRow>
     */
    public function plan(SpaceId $space, array $ids, ?string $consumer = null, ?string $status = null, int $limit = self::LIMIT_CAP): array
    {
        $found = [];

        if ($this->ready($space) && $ids !== []) {
            foreach ($this->leases->rows($space)->whereIn('delivery_id', $ids)->get($this->columns()) as $row) {
                $found[Values::string($row->delivery_id)] = $row;
            }
        }
        $rows = [];
        [$now, $horizon] = $found === [] ? ['', ''] : $this->clockWindow($space);

        foreach ($ids as $id) {
            if (count($rows) >= max(1, min($limit, self::LIMIT_CAP))) {
                break;
            }
            $row = $found[$id] ?? null;

            if ($row instanceof stdClass && (($consumer !== null && $row->consumer_key !== $consumer)
                || ($status !== null && $row->status !== $status))) {
                continue;
            }

            if (! $row instanceof stdClass) {
                $rows[] = [
                    'delivery_id' => $id,
                    'outcome' => 'missing',
                    'eligible' => false,
                    'reason' => 'missing',
                    'safe_action' => 'inspect',
                ];

                continue;
            }

            $presented = $this->present($row, $now, $horizon);
            $eligible = $presented['safe_action'] === 'redrive';
            $rows[] = [
                ...$presented,
                'outcome' => $eligible ? 'eligible' : 'refused',
                'eligible' => $eligible,
                'reason' => $eligible ? null : $this->refusal($presented),
            ];
        }

        return $rows;
    }

    /** @return list<string> */
    private function columns(): array
    {
        return [
            'delivery_id', 'source_event_id', 'consumer_key', 'destination_key', 'attempts', 'status',
            'leased_until', 'last_error_code', 'created_at', 'handler_version', 'scope', 'originating_space', 'payload',
        ];
    }

    private function ready(SpaceId $space): bool
    {
        $connection = $this->transactions->connection($space);

        return $connection->getSchemaBuilder()->hasTable(DeliveryStorage::table($this->spaces, $space));
    }

    /** @return array{0: string, 1: string} */
    private function clockWindow(SpaceId $space): array
    {
        $connection = $this->transactions->connection($space);

        return [
            DeliveryClock::read($connection)->format('Y-m-d H:i:s'),
            DeliveryClock::offset($connection, -self::REDRIVE_HORIZON_SECONDS),
        ];
    }

    /** @return StatusRow */
    private function present(stdClass $row, string $now, string $horizon): array
    {
        $lease = $this->lease($row, $now);
        $expired = is_string($row->created_at) && $row->created_at < $horizon;
        $stale = DeliveryRows::scopeStale($row, RelayTenant::fingerprint($this->tenants->current()));
        $status = is_string($row->status) ? $row->status : 'other';

        return [
            'delivery_id' => Values::string($row->delivery_id),
            'event_id' => $row->source_event_id === null ? null : Values::string($row->source_event_id),
            'consumer' => Values::string($row->consumer_key),
            'destination_key' => is_string($row->destination_key) ? $row->destination_key : '',
            'destination_hash' => hash('sha256', is_string($row->destination_key) ? $row->destination_key : ''),
            'attempt' => Values::integer($row->attempts),
            'status' => $status,
            'lease' => $lease,
            'error_code' => $this->errorCode($row->last_error_code),
            'safe_action' => $stale ? 'restore_scope' : $this->safeAction($status, $lease, $expired),
            'handler_version' => Values::integer($row->handler_version),
            'scope_stale' => $stale,
            'redrive_expired' => $expired,
        ];
    }

    private function lease(stdClass $row, string $now): string
    {
        if ($row->status !== DeliveryRowStatus::Leased->value || ! is_string($row->leased_until) || $row->leased_until === '') {
            return 'none';
        }

        return $row->leased_until < $now ? 'expired' : 'active';
    }

    private function safeAction(string $status, string $lease, bool $expired): string
    {
        return match ($status) {
            DeliveryRowStatus::Pending->value => 'wait',
            DeliveryRowStatus::Leased->value => $lease === 'expired' ? 'recover_lease' : 'wait_lease',
            DeliveryRowStatus::Succeeded->value, DeliveryRowStatus::Cancelled->value => 'none',
            DeliveryRowStatus::Dead->value => $expired ? 'redrive_expired' : 'redrive',
            default => 'inspect',
        };
    }

    /** @param  StatusRow  $row */
    private function refusal(array $row): string
    {
        if ($row['scope_stale'] === true) {
            return 'scope_stale';
        }

        if ($row['redrive_expired'] === true) {
            return 'redrive_expired';
        }

        return 'not_dead';
    }

    private function errorCode(mixed $code): ?string
    {
        if (! is_string($code) || $code === '') {
            return null;
        }

        return preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D', $code) === 1 ? $code : 'other';
    }
}
