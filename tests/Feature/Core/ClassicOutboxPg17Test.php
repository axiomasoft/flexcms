<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\AdmissionTicket;
use Flex\Foundation\Context\Data\ProviderAttempt;
use Flex\Foundation\Context\Data\StoredWorkProof;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\RecordRef;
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
use Flex\Foundation\Messaging\Internal\SqlOutboxRelay;
use Flex\Foundation\Observability\Data\OperationContext;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Outbox\Classic\ClassicOutboxDispatcher;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Flex\Outbox\Classic\ClassicOutboxSchema;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use LogicException;
use Override;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Tests\Support\TestEnvironment;

final class ClassicOutboxPg17Test extends TestCase
{
    private string $schema = '';

    private ?Connection $conn = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'outbox_cls_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $this->conn = $capsule->getConnection('pgsql');
        $this->conn->setTransactionManager(new DatabaseTransactionsManager);
        $this->conn->statement("CREATE SCHEMA \"{$this->schema}\"");
        (new ClassicOutboxSchema)->install($this->conn, $this->schema);
    }

    protected function tearDown(): void
    {
        if ($this->conn instanceof Connection) {
            if ($this->schema !== '') {
                $this->conn->statement("DROP SCHEMA IF EXISTS \"{$this->schema}\" CASCADE");
            }
            $this->conn->disconnect();
        }
        parent::tearDown();
    }

    public function test_j05_classic_ordering_reaper_dedup_after_commit_and_purge(): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);

        $hints = [];
        $driver = new ClassicOutboxDriver(
            schema: $this->schema,
            maxAttempts: 3,
            onWakeupHint: static function (string $eventId) use (&$hints, $conn): void {
                self::assertSame(0, $conn->transactionLevel());
                $hints[] = $eventId;
            },
        );
        $dispatcher = new ClassicOutboxDispatcher($driver);

        // 1. Rollback leaves 0 rows and fires no wakeup hint.
        $rolledBack = self::envelope('stream-rb', 1, ['n' => 0]);
        try {
            $conn->transaction(static function (Connection $tx) use ($driver, $rolledBack): never {
                $driver->publish($tx, $rolledBack);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }
        self::assertSame([], $hints);

        // 2. Publish two ordered events in stream-a and one independent event in stream-b.
        $eA1 = self::envelope('stream-a', 1, ['n' => 1]);
        $eA2 = self::envelope('stream-a', 2, ['n' => 2]);
        $eB1 = self::envelope('stream-b', 1, ['n' => 10]);

        $conn->transaction(static function (Connection $tx) use ($driver, $eA1, $eA2, $eB1): void {
            $driver->publish($tx, $eA1);
            $driver->publish($tx, $eA2);
            $driver->publish($tx, $eB1);
        });
        self::assertCount(3, $hints);

        // 3. Head-of-stream SKIP LOCKED: claims eA1 and eB1, NOT eA2.
        $claimed = $driver->claimNext($conn, 'worker-1', 10, 30);
        $ids = array_map(static fn (ClassicOutboxEvent $e): string => $e->eventId, $claimed);
        sort($ids);
        $expected = [$eA1->eventId, $eB1->eventId];
        sort($expected);
        self::assertSame($expected, $ids);

        // 4. Simulate expired lease on worker-1 for eA1; stale ack fails; reaper resets to pending.
        $conn->update(
            "UPDATE \"{$this->schema}\".sys_outbox_events SET lease_expires_at = pg_catalog.clock_timestamp() - interval '5 seconds' WHERE event_id = CAST(? AS uuid)",
            [$eA1->eventId],
        );
        self::assertFalse($driver->ack($conn, $eA1->eventId, 'worker-1'));
        self::assertSame(1, $driver->reapExpiredLeases($conn));

        // Ack eB1 cleanly.
        self::assertTrue($driver->ack($conn, $eB1->eventId, 'worker-1'));

        // 5. Wakeup hint dispatch processes eA1, deduplicates on pre-existing receipt.
        $handled = [];
        $res = $dispatcher->handleWakeupHint($conn, 'consumer-1', 'worker-2', static function (ClassicOutboxEvent $e) use (&$handled): void {
            $handled[] = $e->eventId;
        });
        self::assertSame(1, $res->claimedCount);
        self::assertSame(1, $res->sentCount);
        self::assertSame([$eA1->eventId], $handled);
        self::assertTrue($driver->hasReceipt($conn, 'consumer-1', $eA1->eventId));

        // Record receipt for eA2 ahead of time -> dispatcher skips handler and marks deduplicated.
        self::assertTrue($driver->recordReceipt($conn, 'consumer-1', $eA2->eventId));
        self::assertFalse($driver->recordReceipt($conn, 'consumer-1', $eA2->eventId));

        $res2 = $dispatcher->dispatchBatch($conn, 'consumer-1', 'worker-2', static function (ClassicOutboxEvent $e) use (&$handled): void {
            $handled[] = $e->eventId;
        });
        self::assertSame(1, $res2->deduplicatedCount);
        self::assertSame(0, $res2->sentCount);
        self::assertSame([$eA1->eventId], $handled);

        // 6. Retention purge deletes only aged sent rows.
        $conn->update(
            "UPDATE \"{$this->schema}\".sys_outbox_events SET processed_at = pg_catalog.clock_timestamp() - interval '2 days' WHERE event_id = CAST(? AS uuid)",
            [$eA1->eventId],
        );
        self::assertSame(1, $driver->purgeSent($conn, 86_400));
    }

    public function test_classic_outbox_dispatcher_scales_retry_backoff_with_attempt_count(): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);

        $driver = new ClassicOutboxDriver(schema: $this->schema, maxAttempts: 5);
        $dispatcher = new ClassicOutboxDispatcher($driver);
        $ev = self::envelope('stream-backoff', 1, ['n' => 1]);
        $conn->transaction(static function (Connection $tx) use ($driver, $ev): void {
            $driver->publish($tx, $ev);
        });

        $conn->update(
            "UPDATE \"{$this->schema}\".sys_outbox_events SET attempts = 4 WHERE event_id = CAST(? AS uuid)",
            [$ev->eventId],
        );

        $res = $dispatcher->dispatchBatch($conn, 'consumer-1', 'worker-b', static function (): never {
            throw new RuntimeException('boom');
        });
        self::assertSame(1, $res->failedCount);

        // Attempt 5: B = 2s * 2^4 = 32s, Equal Jitter [16s, 32s] -> strictly > 10s (attempt 1 would be <= 2s).
        $row = $conn->selectOne(
            "SELECT EXTRACT(EPOCH FROM (available_at - pg_catalog.clock_timestamp())) AS delay_secs FROM \"{$this->schema}\".sys_outbox_events WHERE event_id = CAST(? AS uuid)",
            [$ev->eventId],
        );
        self::assertInstanceOf(\stdClass::class, $row);
        self::assertIsNumeric($row->delay_secs);
        self::assertGreaterThan(10.0, (float) $row->delay_secs);
    }

    public function test_sql_outbox_append_relay_lease_and_mark_published_round_trip(): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);

        $expectedScope = new DataScope(
            deploymentId: '01950000-0000-7000-8000-000000000001',
            accountId: '01950000-0000-7000-8000-000000000010',
            workspaceId: '01950000-0000-7000-8000-000000000020',
            bindingId: '01950000-0000-7000-8000-000000000100',
            bindingGeneration: 7,
            accountIncarnation: '01950000-0000-7000-8000-000000000011',
            restoreEpoch: str_repeat('d', 64),
            principalKind: 'user',
            principalId: 'usr-42',
        );
        $now = new DateTimeImmutable('2026-12-31T02:03:04.123456Z', new DateTimeZone('UTC'));
        $seal = str_repeat('f', 64);
        $traceparent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01';
        $tracestate = 'vendor=roundtrip';

        $driver = new ClassicOutboxDriver(schema: $this->schema, maxAttempts: 3);
        $scopes = new ArrayDataScopeCodec;
        $contracts = new ArrayMessageContractRegistry([
            new MessageContract(
                name: 'order.placed',
                version: 2,
                class: MessageClass::IntegrationEvent,
                owner: 'flexcms/foundation',
                maxPiiClass: PiiClass::None,
                channel: 'orders',
            ),
        ]);
        $assertedCount = 0;
        $current = new class($expectedScope, $assertedCount) implements CurrentWorkScope
        {
            public function __construct(
                private readonly DataScope $expected,
                private int &$assertedCount,
            ) {}

            #[Override]
            public function assert(DataScope $scope, ?ConnectionInterface $connection = null): TenantContext
            {
                $this->assertedCount++;
                ClassicOutboxPg17Test::assertSame($this->expected->deploymentId, $scope->deploymentId);
                ClassicOutboxPg17Test::assertSame($this->expected->accountId, $scope->accountId);
                ClassicOutboxPg17Test::assertSame($this->expected->workspaceId, $scope->workspaceId);
                ClassicOutboxPg17Test::assertSame($this->expected->bindingId, $scope->bindingId);
                ClassicOutboxPg17Test::assertSame($this->expected->bindingGeneration, $scope->bindingGeneration);
                ClassicOutboxPg17Test::assertSame($this->expected->accountIncarnation, $scope->accountIncarnation);
                ClassicOutboxPg17Test::assertSame($this->expected->restoreEpoch, $scope->restoreEpoch);
                ClassicOutboxPg17Test::assertSame($this->expected->principalKind, $scope->principalKind);
                ClassicOutboxPg17Test::assertSame($this->expected->principalId, $scope->principalId);

                return new TenantContext(new AccountRef(
                    id: $scope->accountId,
                    slug: 'roundtrip',
                    status: 'active',
                    features: [],
                    limits: [],
                ));
            }
        };
        $issuer = new class($seal) implements StoredWorkIssuer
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
        $clock = new class($now) implements ClockInterface
        {
            public function __construct(private readonly DateTimeImmutable $now) {}

            #[Override]
            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };

        $outbox = new SqlOutbox(
            current: $current,
            issuer: $issuer,
            contracts: $contracts,
            scopes: $scopes,
            traces: $traces,
            publisher: $driver,
        );
        $relay = new SqlOutboxRelay(
            connection: $conn,
            clock: $clock,
            scopes: $scopes,
            current: $current,
            leaseSeconds: 30,
            maxAttempts: 3,
            backoffCapSeconds: 60,
            driver: $driver,
        );

        $message = new MessageEnvelope(
            messageId: 'opaque-roundtrip-1',
            source: 'urn:flex:orders',
            name: 'order.placed',
            contractVersion: 2,
            occurredAt: $now,
            scope: $expectedScope,
            payload: new MessagePayload(['order' => '42', 'ok' => true]),
            piiClass: PiiClass::None,
            subject: new RecordRef('cms.order', '42'),
            correlationId: 'corr-rt-1',
            causationId: 'cause-rt-1',
        );

        $previous = Container::getInstance();
        $app = new Application(dirname(__DIR__, 3));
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
                throw new LogicException('Not used in outbox round-trip test.');
            }
        });

        Container::setInstance($app);
        try {
            $conn->transaction(static function (Connection $tx) use ($outbox, $message): void {
                $outbox->append($tx, $message);
            });
        } finally {
            Container::setInstance($previous);
        }

        $leased = $relay->lease('relay-worker-1', 10);
        self::assertCount(1, $leased);
        $env = $leased[0]->envelope;

        self::assertSame($expectedScope->deploymentId, $env->scope->deploymentId);
        self::assertSame($expectedScope->accountId, $env->scope->accountId);
        self::assertSame($expectedScope->workspaceId, $env->scope->workspaceId);
        self::assertSame($expectedScope->bindingId, $env->scope->bindingId);
        self::assertSame($expectedScope->bindingGeneration, $env->scope->bindingGeneration);
        self::assertSame($expectedScope->accountIncarnation, $env->scope->accountIncarnation);
        self::assertSame($expectedScope->restoreEpoch, $env->scope->restoreEpoch);
        self::assertSame($expectedScope->principalKind, $env->scope->principalKind);
        self::assertSame($expectedScope->principalId, $env->scope->principalId);
        self::assertSame(['tracestate' => $tracestate, 'traceparent' => $traceparent], $env->metadata);
        self::assertSame($message->messageId, $env->messageId);
        self::assertSame($message->source, $env->source);
        self::assertSame($message->name, $env->name);
        self::assertSame($message->contractVersion, $env->contractVersion);
        self::assertSame($message->correlationId, $env->correlationId);
        self::assertSame($message->causationId, $env->causationId);
        self::assertSame($seal, $env->seal);
        self::assertSame($message->piiClass, $env->piiClass);
        self::assertSame($message->subjectData(), $env->subjectData());
        self::assertSame($now->format('Y-m-d\TH:i:s.u\Z'), $env->occurredAt->format('Y-m-d\TH:i:s.u\Z'));
        self::assertSame(['ok' => true, 'order' => '42'], json_decode($env->payload->encode(), true, flags: JSON_THROW_ON_ERROR));

        $relay->markPublished($leased[0]);
        self::assertSame(2, $assertedCount);

        $row = $conn->selectOne(
            "SELECT status, lease_owner FROM \"{$this->schema}\".sys_outbox_events WHERE event_id = CAST(? AS uuid)",
            [$leased[0]->rowId],
            false,
        );
        self::assertNotNull($row);
        /** @var array<string, mixed> $rowData */
        $rowData = is_array($row) ? $row : get_object_vars($row);
        self::assertSame('sent', $rowData['status']);
        self::assertNull($rowData['lease_owner']);
        self::assertSame([], $relay->lease('relay-worker-1', 10));

        // Events without `_messaging.scope` fall back safely to a synthetic DataScope.
        $rawEvent = self::envelope('raw-stream', 1, ['raw' => true]);
        $conn->transaction(static function (Connection $tx) use ($driver, $rawEvent): void {
            $driver->publish($tx, $rawEvent);
        });
        $fallbackLeased = $relay->lease('relay-worker-2', 10);
        self::assertCount(1, $fallbackLeased);
        self::assertSame($rawEvent->eventId, $fallbackLeased[0]->envelope->messageId);
        self::assertSame('service', $fallbackLeased[0]->envelope->scope->principalKind);
        self::assertSame('outbox-relay', $fallbackLeased[0]->envelope->scope->principalId);
    }

    /** @param array<string, mixed> $payload */
    private static function envelope(string $orderingKey, int $seq, array $payload): EventEnvelope
    {
        $canonical = (new JcsCanonicalizer)->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR));

        return new EventEnvelope(
            eventId: UuidV7::generate(),
            eventType: 'site.published',
            schemaVersion: 1,
            occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            producerCell: 'app',
            routingScope: 'intra_account',
            accountId: UuidV7::generate(),
            scopeId: null,
            originScopeType: 'account',
            originScopeId: 'acct-1',
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: $orderingKey,
            orderingSeq: $seq,
            revision: $seq,
            payloadSha256: JcsDigest::ofCanonical($canonical)->value,
            traceparent: null,
            causationId: null,
            correlationId: null,
            payload: $payload,
        );
    }
}
