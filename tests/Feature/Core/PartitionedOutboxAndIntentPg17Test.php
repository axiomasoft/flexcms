<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Outbox\Consumer\FencedConsumer;
use FlexCMS\Outbox\Consumer\WorkerLeaseManager;
use FlexCMS\Outbox\Contracts\ConsumedDelivery;
use FlexCMS\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCMS\Outbox\Contracts\RemoteCustodyRequest;
use FlexCMS\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexCMS\Outbox\Intent\CustodyCasConflictException;
use FlexCMS\Outbox\Intent\IntentRecord;
use FlexCMS\Outbox\Intent\IntentState;
use FlexCMS\Outbox\Intent\IntentWorker;
use FlexCMS\Outbox\Intent\RemoteCustodyEffectStore;
use FlexCMS\Outbox\Schema\OutboxRoleMap;
use FlexCMS\Outbox\Schema\OutboxSchemaConfig;
use FlexCMS\Outbox\Schema\SchemaDdlBuilder;
use FlexCMS\Outbox\Writer\OutboxWriter;
use FlexCMS\Outbox\Writer\PartitionedPgOutboxDriver;
use FlexCMS\Wire\Client\WireReceipt;
use FlexCMS\Wire\WireResult;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\Support\TestEnvironment;

final class PartitionedOutboxAndIntentPg17Test extends TestCase
{
    private string $schema = '';

    private ?Connection $conn = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'outbox_pg_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $this->conn = $capsule->getConnection('pgsql');
        $userRow = $this->conn->selectOne('SELECT session_user AS u');
        self::assertInstanceOf(stdClass::class, $userRow);
        self::assertIsString($userRow->u);
        $pgRole = $userRow->u;

        $sql = (new SchemaDdlBuilder)->buildInstallSql(
            config: new OutboxSchemaConfig(schema: $this->schema),
            roleMap: new OutboxRoleMap(
                roleToCellMap: [$pgRole => 'app'],
                publisherRoles: [$pgRole],
                workerRoles: [$pgRole],
                operatorRoles: [$pgRole],
            ),
            anchorUtc: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            daysBefore: 1,
            daysAhead: 2,
        );
        /** @var literal-string $sql */
        $this->conn->unprepared($sql);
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

