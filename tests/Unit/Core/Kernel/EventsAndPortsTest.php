<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use Closure;
use DateTimeImmutable;
use FlexCMS\Kernel\Entitlements\EntitlementDecision;
use FlexCMS\Kernel\Entitlements\TariffGatePort;
use FlexCMS\Kernel\Events\DomainEvent;
use FlexCMS\Kernel\Events\EventCodec;
use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Kernel\Ports\AuditPort;
use FlexCMS\Kernel\Ports\McpToolPort;
use FlexCMS\Kernel\Ports\PersonalDataMarker;
use FlexCMS\Kernel\Ports\RetentionPolicy;
use FlexCMS\Kernel\Scope\SchemaSearchPath;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Kernel\Scope\ScopeMode;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class EventsAndPortsTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function baseEnvelopeData(): array
    {
        $payload = ['deal_id' => '0194f3a0-0010-7000-8000-000000000010', 'stage' => 'won'];
        $digest = 'jcs-sha256-v1:'.hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));

        return [
            'event_id' => '0194f3a0-0011-7000-8000-000000000011',
            'event_type' => 'sales.deal_won',
            'schema_version' => 1,
            'occurred_at' => '2026-04-12T10:15:30.123+00:00',
            'producer_cell' => 'sales',
            'routing_scope' => 'intra_account',
            'account_id' => '0194f3a0-0002-7000-8000-000000000003',
            'scope_id' => '0194f3a0-0005-7000-8000-000000000006',
            'origin_scope_type' => 'org_unit',
            'origin_scope_id' => '0194f3a0-0005-7000-8000-000000000006',
            'actor_type' => 'human',
            'actor_id' => '0194f3a0-0004-7000-8000-000000000005',
            'active_role_id' => '0194f3a0-0006-7000-8000-000000000007',
            'ordering_key' => 'deal:0194f3a0-0010-7000-8000-000000000010',
            'ordering_seq' => 1,
            'revision' => 2,
            'payload_sha256' => $digest,
            'traceparent' => '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            'causation_id' => '0194f3a0-0012-7000-8000-000000000012',
            'correlation_id' => '0194f3a0-0013-7000-8000-000000000013',
            'payload' => $payload,
        ];
    }

    public function test_event_envelope_roundtrip_and_configurable_scope_key(): void
    {
        $data = $this->baseEnvelopeData();
        $envelope = EventEnvelope::fromArray($data);

        self::assertSame('sales.deal_won', $envelope->eventType);
        self::assertSame('intra_account', $envelope->routingScope);
        self::assertSame($data['payload_sha256'], $envelope->payloadSha256);

        $serialized = $envelope->toArray('unit_id');
        self::assertArrayHasKey('unit_id', $serialized);
        self::assertSame($data['scope_id'], $serialized['unit_id']);

        $decoded = EventEnvelope::fromArray($serialized, 'unit_id');
        self::assertSame($envelope->eventId, $decoded->eventId);
        self::assertSame($envelope->scopeId, $decoded->scopeId);
    }

    public function test_event_envelope_rejects_reserved_scope_keys_on_encode_and_decode(): void
    {
        $data = $this->baseEnvelopeData();
        $envelope = EventEnvelope::fromArray($data);
        unset($data['scope_id']);

        foreach (array_keys($data) as $key) {
            foreach ([fn (): array => $envelope->toArray($key), fn (): EventEnvelope => EventEnvelope::fromArray($data, $key)] as $operation) {
                try {
                    $operation();
                    self::fail("Expected reserved scope key {$key} to be rejected.");
                } catch (InvalidArgumentException $e) {
                    self::assertStringContainsString('reserved by EventEnvelope', $e->getMessage());
                }
            }
        }
    }

    public function test_event_envelope_enforces_anonymous_and_system_actor_invariants(): void
    {
        $anonData = $this->baseEnvelopeData();
        $anonData['routing_scope'] = 'cross_plane';
        $anonData['actor_type'] = 'anonymous';
        $anonData['actor_id'] = null;
        $anonData['active_role_id'] = null;
        $anonData['traceparent'] = null;
        $anonData['causation_id'] = null;
        $anonData['correlation_id'] = null;

        $anon = EventEnvelope::fromArray($anonData);
        self::assertNull($anon->actorId);

        $anonWithCorrelation = $anonData;
        $anonWithCorrelation['correlation_id'] = '0194f3a0-0013-7000-8000-000000000013';

        try {
            EventEnvelope::fromArray($anonWithCorrelation);
            self::fail('Expected InvalidArgumentException when anonymous envelope carries correlation_id.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $sysWithActor = $this->baseEnvelopeData();
        $sysWithActor['actor_type'] = 'system';
        $sysWithActor['active_role_id'] = null;

        $this->expectException(InvalidArgumentException::class);
        EventEnvelope::fromArray($sysWithActor);
    }

    public function test_event_envelope_rejects_malformed_digest_and_traceparent(): void
    {
        $badDigest = $this->baseEnvelopeData();
        $badDigest['payload_sha256'] = 'sha256:short';

        try {
            EventEnvelope::fromArray($badDigest);
            self::fail('Expected InvalidArgumentException for malformed payload_sha256.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $badTrace = $this->baseEnvelopeData();
        $badTrace['traceparent'] = 'invalid-trace';

        $this->expectException(InvalidArgumentException::class);
        EventEnvelope::fromArray($badTrace);
    }

    public function test_domain_event_codec_and_port_contracts_work_without_framework_coupling(): void
    {
        $now = new DateTimeImmutable('2026-04-12T10:15:30+00:00');
        $event = new readonly class($now) implements DomainEvent
        {
            public function __construct(private DateTimeImmutable $at) {}

            public function eventId(): string
            {
                return '0194f3a0-0020-7000-8000-000000000020';
            }

            public function eventType(): string
            {
                return 'billing.invoice_issued';
            }

            public function schemaVersion(): int
            {
                return 1;
            }

            public function occurredAt(): DateTimeImmutable
            {
                return $this->at;
            }

            public function orderingKey(): string
            {
                return 'invoice:1';
            }

            public function payload(): array
            {
                return ['amount_minor' => 50000, 'currency' => 'RUB'];
            }
        };

        $codec = new class implements EventCodec
        {
            public function encode(EventEnvelope $envelope): string
            {
                return json_encode($envelope->toArray(), JSON_THROW_ON_ERROR);
            }

            public function decode(string $encoded): EventEnvelope
            {
                /** @var array<string, mixed> $decoded */
                $decoded = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);

                return EventEnvelope::fromArray($decoded);
            }

            public function hashPayload(array $payload): string
            {
                ksort($payload);

                return 'jcs-sha256-v1:'.hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
            }
        };

        $envelope = new EventEnvelope(
            eventId: $event->eventId(),
            eventType: $event->eventType(),
            schemaVersion: $event->schemaVersion(),
            occurredAt: $event->occurredAt(),
            producerCell: 'billing',
            routingScope: 'intra_account',
            accountId: '0194f3a0-0002-7000-8000-000000000003',
            scopeId: '0194f3a0-0005-7000-8000-000000000006',
            originScopeType: 'org_unit',
            originScopeId: '0194f3a0-0005-7000-8000-000000000006',
            actorType: 'human',
            actorId: '0194f3a0-0004-7000-8000-000000000005',
            activeRoleId: '0194f3a0-0006-7000-8000-000000000007',
            orderingKey: $event->orderingKey(),
            orderingSeq: 1,
            revision: 0,
            payloadSha256: $codec->hashPayload($event->payload()),
            traceparent: '00-0123456789abcdef0123456789abcdef-0123456789abcdef-01',
            causationId: null,
            correlationId: null,
            payload: $event->payload(),
        );

        $rehydrated = $codec->decode($codec->encode($envelope));
        self::assertSame('billing.invoice_issued', $rehydrated->eventType);
        self::assertSame(50000, $rehydrated->payload['amount_minor']);

        $scope = new ScopeContext(
            gucPrefix: 'tenant_ns',
            accountId: '0194f3a0-0002-7000-8000-000000000003',
            incarnation: '0194f3a0-0003-7000-8000-000000000004',
            scopeId: '0194f3a0-0005-7000-8000-000000000006',
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: ['0194f3a0-0005-7000-8000-000000000006'],
            actorId: '0194f3a0-0004-7000-8000-000000000005',
            activeRoleId: '0194f3a0-0006-7000-8000-000000000007',
            searchPath: SchemaSearchPath::from(['org', 'access']),
        );

        $audit = new class implements AuditPort
        {
            public function record(string $action, string $resourceType, string $resourceId, array $attributes = [], ?ScopeContext $scope = null): string
            {
                return sprintf('%s:%s:%s:%s', $action, $resourceType, $resourceId, $scope->accountId ?? 'none');
            }
        };

        $tariff = new class implements TariffGatePort
        {
            public function withinRequest(Closure $work): mixed
            {
                return $work($this);
            }

            public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool
            {
                return $featureKey === 'audit_export';
            }

            public function requireFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): EntitlementDecision
            {
                return new EntitlementDecision(1);
            }

            public function limitFor(string $accountId, string $quotaKey, bool $write = false, int $minimumEpoch = 1, bool $localEntityCap = false): string
            {
                return '1000.00';
            }
        };

        $mcpTool = new class implements McpToolPort
        {
            public function toolName(): string
            {
                return 'crm.deals.lookup';
            }

            public function descriptor(): array
            {
                return ['name' => $this->toolName(), 'read_only' => true];
            }

            public function invoke(ScopeContext $scope, array $arguments): array
            {
                return ['account_id' => $scope->accountId, 'query' => $arguments['q'] ?? null];
            }
        };

        $retention = new class($now->modify('+5 years')) implements RetentionPolicy
        {
            public function __construct(private DateTimeImmutable $until) {}

            public function policyCode(): string
            {
                return 'statutory-accounting-5y';
            }

            public function retentionDays(): int
            {
                return 1825;
            }

            public function isDeletionBlocked(DateTimeImmutable $now): bool
            {
                return $now < $this->until;
            }

            public function retainUntil(): DateTimeImmutable
            {
                return $this->until;
            }
        };

        $pii = new class implements PersonalDataMarker
        {
            public function dataCategory(): string
            {
                return 'contact_identity';
            }

            public function protectedFieldNames(): array
            {
                return ['full_name', 'phone_e164'];
            }

            public function requiresLocalization(): bool
            {
                return true;
            }
        };

        self::assertStringContainsString($scope->accountId, $audit->record('deal.won', 'deal', 'd1', [], $scope));
        self::assertTrue($tariff->hasFeature($scope->accountId, 'audit_export'));
        self::assertSame('1000.00', $tariff->limitFor($scope->accountId, 'api_rpm'));
        self::assertSame($scope->accountId, $mcpTool->invoke($scope, ['q' => 'acme'])['account_id']);
        self::assertTrue($retention->isDeletionBlocked($now));
        self::assertTrue($pii->requiresLocalization());
    }
}
