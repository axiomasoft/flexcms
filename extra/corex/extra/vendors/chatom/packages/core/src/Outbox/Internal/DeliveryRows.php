<?php

declare(strict_types=1);

namespace Chatom\Outbox\Internal;

use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Outbox\Enums\DeliverySourceKind;
use Chatom\Outbox\Exceptions\DeliveryIntentConflict;
use Chatom\Plugins\Internal\PluginContributions;
use Chatom\Schema\Enums\IdStrategy;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Internal\Values;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use stdClass;

/** Internal canonical row preparation and bounded push bulk staging; no transport. */
#[Internal]
final readonly class DeliveryRows
{
    public function __construct(
        private SpaceTransactions $transactions,
        private SpaceDefinitions $spaces,
        private PluginContributions $contributions,
        private TenantContext $tenants,
    ) {}

    /** Diagnose the same captured compatibility contract checked when the relay claims a row. */
    public static function scopeStale(stdClass $row, string $tenantFingerprint): bool
    {
        $scope = is_string($row->scope) ? json_decode($row->scope, true) : null;
        $payload = is_string($row->payload) ? json_decode($row->payload, true) : null;

        if (! is_array($scope) || ! is_array($payload)
            || ($scope['tenant_fingerprint'] ?? null) !== $tenantFingerprint
            || ($scope['originating_space'] ?? null) !== $row->originating_space) {
            return true;
        }

        try {
            $expected = hash('sha256', DeliveryJson::encode([
                'consumer_key' => $row->consumer_key, 'version' => Values::integer($row->handler_version),
                'destination_key' => $row->destination_key, 'destination_revision' => $payload['destination_revision'] ?? null,
                'tenant_fingerprint' => $tenantFingerprint, 'originating_space' => $row->originating_space,
                'audience_policy' => $payload['audience_policy'] ?? null,
            ]));
        } catch (InvalidArgumentException) {
            return true;
        }

        $fingerprint = $scope['compatibility_fingerprint'] ?? null;

        return ! is_string($fingerprint) || ! hash_equals($expected, $fingerprint);
    }

    /**
     * Internal bounded push page: one insert and at most one identity consistency read.
     *
     * @internal
     *
     * @param  list<array{destination: string, payload: array<string, mixed>}>  $entries
     */
    public function stagePushPage(SpaceId $space, DeliverySource $source, array $entries): void
    {
        if (count($entries) > 100) {
            throw new InvalidArgumentException('PUSH_PAGE_TOO_LARGE');
        }

        if ($entries === []) {
            return;
        }
        $rows = [];
        foreach ($entries as $entry) {
            $row = $this->prepare($space, $source, 'core.push', $entry['destination'], $entry['payload']);

            if (isset($rows[$entry['destination']]) && ! hash_equals(Values::string($rows[$entry['destination']]['content_hash']), Values::string($row['content_hash']))) {
                throw new DeliveryIntentConflict;
            }
            $rows[$entry['destination']] = $row;
        }
        $table = $this->transactions->connection($space)->table(DeliveryStorage::table($this->spaces, $space));

        if ($table->insertOrIgnore(array_values($rows)) === count($rows)) {
            return;
        }
        $existing = $table->where('source_kind', $source->kind->value)->where('source_id', $source->sourceId)
            ->where('consumer_key', 'core.push')->whereIn('destination_key', array_keys($rows))->lockForUpdate()
            ->get(['destination_key', 'content_hash']);

        if ($existing->count() !== count($rows)) {
            throw new DeliveryIntentConflict;
        }
        foreach ($existing as $item) {
            if (! hash_equals(Values::string($item->content_hash), Values::string($rows[Values::string($item->destination_key)]['content_hash']))) {
                throw new DeliveryIntentConflict;
            }
        }
    }

    /** @param array<string, mixed> $payload
     * @return array<string, mixed> */
    public function prepare(SpaceId $space, DeliverySource $source, string $consumerKey, string $destinationKey, array $payload): array
    {
        $owner = $this->spaces->get($space);
        $connection = $this->transactions->connection($space);

        if ($connection->transactionLevel() < 1 || ! $connection->getPdo()->inTransaction()) {
            throw new LogicException('DELIVERY_TRANSACTION_REQUIRED: an active matching space connection is required.');
        }
        $definition = $this->contributions->graph()->deliveries[$consumerKey] ?? throw new InvalidArgumentException('DELIVERY_HANDLER_UNDECLARED');

        $version = $definition->version;

        // core.agent has separately declared producers per actor type; each pins its own invocation contract.
        if ($consumerKey === 'core.agent') {
            $agent = Values::record($payload['agent'] ?? null);
            $producer = $this->contributions->graph()->agents[Values::string($agent['type'] ?? null)] ?? null;

            if ($producer === null || $producer->handlerKey !== ($payload['handler_key'] ?? null)
                || $producer->version !== ($payload['handler_version'] ?? null)
                || $destinationKey !== Values::string($agent['type'] ?? null).':'.Values::string($payload['invocation_key'] ?? null)) {
                throw new InvalidArgumentException('AGENT_INVOCATION_PRODUCER_INVALID');
            }
            $version = $producer->version;
        }

        if (($payload['version'] ?? null) !== $version || ! in_array($version, $definition->supportedVersions, true)) {
            throw new InvalidArgumentException('DELIVERY_PAYLOAD_VERSION_INVALID');
        }
        foreach (['destination_revision', 'audience_policy'] as $field) {
            if (! is_string($payload[$field] ?? null) || $payload[$field] === '' || strlen($payload[$field]) > 191) {
                throw new InvalidArgumentException('DELIVERY_DESTINATION_METADATA_INVALID');
            }
        }

        if ($destinationKey === '' || strlen($destinationKey) > 191 || preg_match('//u', $destinationKey) !== 1) {
            throw new InvalidArgumentException('DELIVERY_DESTINATION_INVALID');
        }
        $canonicalPayload = DeliveryJson::canonical($payload);
        $encoded = DeliveryJson::encodeCanonical($canonicalPayload);
        $tenantFingerprint = RelayTenant::fingerprint($this->tenants->current()?->value);
        $canonicalScope = DeliveryJson::canonical([
            'tenant_fingerprint' => $tenantFingerprint,
            'originating_space' => $space->value,
            'destination_revision' => $payload['destination_revision'],
            'audience_policy' => $payload['audience_policy'],
            'compatibility_fingerprint' => hash('sha256', DeliveryJson::encode([
                'consumer_key' => $consumerKey, 'version' => $version,
                'destination_key' => $destinationKey, 'destination_revision' => $payload['destination_revision'],
                'tenant_fingerprint' => $tenantFingerprint, 'originating_space' => $space->value,
                'audience_policy' => $payload['audience_policy'],
            ])),
        ]);
        $scope = DeliveryJson::encodeCanonical($canonicalScope);
        $sourceEventId = $source->kind === DeliverySourceKind::Event ? $source->sourceId : null;
        $contentEnvelope = [
            'consumer_key' => $consumerKey,
            'destination_key' => $destinationKey,
            'handler_version' => $version,
            'payload' => $canonicalPayload,
            'scope' => $canonicalScope,
            'source_event_id' => $sourceEventId,
            'source_id' => $source->sourceId,
            'source_kind' => $source->kind->value,
        ];
        $hash = hash('sha256', DeliveryJson::encodeCanonical($contentEnvelope));
        $deliveryId = DeliveryId::from((string) Str::uuid7());
        $key = match (IdStrategy::from($owner->idStrategyKey())) {
            IdStrategy::Bigint => [],
            IdStrategy::Ulid => ['id' => (string) Str::ulid()],
            IdStrategy::Uuid7 => ['id' => (string) Str::uuid7()],
        };
        $clock = DeliveryClock::now($connection);

        return [
            ...$key, 'delivery_id' => $deliveryId->value,
            'source_kind' => $source->kind->value, 'source_id' => $source->sourceId,
            'source_event_id' => $sourceEventId, 'consumer_key' => $consumerKey,
            'destination_key' => $destinationKey, 'originating_space' => $space->value,
            'handler_version' => $version, 'payload' => $encoded, 'scope' => $scope,
            'content_hash' => $hash, 'progress' => null, 'status' => DeliveryRowStatus::Pending->value, 'attempts' => 0,
            'available_at' => $clock, 'created_at' => $clock, 'updated_at' => $clock,
        ];
    }
}