    public function test_j05_partitioned_outbox_fenced_consumer_and_worker_leases(): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);

        $writer = new OutboxWriter(schema: $this->schema);
        $driver = new PartitionedPgOutboxDriver($writer);
        $envelope = $writer->buildEnvelope(
            eventId: UuidV7::generate(),
            eventType: 'content.published',
            producerCell: 'app',
            routingScope: 'cross_plane',
            accountId: UuidV7::generate(),
            scopeId: null,
            originScopeType: 'account',
            originScopeId: 'acct-1',
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: 'doc-1',
            orderingSeq: 1,
            revision: 1,
            traceparent: null,
            payload: ['doc' => 'home'],
        );

        $conn->transaction(static function (Connection $tx) use ($driver, $envelope): void {
            $driver->publish($tx, $envelope, ['search']);
        });

        $leaseMgr = new WorkerLeaseManager($this->schema);
        $lease = $leaseMgr->acquire($conn, 'consumer:search', 'w1', 30);
        self::assertNotNull($lease);
        self::assertTrue($leaseMgr->isFenceValid($conn, $lease));

        $received = [];
        $handler = new class($received) implements ConsumerHandlerInterface
        {
            /** @param list<string> $received */
            public function __construct(public array &$received) {}

            public function consumerName(): string
            {
                return 'search';
            }

            public function handle(ConsumedDelivery $delivery): void
            {
                $this->received[] = $delivery->eventId;
            }
        };

        $consumer = new FencedConsumer(schema: $this->schema);
        $res = $consumer->consumeBatch($conn, $handler, 'w1', 10, $lease);
        self::assertSame(1, $res->ackedCount);
        self::assertSame([$envelope->eventId], $received);

        $evRow = $conn->selectOne("SELECT published_at FROM \"{$this->schema}\".events WHERE event_id = CAST(? AS uuid)", [$envelope->eventId]);
        self::assertInstanceOf(stdClass::class, $evRow);
        self::assertNotNull($evRow->published_at);

        self::assertTrue($leaseMgr->release($conn, $lease));
    }

    public function test_intent_worker_lease_epoch_uncertain_reconcile_and_effects_store(): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);

        $transport = new class implements RemoteCustodyTransportInterface
        {
            public bool $shouldFail = true;

            /** @var list<string> */
            public array $seenOperationIds = [];

            public function dispatch(RemoteCustodyRequest $request): WireReceipt
            {
                $this->seenOperationIds[] = $request->operationId;
                if ($this->shouldFail) {
                    throw new RuntimeException('simulated network timeout');
                }

                return new WireReceipt(
                    $request->operationId,
                    new JcsDigest($request->inputDigest),
                    WireResult::applied((object) ['ok' => true], 200, 1)->asReplay(),
                );
            }
        };

        $worker = new IntentWorker($transport, schema: $this->schema);
        $accountId = UuidV7::generate();
        $effectId = UuidV7::generate();
        $enqueued = $worker->enqueue($conn, $accountId, null, 'remote.charge', 'idem-intent-1', ['amount' => 42], effectId: $effectId);

        self::assertSame(IntentState::Pending, $enqueued->state);
        self::assertSame($effectId, $enqueued->effectId);
        self::assertSame(0, $enqueued->leaseEpoch);

        // 1. Timeout leaves intent strictly in 'uncertain' (never 'pending').
        $pass1 = $worker->processPending($conn);
        self::assertSame(1, $pass1->claimedCount);
        self::assertSame(1, $pass1->uncertainCount);

        $row = $conn->selectOne("SELECT state, lease_epoch, effect_id FROM \"{$this->schema}\".integration_intents WHERE id = CAST(? AS uuid)", [$enqueued->id]);
        self::assertInstanceOf(stdClass::class, $row);
        self::assertSame('uncertain', $row->state);
        self::assertIsNumeric($row->lease_epoch);
        self::assertSame(1, (int) $row->lease_epoch);
        self::assertSame($effectId, $row->effect_id);

        // 2. Expired submitting intent moves strictly to 'uncertain' via reaper.
        $submittingIntent = $worker->enqueue($conn, $accountId, null, 'remote.charge', 'idem-intent-stale', ['amount' => 9]);
        $conn->update(
            "UPDATE \"{$this->schema}\".integration_intents SET state = 'submitting', lease_token = pg_catalog.gen_random_uuid(), lease_epoch = 1, lease_expires_at = pg_catalog.clock_timestamp() - interval '10 seconds' WHERE id = CAST(? AS uuid)",
            [$submittingIntent->id],
        );
        self::assertSame(1, $worker->expireStaleSubmitting($conn));

        // 3. Stale lease_epoch CAS guard (S06) updates 0 rows.
        $staleOkRow = $conn->selectOne(
            "SELECT \"{$this->schema}\".transition_intent_v1(CAST(? AS uuid), 'uncertain', pg_catalog.gen_random_uuid(), 0, 'completed') AS ok",
            [$enqueued->id],
            false,
        );
        self::assertInstanceOf(stdClass::class, $staleOkRow);
        self::assertFalse((bool) $staleOkRow->ok);

        // 4. Reconcile uncertain using original operation_id transitions to 'completed'.
        $transport->shouldFail = false;
        $reconciled = $worker->reconcileUncertain($conn, limit: 1);
        self::assertSame(1, $reconciled->completedCount);
        self::assertSame($enqueued->operationId, $transport->seenOperationIds[0]);
        self::assertSame($enqueued->operationId, $transport->seenOperationIds[1]);

        // 5. RemoteCustodyEffectStore 3-phase flow on `effects`.
        $effectStore = new RemoteCustodyEffectStore(schema: $this->schema);
        $effectRes = $effectStore->executeThreePhase(
            db: $conn,
            transport: $transport,
            accountId: $accountId,
            scopeId: null,
            effectKind: 'billing.sync',
            idempotencyKey: 'idem-eff-1',
            payload: ['plan' => 'pro'],
        );
        self::assertSame('completed', $effectRes['finalize']->currentStatus);
        self::assertTrue($effectRes['finalize']->applied);

        $replayRes = $effectStore->executeThreePhase(
            db: $conn,
            transport: $transport,
            accountId: $accountId,
            scopeId: null,
            effectKind: 'billing.sync',
            idempotencyKey: 'idem-eff-1',
            payload: ['plan' => 'pro'],
        );
        self::assertTrue($replayRes['finalize']->alreadyFinalized);

        // Guard unused class imports
        self::assertTrue(class_exists(IntentRecord::class));
        self::assertTrue(class_exists(CustodyCasConflictException::class));
    }
}
