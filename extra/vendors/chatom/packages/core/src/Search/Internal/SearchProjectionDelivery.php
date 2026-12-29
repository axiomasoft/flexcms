<?php

declare(strict_types=1);

namespace Chatom\Search\Internal;

use Chatom\Outbox\Contracts\DeliveryHandler;
use Chatom\Outbox\Data\DeliveryRecord;
use Chatom\Outbox\Data\DeliveryResult;
use Chatom\Outbox\Internal\DeliveryClaim;
use Chatom\Outbox\Internal\DeliveryLeases;
use Chatom\Outbox\Internal\RelayTenant;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Search\Contracts\SearchProjectionSink;
use Chatom\Search\Data\SearchProjectionMutation;
use Chatom\Search\Enums\ProjectionMutationKind;
use Chatom\Search\Exceptions\ProjectionContentConflict;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Support\Internal\Values;
use Illuminate\Contracts\Container\Container;
use LogicException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class SearchProjectionDelivery implements DeliveryHandler
{
    public function __construct(private PluginContributions $plugins, private Container $container,
        private SearchProjectionPrivacy $privacy, private TenantContext $tenants,
        private SpaceTransactions $transactions, private DeliveryClaim $claim, private DeliveryLeases $leases) {}

    public function deliver(DeliveryRecord $delivery): DeliveryResult
    {
        if ($this->transactions->connection($delivery->space)->transactionLevel() !== 0) {
            throw new LogicException('SEARCH_PROJECTION_OUTSIDE_TRANSACTION_REQUIRED');
        }
        $definition = $this->plugins->graph()->searchProjections[$delivery->destinationKey] ?? null;
        $payload = $delivery->payload;
        $tenant = $this->tenants->current();
        $fingerprint = RelayTenant::fingerprint($tenant?->value);

        if (($delivery->scope['tenant_fingerprint'] ?? null) !== $fingerprint) {
            return DeliveryResult::permanentFailure('SEARCH_PROJECTION_TENANT_MISMATCH');
        }

        if ($definition === null || $definition->schemaVersion !== ($payload['schema_version'] ?? null)) {
            return DeliveryResult::permanentFailure('SEARCH_PROJECTION_DESTINATION_UNAVAILABLE');
        }
        $kind = ProjectionMutationKind::from(Values::string($payload['kind'] ?? null));
        $message = Values::string($payload['message_id'] ?? null);
        $channel = Values::string($payload['channel_id'] ?? null);

        if ($kind === ProjectionMutationKind::Upsert && ! $this->privacy->allows($delivery->space, $message, $channel,
            Values::integer($payload['message_revision'] ?? null), Values::string($payload['channel_policy'] ?? null))) {
            return DeliveryResult::cancelled('SEARCH_PROJECTION_VISIBILITY_NARROWED');
        }
        $sink = Values::makeAs($this->container, $definition->handler, SearchProjectionSink::class);

        // Construction may run host code; recheck before dispatch as well.
        if ($this->tenants->current()?->value !== $tenant?->value) {
            return DeliveryResult::permanentFailure('SEARCH_PROJECTION_TENANT_MISMATCH');
        }

        if ($kind === ProjectionMutationKind::Upsert && ! $this->privacy->allows($delivery->space, $message, $channel,
            Values::integer($payload['message_revision'] ?? null), Values::string($payload['channel_policy'] ?? null))) {
            return DeliveryResult::cancelled('SEARCH_PROJECTION_VISIBILITY_NARROWED');
        }

        if (! $this->leases->beforeSend($this->claim)) {
            return DeliveryResult::cancelled('SEARCH_PROJECTION_LEASE_OR_CANCELLATION_CHANGED');
        }

        try {
            $sink->apply(new SearchProjectionMutation($delivery->destinationKey, Values::string($payload['document_id'] ?? null),
                $delivery->space, $tenant, Values::integer($payload['generation'] ?? null),
                Values::integer($payload['revision'] ?? null), $kind, Values::record($payload['document'] ?? null), $delivery->idempotencyKey));
        } catch (ProjectionContentConflict) {
            return DeliveryResult::permanentFailure('SEARCH_PROJECTION_CONTENT_CONFLICT');
        }

        return DeliveryResult::succeeded();
    }
}
