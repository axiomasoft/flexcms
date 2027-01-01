<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Foundation\Audit\Contracts\AuditLogger;
use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\ProviderEffectLedger;
use Flex\Foundation\Context\Contracts\ProviderEffectRecovery;
use Flex\Foundation\Context\Contracts\StoredWorkIssuer;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\AdmissionTicket;
use Flex\Foundation\Context\Data\ProviderAttempt;
use Flex\Foundation\Context\Data\ProviderEffectRef;
use Flex\Foundation\Context\Data\ProviderEffectStatus;
use Flex\Foundation\Context\Data\ProviderObservation;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Data\Contracts\DataScopeCodec;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Contracts\ReferenceAdmission;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Flex\Foundation\Messaging\Data\MessageContract;
use Flex\Foundation\Messaging\Data\MessageEnvelope;
use Flex\Foundation\Messaging\Enums\MessageClass;
use Flex\Foundation\Messaging\Enums\PiiClass;
use Flex\Foundation\Messaging\Internal\ArrayMessageContractRegistry;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Pagination\Contracts\CursorKeyring;
use Flex\Operations\Pagination\Internal\SignedCursorCodec;
use Flex\Operations\Validation\Laravel\JsonCanonical;
use Flex\Webhooks\Contracts\WebhookEgressPolicy;
use Flex\Webhooks\Contracts\WebhookPayloadProjector;
use Flex\Webhooks\Data\WebhookDelivery;
use Flex\Webhooks\Data\WebhookDestination;
use Flex\Webhooks\Data\WebhookOptions;
use Flex\Webhooks\Data\WebhookSubscription;
use Flex\Webhooks\Data\WebhookTopic;
use Flex\Webhooks\Internal\SqlWebhookDeliveryStore;
use Flex\Webhooks\Internal\SqlWebhookSubscriptionStore;
use Flex\Webhooks\Internal\WebhookDeliveryScope;
use Flex\Webhooks\Internal\WebhookManagement;
use Flex\Webhooks\Internal\WebhookReplay;
use Flex\Webhooks\Internal\WebhookRetention;
use Flex\Webhooks\Internal\WebhookRetryPolicy;
use Flex\Webhooks\Internal\WebhookTopicCatalogue;
use Illuminate\Container\Container;
use Illuminate\Contracts\Container\Container as ContainerContract;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Tests\Support\TestEnvironment;

final class WebhooksHardeningPg17Test extends TestCase
{
    private string $schema = '';

    private ?Connection $conn = null;

    private ?ContainerContract $previousContainer = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'p08_wh_'.bin2hex(random_bytes(4));
        $this->previousContainer = Container::getInstance();

