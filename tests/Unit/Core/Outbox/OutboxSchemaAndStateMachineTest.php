<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Outbox;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Outbox\Classic\ClassicDispatchResult;
use FlexCMS\Outbox\Classic\ClassicOutboxDispatcher;
use FlexCMS\Outbox\Classic\ClassicOutboxDriver;
use FlexCMS\Outbox\Classic\ClassicOutboxSchema;
use FlexCMS\Outbox\Consumer\EqualJitterBackoff;
use FlexCMS\Outbox\Consumer\FencedConsumer;
use FlexCMS\Outbox\Contracts\OutboxPublishReceipt;
use FlexCMS\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexCMS\Outbox\DirtySet\DirtySetKeySchema;
use FlexCMS\Outbox\Intent\IntentBatchResult;
use FlexCMS\Outbox\Intent\IntentState;
use FlexCMS\Outbox\Intent\IntentWorker;
use FlexCMS\Outbox\Intent\InvalidIntentTransitionException;
use FlexCMS\Outbox\Intent\RemoteCustodyEffectStore;
use FlexCMS\Outbox\Schema\OutboxRoleMap;
use FlexCMS\Outbox\Schema\OutboxSchemaConfig;
use FlexCMS\Outbox\Schema\SchemaDdlBuilder;
use FlexCMS\Outbox\Support\ErrorRedactor;
use FlexCMS\Outbox\Transport\Nats64ShardSubjectRouter;
use FlexCMS\Outbox\Writer\OutboxIoInTransactionException;
use FlexCMS\Outbox\Writer\OutboxTransactionRequiredException;
use FlexCMS\Outbox\Writer\OutboxWriter;
use FlexCMS\Outbox\Writer\PartitionedPgOutboxDriver;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OutboxSchemaAndStateMachineTest extends TestCase
{
    public function test_partitioned_schema_ddl_is_pg17_compatible_and_uses_lease_epoch(): void
    {
        $sql = (new SchemaDdlBuilder)->buildInstallSql(
            config: new OutboxSchemaConfig(schema: 'integration'),
            roleMap: new OutboxRoleMap(
                roleToCellMap: ['app_role' => 'app'],
                publisherRoles: ['app_role'],
                workerRoles: ['worker_role'],
                operatorRoles: ['ops_role'],
                ownerRole: 'owner_role',
            ),
            anchorUtc: new DateTimeImmutable('2026-12-30T00:00:00Z'),
            daysBefore: 1,
            daysAhead: 1,
        );

        self::assertStringNotContainsString('uuidv7(', $sql);
        self::assertStringNotContainsString('DO SELECT', $sql);
        self::assertStringNotContainsString('WITH (OLD', $sql);
        self::assertStringContainsString('pg_catalog.gen_random_uuid()', $sql);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "integration".integration_intents', $sql);
        self::assertStringContainsString('effect_id uuid NOT NULL UNIQUE', $sql);
        self::assertStringContainsString('lease_epoch bigint NOT NULL DEFAULT 0 CHECK (lease_epoch >= 0)', $sql);
        self::assertStringContainsString("'submitting'", $sql);
        self::assertStringContainsString('SET search_path = pg_catalog, "integration", pg_temp', $sql);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "integration".effects', $sql);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "integration".worker_leases', $sql);
        self::assertStringContainsString('p_lease_epoch bigint', $sql);
    }

    public function test_classic_schema_ddl_contains_ordering_lease_reaper_and_receipts(): void
    {
        $sql = (new ClassicOutboxSchema)->buildSql('public');

        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "public".sys_outbox_events', $sql);
        self::assertStringContainsString('ordering_key', $sql);
        self::assertStringContainsString('seq              bigint GENERATED ALWAYS AS IDENTITY', $sql);
        self::assertStringContainsString('lease_owner', $sql);
        self::assertStringContainsString('lease_expires_at', $sql);
        self::assertStringContainsString('sys_outbox_events_pending_ix', $sql);
        self::assertStringContainsString('sys_outbox_events_reaper_ix', $sql);
        self::assertStringContainsString('sys_outbox_events_purge_ix', $sql);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "public".sys_outbox_receipts', $sql);
    }

    public function test_intent_state_forbids_submitting_or_uncertain_back_to_pending(): void
    {
        self::assertCount(9, IntentState::cases());
        self::assertTrue(IntentState::Pending->canTransitionTo(IntentState::Submitting));
        self::assertTrue(IntentState::Submitting->canTransitionTo(IntentState::Uncertain));
        self::assertTrue(IntentState::Uncertain->canTransitionTo(IntentState::Completed));
        self::assertFalse(IntentState::Submitting->canTransitionTo(IntentState::Pending));
        self::assertFalse(IntentState::Uncertain->canTransitionTo(IntentState::Pending));

        $this->expectException(InvalidIntentTransitionException::class);
        IntentState::Submitting->assertTransitionAllowed(IntentState::Pending);
    }

    public function test_backoff_sharding_redactor_and_transaction_guards(): void
    {
        self::assertSame(12, FencedConsumer::MAX_ATTEMPTS);
        self::assertGreaterThan(0, EqualJitterBackoff::forDeliveryRetry(1));
        self::assertGreaterThan(0, EqualJitterBackoff::forOutOfOrderDeferral(1));

        $keys = new DirtySetKeySchema;
        self::assertNotEmpty($keys->dirtyKey(0));

        $envelope = self::envelope();
        $router = new Nats64ShardSubjectRouter('EVT', 'flex.events');
        $routed = $router->route($envelope, 1_700_000_000_000);
        self::assertStringStartsWith('flex.events.', $routed->subject);

        $redacted = ErrorRedactor::redact(new RuntimeException('Authorization: Bearer secret-token-value'));
        self::assertStringNotContainsString('secret-token-value', $redacted);

        $tx0 = $this->createStub(ConnectionInterface::class);
        $tx0->method('transactionLevel')->willReturn(0);

        $caughtTxRequired = 0;
        foreach ([
            static fn (): OutboxPublishReceipt => (new ClassicOutboxDriver)->publish($tx0, $envelope),
            static fn (): OutboxPublishReceipt => (new OutboxWriter)->write($tx0, $envelope),
            static fn (): OutboxPublishReceipt => (new PartitionedPgOutboxDriver(new OutboxWriter))->publish($tx0, $envelope),
        ] as $call) {
            try {
                $call();
                self::fail('Expected OutboxTransactionRequiredException.');
            } catch (OutboxTransactionRequiredException) {
                $caughtTxRequired++;
            }
        }
        self::assertSame(3, $caughtTxRequired);

        $tx1 = $this->createStub(ConnectionInterface::class);
        $tx1->method('transactionLevel')->willReturn(1);
        $transport = $this->createStub(RemoteCustodyTransportInterface::class);

        $caughtIoInTx = 0;
        foreach ([
            static fn (): ClassicDispatchResult => (new ClassicOutboxDispatcher(new ClassicOutboxDriver))->dispatchBatch($tx1, 'c1', 'w1', static function (): void {}),
            static fn (): IntentBatchResult => (new IntentWorker($transport))->processPending($tx1),
            static fn (): array => (new RemoteCustodyEffectStore)->executeThreePhase($tx1, $transport, UuidV7::generate(), null, 'k', 'idem', []),
        ] as $call) {
            try {
                $call();
                self::fail('Expected OutboxIoInTransactionException.');
            } catch (OutboxIoInTransactionException) {
                $caughtIoInTx++;
            }
        }
        self::assertSame(3, $caughtIoInTx);
    }

    private static function envelope(): EventEnvelope
    {
        $payload = ['hello' => 'world'];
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
            orderingKey: 'stream-1',
            orderingSeq: 1,
            revision: 1,
            payloadSha256: JcsDigest::ofCanonical($canonical)->value,
            traceparent: null,
            causationId: null,
            correlationId: null,
            payload: $payload,
        );
    }
}
