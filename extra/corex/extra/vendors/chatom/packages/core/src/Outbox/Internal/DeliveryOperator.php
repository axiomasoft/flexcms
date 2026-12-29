<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Actors\Data\ActorRef;
use Chatom\Outbox\Data\DeliveryId;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Internal\Services\ConnectionWork;
use Chatom\Support\Internal\Values;
use Illuminate\Support\Str;
use LogicException;
use Packman\Attributes\Internal;

/** Explicit operator actions; immutable delivery bytes and external identity never change. */
#[Internal]
final readonly class DeliveryOperator
{
    public function __construct(
        private DeliveryLeases $leases,
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private RelayTenant $tenants,
    ) {}

    public function cancel(SpaceId $space, DeliveryId $id, string $expectedStatus, int $version, ActorRef $actor, string $reason): bool
    {
        return $this->change($space, $id, $expectedStatus, $version, $actor, $reason, false);
    }

    public function redrive(SpaceId $space, DeliveryId $id, int $version, ActorRef $actor, string $reason): bool
    {
        return $this->change($space, $id, DeliveryRowStatus::Dead->value, $version, $actor, $reason, true);
    }

    private function change(SpaceId $space, DeliveryId $id, string $status, int $version, ActorRef $actor, string $reason, bool $redrive): bool
    {
        if (! in_array($status, DeliveryRowStatus::values(DeliveryRowStatus::Pending, DeliveryRowStatus::Dead, DeliveryRowStatus::Leased), true) || preg_match('/^[a-zA-Z0-9_.:-]{1,128}$/D', $reason) !== 1) {
            throw new LogicException('DELIVERY_OPERATOR_INPUT_INVALID');
        }
        $tenant = $this->tenants->current();
        $connection = $this->transactions->connection($space);

        return ConnectionWork::run($connection, function () use ($space, $id, $status, $version, $actor, $reason, $redrive, $tenant, $connection): bool {
            $this->tenants->verify($tenant);
            $query = $this->leases->rows($space)->where('delivery_id', $id->value)->where('status', $status)->where('handler_version', $version);

            if (! $redrive) {
                $query->whereNull('cancel_requested_at');
            }
            $row = $query->lockForUpdate()->first();

            if ($row === null) {
                return false;
            }
            $scope = Values::record(json_decode(Values::string($row->scope), true, flags: JSON_THROW_ON_ERROR));

            if (($scope['tenant_fingerprint'] ?? null) !== RelayTenant::fingerprint($tenant)) {
                throw new LogicException('DELIVERY_TENANT_MISMATCH');
            }

            if ($redrive && ! (clone $query)->where('created_at', '>=', DeliveryClock::offset($connection, -30 * 86400))->exists()) {
                throw new LogicException('DELIVERY_REDRIVE_EXPIRED');
            }
            $clock = DeliveryClock::now($connection);
            $changes = $redrive
                ? ['status' => DeliveryRowStatus::Pending->value, 'attempts' => 0, 'available_at' => $clock, 'completed_at' => null,
                    'lease_token' => null, 'leased_until' => null, 'cancel_requested_at' => null, 'cancel_reason' => null]
                : ['cancel_requested_at' => $clock, 'cancel_reason' => $reason];

            if (! $redrive && $status !== DeliveryRowStatus::Leased->value) {
                $changes += ['status' => DeliveryRowStatus::Cancelled->value, 'completed_at' => $clock, 'last_error_code' => $reason];
            }

            if ($status === DeliveryRowStatus::Leased->value) {
                $query->where('lease_token', $row->lease_token);
            }

            if ($query->update([...$changes, 'updated_at' => $clock]) !== 1) {
                return false;
            }
            // A local operational audit journal in the existing outbox; never a CloudEvent or fanout.
            // Kept in the same owning transaction, even when an external audit sink is unavailable.
            $owner = $this->spaces->get($space);
            $key = match (IdStrategy::from($owner->idStrategyKey())) {
                IdStrategy::Bigint => [], IdStrategy::Ulid => ['id' => (string) Str::ulid()], IdStrategy::Uuid7 => ['id' => (string) Str::uuid7()],
            };
            $connection->table(DeliveryStorage::table($this->spaces, $space, 'outbox'))->insert([
                ...$key, 'event_id' => (string) Str::uuid7(), 'space' => $space->value, 'topic' => null,
                'event' => 'internal.delivery.operator', 'payload' => DeliveryJson::encode([
                    'action' => $redrive ? 'AUD-REDRIVE' : 'AUD-REMOVE', 'delivery_id' => $id->value,
                    'actor' => ['type' => $actor->type, 'id' => $actor->id], 'reason' => $reason, 'from' => $status,
                    'to' => $redrive ? DeliveryRowStatus::Pending->value : ($status === DeliveryRowStatus::Leased->value ? 'cancel_requested' : DeliveryRowStatus::Cancelled->value),
                ]), 'status' => DeliveryRowStatus::Settled->value, 'attempts' => 0, 'available_at' => $clock,
                'dispatched_at' => $clock, 'created_at' => $clock, 'updated_at' => $clock,
            ]);

            return true;
        }, attempts: 3);
    }
}