        $app = new Application(dirname(__DIR__, 3));
        $app->instance(ReferenceAdmission::class, new class implements ReferenceAdmission
        {
            public function enlist(DataScope $scope, ConnectionInterface $connection, ModuleRef $target, ModuleRef ...$also): void {}

            public function reserve(DataScope $scope, ProviderAttempt $attempt, ModuleRef $target, ModuleRef ...$also): AdmissionTicket
            {
                throw new \RuntimeException('Not used.');
            }
        });
        Container::setInstance($app);
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'default');
        $capsule->getDatabaseManager()->setDefaultConnection('pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();
        $app->instance('db', $capsule->getDatabaseManager());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);

        $conn = $capsule->getConnection('pgsql');
        $conn->statement("CREATE SCHEMA \"{$this->schema}\"");
        $conn->statement("SET search_path TO \"{$this->schema}\"");

        $dir = dirname(__DIR__, 3).'/core/webhooks/database/migrations/tenant';
        foreach ([
            '2026_10_01_060010_create_sys_api_webhook_subscriptions.php',
            '2026_10_01_060020_create_sys_api_webhook_deliveries.php',
            '2026_10_01_060030_create_sys_api_webhook_attempts.php',
            '2026_12_31_060040_scope_sys_api_webhook_subscriptions.php',
        ] as $file) {
            $migration = require $dir.'/'.$file;
            if (is_object($migration) && method_exists($migration, 'up')) {
                $migration->up();
            }
        }

        $this->conn = $conn;
    }

    protected function tearDown(): void
    {
        if ($this->conn instanceof Connection) {
            $this->conn->statement('SET search_path TO public');
            if ($this->schema !== '') {
                $this->conn->statement("DROP SCHEMA IF EXISTS \"{$this->schema}\" CASCADE");
            }
            $this->conn->disconnect();
        }
        if ($this->previousContainer instanceof ContainerContract) {
            Container::setInstance($this->previousContainer);
        }
        parent::tearDown();
    }

    public function test_subscription_workspace_isolation_and_active_only_cap(): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);

        $now = new DateTimeImmutable('2026-12-31T12:00:00Z', new DateTimeZone('UTC'));
        $clock = $this->makeClock($now);
        $scopeA = $this->makeScope('01950000-0000-7000-8000-000000000010', '01950000-0000-7000-8000-0000000000a1');
        $scopeB = $this->makeScope('01950000-0000-7000-8000-000000000010', '01950000-0000-7000-8000-0000000000b2');

        $contracts = new ArrayMessageContractRegistry([
            new MessageContract(
                name: 'order.created',
                version: 1,
                class: MessageClass::IntegrationEvent,
                owner: 'flexcms/orders',
                maxPiiClass: PiiClass::None,
                channel: 'orders',
            ),
        ]);
        $projector = new class implements WebhookPayloadProjector
        {
            public function project(MessageEnvelope $message, WebhookTopic $topic): array
            {
                return ['id' => '1'];
            }
        };
        $schema = ['id' => 'string'];
        $topic = new WebhookTopic(
            name: 'order.created',
            version: 1,
            major: 'v2',
            schema: $schema,
            schemaHash: hash('sha256', JsonCanonical::encode($schema)),
            piiClass: 'none',
            projectorService: 'orders.projector',
        );
        $catalogue = new WebhookTopicCatalogue($contracts, [$topic], ['orders.projector' => $projector]);
        $egress = new class implements WebhookEgressPolicy
        {
            public function allows(DataScope $scope, WebhookDestination $destination): bool
            {
                return true;
            }
        };
        $store = new SqlWebhookSubscriptionStore($conn, $this->makeCurrent($scopeA->accountId), $catalogue, $clock, $egress);

        $subA = new WebhookSubscription(
            id: 'sub-a-1',
            revision: 0,
            major: 'v2',
            topic: 'order.created',
            topicVersion: 1,
            endpointUrl: 'https://example.test/hook-a',
            status: 'active',
            maxPiiClass: 'none',
            keyRefs: ['primary'],
            createdAt: $now,
            updatedAt: $now,
        );

        $createdA = $store->create($scopeA, $subA, sensitiveAbility: false, policyAllows: true);
        self::assertSame('sub-a-1', $createdA->id);

        // Workspace B cannot see or disable Workspace A's subscription.
        self::assertNull($store->find($scopeB, 'sub-a-1'));
        try {
            $store->disable($scopeB, 'sub-a-1', 0);
            self::fail('Expected 404 when disabling another workspace subscription.');
        } catch (ApiError $e) {
            self::assertSame(404, $e->status);
        }

        // Fill up to 100 active subscriptions in scope A, disable one, then create #101 -> succeeds.
        for ($i = 2; $i <= 100; $i++) {
            $conn->table('sys_api_webhook_subscriptions')->insert([
                ...WebhookDeliveryScope::logical($scopeA),
                'id' => "sub-a-{$i}",
                'revision' => 0,
                'major' => 'v2',
                'topic' => 'order.created',
                'topic_version' => 1,
                'endpoint_url' => 'https://example.test/hook',
                'status' => 'active',
                'max_pii_class' => 'none',
                'key_refs' => JsonCanonical::encode(['primary']),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $store->disable($scopeA, 'sub-a-1', 0);

        $sub101 = new WebhookSubscription(
            id: 'sub-a-101',
            revision: 0,
            major: 'v2',
            topic: 'order.created',
            topicVersion: 1,
            endpointUrl: 'https://example.test/hook-101',
            status: 'active',
            maxPiiClass: 'none',
            keyRefs: ['primary'],
            createdAt: $now,
            updatedAt: $now,
        );
        self::assertSame('sub-a-101', $store->create($scopeA, $sub101, sensitiveAbility: false, policyAllows: true)->id);
    }

    public function test_history_and_range_replay_keep_separate_signed_cursors_for_deliveries_created_together(): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);
        $now = new DateTimeImmutable('2026-12-31T12:00:00Z');
        $scope = $this->makeScope('01950000-0000-7000-8000-000000000020', '01950000-0000-7000-8000-0000000000c3');
        foreach (['b', 'a'] as $id) {
            $conn->table('sys_api_webhook_deliveries')->insert([
                ...WebhookDeliveryScope::logical($scope),
                ...WebhookDeliveryScope::fence($scope),
                'id' => $id, 'subscription_id' => 'sub', 'subscription_revision' => 0,
                'event_id' => $id, 'event_source' => 'urn:test', 'replay_id' => 'original',
                'effect_key' => hash('sha256', $id), 'scope_seal' => str_repeat('a', 64),
                'topic' => 'order.created', 'topic_version' => 1, 'major' => 'v2',
                'endpoint_snapshot' => 'https://example.test/hook', 'scope' => '{}',
                'body' => '{}', 'body_hash' => hash('sha256', '{}'),
                'status' => 'pending', 'attempt' => 0, 'replay_count' => 0,
                'next_attempt_at' => $now, 'created_at' => $now, 'expires_at' => $now->modify('+7 days'),
            ]);
        }

        $keys = self::createStub(CursorKeyring::class);
        $keys->method('currentKeyId')->willReturn('test');
        $keys->method('verifyingSecret')->willReturn(str_repeat('k', 32));
        $keys->method('ttlSeconds')->willReturn(300);
        $clock = $this->makeClock($now);
        $codec = new SignedCursorCodec($clock, $keys);
        $current = $this->makeCurrent($scope->accountId);
        $history = new WebhookManagement($conn, $current, $codec);
        $replay = new WebhookReplay(
            $conn, $current, new WebhookTopicCatalogue(new ArrayMessageContractRegistry([]), [], []), $clock, $codec,
            self::createStub(AuditLogger::class), self::createStub(StoredWorkIssuer::class), self::createStub(DataScopeCodec::class),
        );
        $range = static fn (?string $cursor): array => $replay->range($scope, 'client', 'sub', $now->modify('-1 hour'), $now->modify('+1 hour'), 1, $cursor, 'retry');

        $page = $history->deliveries($scope, 'client', limit: 1);
        self::assertSame(['a'], array_column($page['items'], 'id'));
        self::assertNotNull($page['next']);
        $last = $history->deliveries($scope, 'client', cursor: $page['next'], limit: 1);
        self::assertSame(['b'], array_column($last['items'], 'id'));
        self::assertNull($last['next']);
        $first = $range(null);
        self::assertSame(['a'], $first['selected']);
        self::assertSame(1, $first['conflicts']);
        self::assertNotNull($first['next']);
        self::assertSame(['selected' => ['b'], 'requeued' => 0, 'skipped' => [], 'conflicts' => 1, 'next' => null], $range($first['next']));

        try {
            $history->deliveries($scope, 'other-client', cursor: $page['next']);
            self::fail('History cursor accepted a different client.');
        } catch (ApiError $exception) {
            self::assertSame(OperationsErrorCode::CursorInvalid->value, $exception->errorCode);
        }
        try {
            $range($page['next']);
            self::fail('Range replay accepted a history cursor.');
        } catch (ApiError $exception) {
            self::assertSame(OperationsErrorCode::OrderingVersionUnsupported->value, $exception->errorCode);
        }
    }

    public function test_retention_prunes_past_first_100_tombstones_and_start_sending_extends_lease(): void
    {
        $conn = $this->conn;
        self::assertInstanceOf(Connection::class, $conn);

        $now = new DateTimeImmutable('2026-12-31T12:00:00Z', new DateTimeZone('UTC'));
        $old = $now->modify('-40 days');
        $scope = $this->makeScope('01950000-0000-7000-8000-000000000020', '01950000-0000-7000-8000-0000000000c3');

        $conn->table('sys_api_webhook_subscriptions')->insert([
            ...WebhookDeliveryScope::logical($scope),
            'id' => 'sub-ret',
            'revision' => 0,
            'major' => 'v2',
            'topic' => 'order.created',
            'topic_version' => 1,
            'endpoint_url' => 'https://example.test/hook',
            'status' => 'active',
            'max_pii_class' => 'none',
            'key_refs' => JsonCanonical::encode(['primary']),
            'created_at' => $old,
            'updated_at' => $old,
        ]);

        // Seed 150 old succeeded deliveries each with 1 attempt.
        for ($i = 1; $i <= 150; $i++) {
            $id = sprintf('del-%04d', $i);
            $conn->table('sys_api_webhook_deliveries')->insert([
                ...WebhookDeliveryScope::logical($scope),
                ...WebhookDeliveryScope::fence($scope),
                'id' => $id,
                'subscription_id' => 'sub-ret',
                'subscription_revision' => 0,
                'event_id' => "ev-{$i}",
                'event_source' => 'urn:test',
                'replay_id' => 'original',
                'effect_key' => hash('sha256', "eff-{$i}"),
                'scope_seal' => str_repeat('a', 64),
                'topic' => 'order.created',
                'topic_version' => 1,
                'major' => 'v2',
                'endpoint_snapshot' => 'https://example.test/hook',
                'scope' => '{}',
                'body' => '{"ok":true}',
                'body_hash' => hash('sha256', '{"ok":true}'),
                'status' => 'succeeded',
                'attempt' => 1,
                'replay_count' => 0,
                'next_attempt_at' => $old,
                'created_at' => $old,
                'finished_at' => $old,
                'expires_at' => $old->modify('+7 days'),
            ]);
            $conn->table('sys_api_webhook_attempts')->insert([
                'id' => hash('sha256', "{$id}|1"),
                'delivery_id' => $id,
                'attempt' => 1,
                'lease_owner' => 'w-1',
                'started_at' => $old,
                'finished_at' => $old,
                'outcome' => 'succeeded',
                'duration_ms' => 10,
                'http_status' => 200,
                'error_code' => null,
            ]);
        }

        $ledger = new class implements ProviderEffectLedger
        {
            public function reserve(DataScope $scope, ProviderAttempt $attempt): AdmissionTicket
            {
                throw new \RuntimeException('Not used.');
            }

            public function inspect(ProviderEffectRef $effect): ?ProviderEffectStatus
            {
                return null;
            }

            public function observe(AdmissionTicket $ticket, ProviderObservation $observation): void {}
        };
        $retention = new WebhookRetention($conn, $this->makeCurrent($scope->accountId), $this->makeClock($now), static fn (): ProviderEffectLedger => $ledger);

        $pass1 = $retention->prune($scope, limit: 100);
        $pass2 = $retention->prune($scope, limit: 100);

        self::assertSame(100, $pass1['attempts']);
        self::assertSame(50, $pass2['attempts']);
        self::assertSame(0, $conn->table('sys_api_webhook_attempts')->count());
        self::assertSame(150, $pass1['bodies'] + $pass2['bodies']);

        // R4-F5: startSending extends lease_until by leaseSeconds.
        $claimToken = (string) Str::uuid7();
        $nearExpiry = $now->modify('+2 seconds');
        $conn->table('sys_api_webhook_deliveries')->insert([
            ...WebhookDeliveryScope::logical($scope),
            ...WebhookDeliveryScope::fence($scope),
            'id' => 'del-send-1',
            'subscription_id' => 'sub-ret',
            'subscription_revision' => 0,
            'event_id' => 'ev-send-1',
            'event_source' => 'urn:test',
            'replay_id' => 'original',
            'effect_key' => hash('sha256', 'eff-send-1'),
            'scope_seal' => str_repeat('a', 64),
            'claim_token' => $claimToken,
            'lease_owner' => 'w-1',
            'lease_until' => $nearExpiry,
            'topic' => 'order.created',
            'topic_version' => 1,
            'major' => 'v2',
            'endpoint_snapshot' => 'https://example.test/hook',
            'scope' => '{}',
            'body' => '{"ok":true}',
            'body_hash' => hash('sha256', '{"ok":true}'),
            'status' => 'claimed',
            'attempt' => 1,
            'replay_count' => 0,
            'next_attempt_at' => $now,
            'created_at' => $now,
            'expires_at' => $now->modify('+7 days'),
        ]);

        $delivery = new WebhookDelivery(
            id: 'del-send-1',
            subscriptionId: 'sub-ret',
            subscriptionRevision: 0,
            eventId: 'ev-send-1',
            topic: 'order.created',
            topicVersion: 1,
            major: 'v2',
            endpointSnapshot: 'https://example.test/hook',
            scope: [],
            body: '{"ok":true}',
            bodyHash: hash('sha256', '{"ok":true}'),
            status: 'claimed',
            attempt: 1,
            replayCount: 0,
            leaseOwner: 'w-1',
            leaseUntil: $nearExpiry,
            nextAttemptAt: $now,
            createdAt: $now,
            finishedAt: null,
            expiresAt: $now->modify('+7 days'),
            lastError: null,
            effectKey: hash('sha256', 'eff-send-1'),
            scopeSeal: str_repeat('a', 64),
            claimToken: $claimToken,
            eventSource: 'urn:test',
            replayId: 'original',
        );
        $options = new WebhookOptions(
            deliveryEnabled: true,
            workerReady: true,
            leaseSeconds: 30,
            bodyRetentionSeconds: 604_800,
            historyRetentionSeconds: 2_592_000,
            replayHorizonSeconds: 604_800,
            organizationDeniedCidrs: [],
            topics: [],
            projectors: [],
            maxAttempts: 5,
            retryHorizonSeconds: 86_400,
        );
        $deliveryStore = new SqlWebhookDeliveryStore(
            connection: $conn,
            contexts: $this->makeCurrent($scope->accountId),
            clock: $this->makeClock($now),
            retry: new WebhookRetryPolicy($options),
            receiptRecovery: static fn (): ProviderEffectRecovery => throw new \RuntimeException('Not used.'),
            leaseSeconds: 30,
        );

        self::assertTrue($deliveryStore->startSending($scope, $delivery, (string) Str::uuid7()));
        $updated = $conn->table('sys_api_webhook_deliveries')->where('id', 'del-send-1')->first(['lease_until']);
        self::assertNotNull($updated);
        self::assertIsString($updated->lease_until);
        self::assertGreaterThan($now->modify('+20 seconds')->getTimestamp(), (new DateTimeImmutable($updated->lease_until))->getTimestamp());
    }

    private function makeScope(string $accountId, string $workspaceId): DataScope
    {
        return new DataScope(
            deploymentId: 'default',
            accountId: $accountId,
            workspaceId: $workspaceId,
            bindingId: 'default',
            bindingGeneration: 1,
            accountIncarnation: 'default',
            restoreEpoch: str_repeat('a', 64),
            principalKind: 'user',
            principalId: 'usr-1',
        );
    }

    private function makeClock(DateTimeImmutable $now): ClockInterface
    {
        return new readonly class($now) implements ClockInterface
        {
            public function __construct(private DateTimeImmutable $now) {}

            public function now(): DateTimeImmutable
            {
                return $this->now;
            }
        };
    }

    private function makeCurrent(string $accountId): CurrentWorkScope
    {
        $tenant = new TenantContext(new AccountRef($accountId, 'default', 'active', [], []), boxed: true);

        return new readonly class($tenant) implements CurrentWorkScope
        {
            public function __construct(private TenantContext $tenant) {}

            public function assert(DataScope $scope, ?ConnectionInterface $connection = null): TenantContext
            {
                return $this->tenant;
            }
        };
    }
}
