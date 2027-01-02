<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Outbox\Classic\ClassicOutboxDispatcher;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Flex\Outbox\Classic\ClassicOutboxSchema;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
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
