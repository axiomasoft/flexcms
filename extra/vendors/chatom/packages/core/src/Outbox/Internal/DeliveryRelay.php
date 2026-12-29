<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Chatom\Telemetry\Contracts\SignalRecorder;
use Chatom\Telemetry\Internal\NullSignalRecorder;
use Chatom\Telemetry\Signals;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Packman\Attributes\Internal;
use Throwable;

/** At-least-once transport. A lost acknowledgement can repeat the same idempotency key. */
#[Internal]
final class DeliveryRelay
{
    /** @var array<string, true> */
    private array $readyTables = [];

    public function __construct(
        private readonly DeliveryLeases $leases,
        private readonly SpaceTransactions $transactions,
        private readonly SpaceDefinitions $spaces,
        private readonly Container $container,
        private readonly Signals $signals,
        private readonly SignalRecorder $recorder,
        private readonly RelayTenant $tenants,
        private readonly RelayHeartbeat $heartbeat,
        private readonly PluginContributions $plugins,
    ) {}

    public function processSpace(SpaceId $space, int $limit, bool $allOrigins = false): int
    {
        $connection = $this->transactions->connection($space);
        $table = DeliveryStorage::table($this->spaces, $space);
        $tableKey = ($connection->getName() ?? '').':'.$table;

        if (! isset($this->readyTables[$tableKey])) {
            if (! $connection->getSchemaBuilder()->hasTable($table)) {
                return 0;
            }
            $this->readyTables[$tableKey] = true;
        }
        $this->heartbeat->advertise($this->spaces->get($space), $this->plugins->graph()->deliveries);
        $this->leases->recover($space, $limit, $allOrigins);
        $this->leases->parkUnsupported($space, $limit, allOrigins: $allOrigins);

        if (! $this->leases->rows($space, $allOrigins)->where('status', DeliveryRowStatus::Pending->value)->exists()) {
            return 0;
        }
        DeliveryTimeout::assertAvailable();
        // Claim one at a time: the second lease never expires while the first handler is running.
        $processed = 0;
        for ($i = 0; $i < $limit; $i++) {
            $claims = $this->leases->claim($space, allOrigins: $allOrigins);

            if ($claims === []) {
                break;
            }
            $this->dispatch($claims[0]);
            $processed++;
        }

        return $processed;
    }

    public function dispatch(DeliveryClaim $claim): bool
    {
        $fanout = $claim->record->key === 'core.push.fanout';

        $this->tenants->verify($claim->tenant);
        $connection = $this->transactions->connection($claim->record->space);

        if ($connection->transactionLevel() !== 0 || $connection->getPdo()->inTransaction()) {
            throw new LogicException('DELIVERY_SEND_INSIDE_TRANSACTION');
        }

        DeliveryTimeout::assertAvailable();
        $started = hrtime(true);
        $result = null;
        $handler = null;

        try {
            // Construction can perform host work: verify lease and cancellation afterwards.
            $handler = $this->container->make($claim->definition->handler, in_array($claim->record->key, ['core.agent', 'core.push', 'core.push.fanout', 'core.broadcast', 'core.search'], true) ? ['claim' => $claim] : []);
        } catch (Throwable) {
            $result = $this->retryOnException($claim, $fanout);
        }

        if (! $result instanceof DeliveryResult) {
            if (! $handler instanceof DeliveryHandler || (! $fanout && ! $this->leases->beforeSend($claim))) {
                $this->observe($claim, $this->latency($started), null);

                return false;
            }

            try {
                $result = DeliveryTimeout::run($claim->definition->timeoutSeconds, fn (): DeliveryResult => $handler->deliver($claim->record));
            } catch (Throwable) {
                $result = $this->retryOnException($claim, $fanout);
            }
        }
        $settled = $this->leases->settle($claim, $result);

        $status = $this->observe($claim, $this->latency($started), $result);

        if ($settled) {
            $this->signals->delivery($status);
        }

        return $settled;
    }

    private function retryOnException(DeliveryClaim $claim, bool $fanout): DeliveryResult
    {
        $this->tenants->verify($claim->tenant);
        // Never persist exception messages, private bodies, credentials or stack arguments.
        $clock = $fanout ? $claim->renewalDeadline->modify('-'.($claim->definition->leaseSeconds * 2).' seconds')
            : DeliveryClock::read($this->transactions->connection($claim->record->space));

        return DeliveryResult::retry($clock, 'DELIVERY_HANDLER_EXCEPTION');
    }

    private function observe(DeliveryClaim $claim, int $latency, ?DeliveryResult $result): string
    {
        // Disabled telemetry must not spend a fanout SQL command on an unused observation.
        if ($this->recorder instanceof NullSignalRecorder) {
            return '';
        }
        $row = $this->leases->rows($claim->record->space)->where('delivery_id', $claim->record->deliveryId->value)
            ->first(['status', 'last_error_code', 'leased_until']);
        $status = $row === null ? '' : Values::string($row->status);

        if ($row === null) {
            return $status;
        }
        $lease = 'none';

        if ($status === DeliveryRowStatus::Leased->value && is_string($row->leased_until) && $row->leased_until !== '') {
            $now = DeliveryClock::read($this->transactions->connection($claim->record->space))->format('Y-m-d H:i:s');
            $lease = $row->leased_until < $now ? 'expired' : 'active';
        }
        $code = is_string($row->last_error_code) && $row->last_error_code !== ''
            ? $row->last_error_code
            : ($result instanceof DeliveryResult ? $result->errorCode ?? $result->reason : (null));
        $this->signals->deliveryState(
            event: $claim->record->sourceEventId,
            deliveryId: $claim->record->deliveryId->value,
            consumer: $claim->record->key,
            destinationKey: $claim->record->destinationKey,
            attempt: $claim->record->attempt,
            status: $status,
            lease: $lease,
            latency: $latency,
            errorCode: is_string($code) ? $code : null,
            protected: $claim->tenant === null || $claim->tenant === '' ? [] : ['tenant' => $claim->tenant],
        );

        return $status;
    }

    private function latency(int $started): int
    {
        return max(0, (int) ((hrtime(true) - $started) / 1_000_000));
    }
}
