<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Enums\DeliveryOutcome;
use Chatom\Outbox\Enums\DeliverySourceKind;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Services\ConnectionWork;
use Chatom\Support\Internal\Values;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use LogicException;
use Packman\Attributes\Internal;
use Throwable;

/** All worker mutations use the owning DB's UTC second clock and current lease token. */
#[Internal]
final readonly class DeliveryLeases
{
    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private PluginContributions $plugins,
        private RelayTenant $tenants,
        private RelayHeartbeat $heartbeat,
    ) {}

    /** @return list<DeliveryClaim> */
    public function claim(SpaceId $space, int $limit = 1, bool $allOrigins = false): array
    {
        $tenant = $this->tenants->current();
        $connection = $this->transactions->connection($space);

        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new LogicException('DELIVERY_CLAIM_REQUIRES_COMMITTED_CONTEXT');
        }
        $definitions = $this->plugins->graph()->deliveries;

        if ($definitions === [] || $limit < 1) {
            return [];
        }
        $origins = $allOrigins ? $this->heartbeat->origins($this->spaces->get($space), 'deliveries') : [];

        return ConnectionWork::run($connection, function () use ($space, $limit, $tenant, $connection, $definitions, $allOrigins, $origins): array {
            $this->tenants->verify($tenant);
            $query = $this->rows($space, $allOrigins)
                ->select('*')
                ->selectRaw(DeliveryClock::sql($connection).' as __db_now')
                ->where('status', DeliveryRowStatus::Pending->value)->whereNull('cancel_requested_at')
                ->where('available_at', '<=', DeliveryClock::now($connection))
                ->where($this->compatible(...));

            if ($allOrigins && count($origins) > 1) {
                $query->orderByRaw('CASE WHEN originating_space = ? THEN 0 ELSE 1 END', [$origins[0]]);
            }
            $query->oldest('available_at')->orderBy('id')->limit($limit);
            $this->lock($query, $connection);
            $rows = $query->get();

            if ($rows->isEmpty()) {
                return [];
            }

            $nowExpr = DeliveryClock::now($connection);
            $first = $rows->first();
            $dbNow = isset($first->__db_now)
                ? new DateTimeImmutable(Values::string($first->__db_now), new DateTimeZone('UTC'))
                : DeliveryClock::read($connection);
            $claims = [];
            foreach ($rows as $row) {
                $definition = $definitions[Values::string($row->consumer_key)];
                $base = $this->rows($space, $allOrigins)->where('delivery_id', $row->delivery_id)->where('status', DeliveryRowStatus::Pending->value)->whereNull('cancel_requested_at');

                if (Values::integer($row->attempts) >= $definition->maxAttempts) {
                    $base->update($this->terminal($connection, DeliveryRowStatus::Dead, 'DELIVERY_ATTEMPTS_EXHAUSTED'));

                    continue;
                }
                $token = (string) Str::uuid7();

                if ($base->update([
                    'status' => DeliveryRowStatus::Leased->value, 'lease_token' => $token,
                    'leased_until' => $dbNow->modify('+'.$definition->leaseSeconds.' seconds')->format('Y-m-d H:i:s'),
                    'attempts' => Values::integer($row->attempts) + 1, 'updated_at' => $nowExpr,
                ]) !== 1) {
                    continue;
                }

                try {
                    $record = new DeliveryRecord(
                        DeliveryId::from(Values::string($row->delivery_id)), new DeliverySource(DeliverySourceKind::from(Values::string($row->source_kind)), Values::string($row->source_id)),
                        $row->source_event_id === null ? null : Values::string($row->source_event_id), SpaceId::from(Values::string($row->originating_space)), Values::string($row->consumer_key), Values::string($row->destination_key),
                        Values::integer($row->handler_version), Values::integer($row->attempts) + 1,
                        $this->json($row->payload), $this->json($row->scope), $row->progress === null ? null : $this->json($row->progress),
                    );

                    if (! $this->spaces->has($record->space)
                        || $this->spaces->get($record->space)->connectionName() !== $this->spaces->get($space)->connectionName()
                        || DeliveryStorage::table($this->spaces, $record->space) !== DeliveryStorage::table($this->spaces, $space)
                        || ! $this->validScope($record, $tenant, Values::string($row->content_hash))) {
                        throw new LogicException('DELIVERY_SCOPE_INVALID');
                    }
                } catch (Throwable) {
                    $this->rows($space, $allOrigins)->where('delivery_id', $row->delivery_id)->where('status', DeliveryRowStatus::Leased->value)->where('lease_token', $token)
                        ->where('leased_until', '>', $nowExpr)
                        ->update($this->terminal($connection, DeliveryRowStatus::Dead, 'DELIVERY_SCOPE_OR_PAYLOAD_INVALID'));

                    continue;
                }
                $claims[] = new DeliveryClaim($record, $token, $definition, $tenant, $dbNow->modify('+'.($definition->leaseSeconds * 2).' seconds'));
            }

            return $claims;
        }, attempts: 3);
    }

    /** Bounded recovery retains progress; a cancelled expired lease can never become claimable. */
    public function recover(SpaceId $space, int $limit = 100, bool $allOrigins = false): int
    {
        $tenant = $this->tenants->current();
        $connection = $this->transactions->connection($space);

        return ConnectionWork::run($connection, function () use ($space, $limit, $tenant, $connection, $allOrigins): int {
            $this->tenants->verify($tenant);
            $query = $this->rows($space, $allOrigins)->where('status', DeliveryRowStatus::Leased->value)->where('leased_until', '<=', DeliveryClock::now($connection))
                ->orderBy('leased_until')->orderBy('id')->limit(max(0, $limit));
            $this->lock($query, $connection);
            $count = 0;
            foreach ($query->get() as $row) {
                $definition = $this->plugins->graph()->deliveries[Values::string($row->consumer_key)] ?? null;
                $cancelled = $row->cancel_requested_at !== null;
                $dead = ! $cancelled && $definition !== null && Values::integer($row->attempts) >= $definition->maxAttempts;
                $changes = $cancelled || $dead
                    ? $this->terminal($connection, $cancelled ? DeliveryRowStatus::Cancelled : DeliveryRowStatus::Dead, $cancelled ? 'cancel_requested_after_dispatch_possible' : 'DELIVERY_ATTEMPTS_EXHAUSTED')
                    : ['status' => DeliveryRowStatus::Pending->value, 'lease_token' => null, 'leased_until' => null, 'available_at' => DeliveryClock::now($connection),
                        'last_error_code' => 'DELIVERY_LEASE_EXPIRED', 'last_error_summary' => null, 'updated_at' => DeliveryClock::now($connection)];
                $count += $this->rows($space, $allOrigins)->where('delivery_id', $row->delivery_id)->where('status', DeliveryRowStatus::Leased->value)
                    ->where('lease_token', $row->lease_token)->where('leased_until', '<=', DeliveryClock::now($connection))->update($changes);
            }

            return $count;
        }, attempts: 3);
    }

    /** Unsupported rows remain available to other workers during a rolling deployment. */
    public function parkUnsupported(SpaceId $space, int $limit = 100, int $graceSeconds = 3600, bool $allOrigins = false): int
    {
        $connection = $this->transactions->connection($space);
        $query = $this->rows($space, $allOrigins)->where('status', DeliveryRowStatus::Pending->value)->where('created_at', '<=', DeliveryClock::offset($connection, -max(1, $graceSeconds)))
            ->whereNot($this->compatible(...))->orderBy('id')->limit(max(0, $limit));
        $count = 0;
        foreach ($query->get() as $row) {
            if ($this->heartbeat->supported(Values::string($row->originating_space), Values::string($row->consumer_key), Values::integer($row->handler_version), Values::string($row->destination_key))) {
                continue;
            }
            $code = isset($this->plugins->graph()->deliveries[Values::string($row->consumer_key)]) ? 'DELIVERY_PAYLOAD_VERSION_UNSUPPORTED' : 'DELIVERY_HANDLER_UNAVAILABLE';
            $count += $this->rows($space, $allOrigins)->where('delivery_id', $row->delivery_id)->where('status', DeliveryRowStatus::Pending->value)->where('handler_version', $row->handler_version)
                ->whereNull('cancel_requested_at')->update($this->terminal($connection, DeliveryRowStatus::Dead, $code));
        }

        return $count;
    }

    /** @phpstan-impure Reads current cancellation/lease state on every call. */
    public function beforeSend(DeliveryClaim $claim): bool
    {
        $this->tenants->verify($claim->tenant);
        $connection = $this->transactions->connection($claim->record->space);

        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new LogicException('DELIVERY_SEND_INSIDE_TRANSACTION');
        }
        $row = $this->live($claim)->first(['cancel_requested_at']);

        if ($row === null) {
            return false;
        }

        if ($row->cancel_requested_at !== null) {
            $this->settle($claim, DeliveryResult::cancelled('DELIVERY_CANCELLED_BEFORE_SEND'), dispatched: false);

            return false;
        }

        return true;
    }

    public function settle(DeliveryClaim $claim, DeliveryResult $result, bool $dispatched = true): bool
    {
        $this->tenants->verify($claim->tenant);
        $space = $claim->record->space;
        $connection = $this->transactions->connection($space);
        $fanout = $claim->record->key === 'core.push.fanout';
        $clock = DeliveryClock::now($connection);
        $jitter = random_int(0, 5);
        $changes = ['lease_token' => null, 'leased_until' => null, 'last_error_summary' => null, 'updated_at' => $clock];
        $columns = $fanout || in_array($result->outcome, [DeliveryOutcome::Retry, DeliveryOutcome::Continued], true)
            ? ['status', 'last_error_code', 'completed_at', 'available_at']
            : ['status', 'last_error_code', 'completed_at'];

        foreach ($columns as $column) {
            $changes[$column] = new FanoutSettlement(
                record: $claim->record,
                result: $result,
                maxAttempts: $claim->definition->maxAttempts,
                jitter: $jitter,
                driver: $connection->getDriverName(),
                column: $column,
                clock: $clock,
                fanout: $fanout,
                dispatched: $dispatched,
            );
        }

        return $this->live($claim)->update($changes) === 1;
    }

    /** Bounded renewal can never extend the current claim past its original lease budget. */
    public function renew(DeliveryClaim $claim, int $seconds): bool
    {
        $this->tenants->verify($claim->tenant);

        if ($seconds < 1 || $seconds > $claim->definition->leaseSeconds) {
            throw new LogicException('DELIVERY_RENEWAL_BUDGET_EXCEEDED');
        }
        $connection = $this->transactions->connection($claim->record->space);
        $until = min(DeliveryClock::read($connection)->modify('+'.$seconds.' seconds'), $claim->renewalDeadline)->format('Y-m-d H:i:s');

        return $this->live($claim)->whereNull('cancel_requested_at')->where('leased_until', '<', $until)
            ->update(['leased_until' => $until, 'updated_at' => DeliveryClock::now($connection)]) === 1;
    }

    public function rows(SpaceId $space, bool $allOrigins = false): Builder
    {
        $query = $this->connection($space)
            ->table(DeliveryStorage::owner($this->spaces, $space)->table('outbox_deliveries'));

        return $allOrigins ? $query : $query->where('originating_space', $space->value);
    }

    private function connection(SpaceId $space): Connection
    {
        return $this->transactions->connection($space);
    }

    /** Agent payload contracts belong to each declared recipient type, not the union of other handlers' support. */
    public static function applyCompatible(Builder $query, PluginContributions $plugins): void
    {
        // An empty definition set must match nothing, including under whereNot().
        $query->whereRaw('1 = 0');
        foreach ($plugins->graph()->deliveries as $definition) {
            if ($definition->key === 'core.agent') {
                foreach ($plugins->graph()->agents as $type => $agent) {
                    $prefix = str_replace(['!', '_', '%'], ['!!', '!_', '!%'], $type).':%';
                    $query->orWhere(fn (Builder $q) => $q->where('consumer_key', 'core.agent')
                        ->whereRaw("destination_key LIKE ? ESCAPE '!'", [$prefix])->whereIn('handler_version', $agent->supportedVersions));
                }
            } else {
                $query->orWhere(fn (Builder $q) => $q->where('consumer_key', $definition->key)->whereIn('handler_version', $definition->supportedVersions));
            }
        }
    }

    private function compatible(Builder $query): void
    {
        self::applyCompatible($query, $this->plugins);
    }

    private function live(DeliveryClaim $claim): Builder
    {
        $connection = $this->transactions->connection($claim->record->space);

        return $this->rows($claim->record->space)->where('delivery_id', $claim->record->deliveryId->value)
            ->where('status', DeliveryRowStatus::Leased->value)->where('lease_token', $claim->token)->where('leased_until', '>', DeliveryClock::now($connection));
    }

    /** @return array<string, mixed> */
    private function terminal(Connection $connection, DeliveryRowStatus $status, ?string $code): array
    {
        return ['status' => $status->value, 'lease_token' => null, 'leased_until' => null, 'last_error_code' => $code,
            'last_error_summary' => null, 'completed_at' => DeliveryClock::now($connection), 'updated_at' => DeliveryClock::now($connection)];
    }

    private function validScope(DeliveryRecord $record, ?string $tenant, string $hash): bool
    {
        $scope = $record->scope;
        $expected = ['consumer_key' => $record->key, 'version' => $record->version, 'destination_key' => $record->destinationKey,
            'destination_revision' => $record->payload['destination_revision'] ?? null, 'tenant_fingerprint' => RelayTenant::fingerprint($tenant),
            'originating_space' => $record->space->value, 'audience_policy' => $record->payload['audience_policy'] ?? null];
        $content = ['source_kind' => $record->source->kind->value, 'source_id' => $record->source->sourceId,
            'source_event_id' => $record->sourceEventId, 'consumer_key' => $record->key, 'destination_key' => $record->destinationKey,
            'handler_version' => $record->version, 'payload' => $record->payload, 'scope' => $scope];

        $compatibility = $scope['compatibility_fingerprint'] ?? null;

        return is_string($scope['tenant_fingerprint'] ?? null)
            && hash_equals($expected['tenant_fingerprint'], $scope['tenant_fingerprint'])
            && ($scope['originating_space'] ?? null) === $record->space->value
            && is_string($compatibility)
            && hash_equals(hash('sha256', DeliveryJson::encode($expected)), $compatibility)
            && hash_equals($hash, hash('sha256', DeliveryJson::encode($content)));
    }

    /** @return array<string, mixed> */
    private function json(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true, flags: JSON_THROW_ON_ERROR) : $value;

        if (! is_array($decoded)) {
            throw new LogicException('DELIVERY_JSON_INVALID');
        }

        return Values::record($decoded);
    }

    private function lock(Builder $query, Connection $connection): void
    {
        if (in_array($connection->getDriverName(), ['pgsql', 'mysql'], true)) {
            $query->lock('FOR UPDATE SKIP LOCKED');
        } else {
            $query->lockForUpdate();
        }
    }
}
