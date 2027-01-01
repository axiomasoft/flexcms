<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Outbox;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Flex\CustomFields\Internal\OutboxSchemaFacts;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\AdmissionTicket;
use Flex\Foundation\Context\Data\ProviderAttempt;
use Flex\Foundation\Context\Data\StoredWorkProof;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Data\Internal\ArrayDataScopeCodec;
use Flex\Foundation\Foundation\Contracts\ReferenceAdmission;
use Flex\Foundation\Foundation\Contracts\ReferenceOwners;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Flex\Foundation\Messaging\Contracts\TraceContextBridge;
use Flex\Foundation\Messaging\Data\MessageContract;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Data\MessagePayload;
use Flex\Foundation\Messaging\Enums\MessageClass;
use Flex\Foundation\Messaging\Enums\PiiClass;
use Flex\Foundation\Messaging\Internal\ArrayMessageContractRegistry;
use Flex\Foundation\Messaging\Internal\SqlOutbox;
use Flex\Foundation\Messaging\Laravel\MessagingRegistrar;
use Flex\Foundation\Messaging\Support\MessageEnvelopeMapper;
use Flex\Foundation\Observability\Data\OperationContext;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Outbox\Contracts\OutboxPublishReceipt;
use Flex\Outbox\Writer\PartitionedPgOutboxDriver;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use LogicException;
use Override;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class MessagingMigrationTest extends TestCase
{
    public function test_core_foundation_src_has_zero_legacy_outbox_or_inbox_table_references(): void
    {
        $src = dirname(__DIR__, 4).'/core/foundation/src';
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src));
        $violations = [];
        /** @var SplFileInfo $file */
        foreach ($it as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());
            if (str_contains($contents, 'sys_outbox_messages') || str_contains($contents, 'sys_inbox_messages')) {
                $violations[] = $file->getPathname();
            }
        }

        self::assertSame([], $violations, 'core/foundation/src must not reference sys_outbox_messages or sys_inbox_messages.');
    }

    public function test_publisher_matches_the_installation_topology(): void
    {
        foreach (RuntimeTopology::cases() as $topology) {
            $app = new Application(dirname(__DIR__, 4));
            $app->instance(RuntimeTopology::class, $topology);
            (new MessagingRegistrar)->register($app);

            $publisher = $app->make(EventPublisherInterface::class);
            self::assertInstanceOf(
                $topology === RuntimeTopology::Distributed ? PartitionedPgOutboxDriver::class : ClassicOutboxDriver::class,
                $publisher,
            );
            self::assertSame($publisher, $app->make(EventPublisherInterface::class));
        }
    }

    public function test_message_envelope_mapper_and_outbox_schema_facts_emit_canonical_event_envelope(): void
    {
        $scope = new DataScope(
            deploymentId: '01950000-0000-7000-8000-000000000001',
            accountId: '01950000-0000-7000-8000-000000000010',
            workspaceId: null,
            bindingId: '01950000-0000-7000-8000-000000000100',
            bindingGeneration: 1,
            accountIncarnation: '01950000-0000-7000-8000-000000000010',
            restoreEpoch: str_repeat('a', 64),
            principalKind: 'service',
            principalId: 'sys',
        );
        $now = new DateTimeImmutable('2026-12-31T00:00:00Z', new DateTimeZone('UTC'));

        $mapped = MessageEnvelopeMapper::toEventEnvelope(new MessageEnvelope(
            messageId: 'opaque-id-1',
            source: 'urn:flex:test',
            name: 'test.event',
            contractVersion: 1,
            occurredAt: $now,
            scope: $scope,
            payload: new MessagePayload(['hello' => 'world']),
            piiClass: PiiClass::None,
            subject: new EntityHandle('cms.page'),
            correlationId: 'corr-1',
        ));
        self::assertSame('test.event', $mapped->eventType);
        self::assertSame('system', $mapped->actorType);
        self::assertNull($mapped->actorId);
        self::assertStringStartsWith('jcs-sha256-v1:', $mapped->payloadSha256);

        /** @var list<EventEnvelope> $published */
        $published = [];
        $publisher = new class($published) implements EventPublisherInterface
        {
            /** @param list<EventEnvelope> $published */
            public function __construct(private array &$published) {}

            public function publish(ConnectionInterface $db, EventEnvelope $envelope, array $consumers = []): OutboxPublishReceipt
            {
                $this->published[] = $envelope;

                return new OutboxPublishReceipt($envelope->eventId, '2026-12-31T00:00:00Z', 0, false, $consumers);
            }
        };
        $clock = new class($now) implements ClockInterface
        {
            public function __construct(private readonly DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        $facts = new OutboxSchemaFacts($publisher, $clock);
        $facts->requested(
            db: self::createStub(ConnectionInterface::class),
            scope: $scope,
            entity: new EntityHandle('cms.page'),
            plan: 'plan-1',
            digest: str_repeat('b', 64),
            messageId: 'msg-cf-1',
        );

        self::assertCount(1, $published);
        self::assertSame('fields.schema.requested', $published[0]->eventType);
    }

    public function test_sql_outbox_append_forwards_trace_metadata_and_encoded_scope_to_event_publisher(): void
    {
        $scope = new DataScope(
            deploymentId: '01950000-0000-7000-8000-000000000001',
            accountId: '01950000-0000-7000-8000-000000000010',
            workspaceId: '01950000-0000-7000-8000-000000000020',
            bindingId: '01950000-0000-7000-8000-000000000100',
            bindingGeneration: 3,
            accountIncarnation: '01950000-0000-7000-8000-000000000011',
            restoreEpoch: str_repeat('e', 64),
            principalKind: 'user',
            principalId: 'usr-1',
        );
        $now = new DateTimeImmutable('2026-12-31T01:02:03Z', new DateTimeZone('UTC'));
        $expectedSeal = str_repeat('c', 64);
        $traceparent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        $tracestate = 'congo=t61rcWkgMzE';

        $scopes = new ArrayDataScopeCodec;
        $contracts = new ArrayMessageContractRegistry([
            new MessageContract(
                name: 'test.event',
                version: 1,
                class: MessageClass::IntegrationEvent,
                owner: 'flexcms/foundation',
                maxPiiClass: PiiClass::None,
                channel: 'events',
            ),
        ]);
        $current = new class implements CurrentWorkScope
        {
            #[Override]
            public function assert(DataScope $scope, ?ConnectionInterface $connection = null): TenantContext
            {
                return new TenantContext(new AccountRef(
                    id: $scope->accountId,
                    slug: 'test',
                    status: 'active',
                    features: [],
                    limits: [],
                ));
            }
        };
        $issuer = new class($expectedSeal) implements StoredWorkIssuer
        {
            public function __construct(private readonly string $seal) {}

            #[Override]
            public function issue(DataScope $scope, string $owner, string $reference): StoredWorkProof
            {
                return new StoredWorkProof(owner: $owner, reference: $reference, seal: $this->seal);
            }
        };
        $traces = new class($traceparent, $tracestate) implements TraceContextBridge
        {
            public function __construct(
                private readonly string $traceparent,
                private readonly string $tracestate,
            ) {}

            #[Override]
            public function inject(array $metadata): array
            {
                return [
                    ...$metadata,
                    'traceparent' => $this->traceparent,
                    'tracestate' => $this->tracestate,
                ];
            }

            #[Override]
            public function linkedConsumer(array $metadata, OperationContext $operation, Closure $work): mixed
            {
                return $work();
            }
        };

        /** @var list<EventEnvelope> $published */
        $published = [];
        $publisher = new class($published) implements EventPublisherInterface
        {
            /** @param list<EventEnvelope> $published */
            public function __construct(private array &$published) {}

            #[Override]
            public function publish(ConnectionInterface $db, EventEnvelope $envelope, array $consumers = []): OutboxPublishReceipt
            {
                $this->published[] = $envelope;

                return new OutboxPublishReceipt($envelope->eventId, '2026-12-31T01:02:03Z', 0, false, $consumers);
            }
        };

        $outbox = new SqlOutbox(
            current: $current,
            issuer: $issuer,
            contracts: $contracts,
            scopes: $scopes,
            traces: $traces,
            publisher: $publisher,
        );

        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('transactionLevel')->willReturn(1);

        $message = new MessageEnvelope(
            messageId: 'opaque-outbox-1',
            source: 'urn:flex:test',
            name: 'test.event',
            contractVersion: 1,
            occurredAt: $now,
            scope: $scope,
            payload: new MessagePayload(['hello' => 'world']),
            piiClass: PiiClass::None,
            subject: new EntityHandle('cms.page'),
            correlationId: 'corr-outbox-1',
            causationId: 'cause-outbox-1',
        );

        $previous = Container::getInstance();
        $app = new Application(dirname(__DIR__, 4));
        $app->instance(ReferenceOwners::class, new class implements ReferenceOwners
        {
            #[Override]
            public function resolve(DataScope $scope, string $producer, string $kind, array $witness): array
            {
                return [];
            }
        });
        $app->instance(ReferenceAdmission::class, new class implements ReferenceAdmission
        {
            #[Override]
            public function enlist(DataScope $scope, ConnectionInterface $connection, ModuleRef $target, ModuleRef ...$also): void {}

            #[Override]
            public function reserve(DataScope $scope, ProviderAttempt $attempt, ModuleRef $target, ModuleRef ...$also): AdmissionTicket
            {
                throw new LogicException('Not used in unit test.');
            }
        });

        Container::setInstance($app);
        try {
            $outbox->append($connection, $message);
        } finally {
            Container::setInstance($previous);
        }

        self::assertCount(1, $published);
        $envelope = $published[0];
        self::assertSame($traceparent, $envelope->traceparent);
        self::assertSame('cause-outbox-1', $envelope->causationId);
        self::assertSame('corr-outbox-1', $envelope->correlationId);

        $messaging = $envelope->payload['_messaging'] ?? null;
        self::assertIsArray($messaging);
        self::assertSame(
            ['traceparent' => $traceparent, 'tracestate' => $tracestate],
            $messaging['metadata'] ?? null,
        );
        self::assertSame($scopes->encode($scope), $messaging['scope'] ?? null);
        self::assertSame($expectedSeal, $messaging['seal'] ?? null);
    }
}
