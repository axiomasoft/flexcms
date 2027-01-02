<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Outbox;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Kernel\Retry\EqualJitterBackoff;
use Flex\Outbox\Classic\ClassicOutboxDispatcher;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Classic\ClassicOutboxSchema;
use Flex\Outbox\Support\ErrorRedactor;
use Flex\Outbox\Writer\OutboxIoInTransactionException;
use Flex\Outbox\Writer\OutboxTransactionRequiredException;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class OutboxSchemaAndStateMachineTest extends TestCase
{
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

    public function test_backoff_redactor_and_transaction_guards(): void
    {
        self::assertGreaterThan(0, EqualJitterBackoff::forDeliveryRetry(1));
        self::assertGreaterThan(0, EqualJitterBackoff::forOutOfOrderDeferral(1));

        $envelope = self::envelope();
        $redacted = ErrorRedactor::redact(new RuntimeException('Authorization: Bearer secret-token-value'));
        self::assertStringNotContainsString('secret-token-value', $redacted);

        $tx0 = self::createStub(ConnectionInterface::class);
        $tx0->method('transactionLevel')->willReturn(0);

        try {
            (new ClassicOutboxDriver)->publish($tx0, $envelope);
            self::fail('Expected OutboxTransactionRequiredException.');
        } catch (OutboxTransactionRequiredException) {
            self::addToAssertionCount(1);
        }

        $tx1 = self::createStub(ConnectionInterface::class);
        $tx1->method('transactionLevel')->willReturn(1);

        try {
            (new ClassicOutboxDispatcher(new ClassicOutboxDriver))->dispatchBatch($tx1, 'c1', 'w1', static function (): void {});
            self::fail('Expected OutboxIoInTransactionException.');
        } catch (OutboxIoInTransactionException) {
            self::addToAssertionCount(1);
        }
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
