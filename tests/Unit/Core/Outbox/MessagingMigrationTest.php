<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Outbox;

use DateTimeImmutable;
use DateTimeZone;
use Flex\CustomFields\Internal\OutboxSchemaFacts;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Data\MessagePayload;
use Flex\Foundation\Messaging\Enums\PiiClass;
use Flex\Foundation\Messaging\Laravel\MessagingRegistrar;
use Flex\Foundation\Messaging\Support\MessageEnvelopeMapper;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Outbox\Classic\ClassicOutboxDriver;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Outbox\Contracts\OutboxPublishReceipt;
use Flex\Outbox\Writer\PartitionedPgOutboxDriver;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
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
        $clock = new readonly class($now) implements ClockInterface
        {
            public function __construct(private DateTimeImmutable $now) {}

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
}
