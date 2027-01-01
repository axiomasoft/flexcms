<?php

declare(strict_types=1);

namespace Tests\Feature\Operations;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Idempotency\Data\IdempotencyAttempt;
use Flex\Operations\Idempotency\Data\IdempotencyScope;
use Flex\Operations\Idempotency\Internal\SqlIdempotencyStore;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestEnvironment;

final class IdempotencyDraft09Test extends TestCase
{
    private string $schemaName = '';

    private ?Connection $connection = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schemaName = 'p03_idem_'.bin2hex(random_bytes(4));

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $conn = $capsule->getConnection('pgsql');
        $conn->statement("CREATE SCHEMA {$this->schemaName}");
        $conn->statement("SET search_path TO {$this->schemaName}");
        $conn->statement(<<<'SQL'
            CREATE TABLE sys_api_idempotency (
                id               uuid PRIMARY KEY,
                tenant_id        uuid NOT NULL,
                scope_id         uuid NOT NULL,
                principal_key    varchar(191) COLLATE "C" NOT NULL,
                operation_id     varchar(255) COLLATE "C" NOT NULL,
                idempotency_key  varchar(255) COLLATE "C" NOT NULL,
                request_hash     char(64) NOT NULL,
                state            varchar(16) NOT NULL,
                http_status      smallint NULL,
                response_headers jsonb NOT NULL DEFAULT '{}'::jsonb,
                response_body    jsonb NULL,
                locked_until     timestamptz(6) NULL,
                expires_at       timestamptz(6) NULL,
                created_at       timestamptz(6) NOT NULL,
                updated_at       timestamptz(6) NOT NULL,
                CONSTRAINT sys_api_idempotency_state_ck CHECK (state IN ('in_progress', 'completed')),
                CONSTRAINT sys_api_idempotency_hash_ck CHECK (request_hash ~ '^[0-9a-f]{64}$')
            )
            SQL);
        $conn->statement(<<<'SQL'
            CREATE UNIQUE INDEX sys_api_idempotency_uq
                ON sys_api_idempotency (tenant_id, scope_id, principal_key, operation_id, idempotency_key)
            SQL);

        $this->connection = $conn;
    }

    protected function tearDown(): void
    {
        if ($this->connection instanceof Connection && $this->schemaName !== '') {
            $this->connection->statement('SET search_path TO public');
            $this->connection->statement("DROP SCHEMA IF EXISTS {$this->schemaName} CASCADE");
            $this->connection->disconnect();
        }
        parent::tearDown();
    }

    public function test_draft_09_lifecycle_missing_key_race_409_mismatch_422_and_replay_header(): void
    {
        $conn = $this->connection;
        self::assertInstanceOf(Connection::class, $conn);
        $store = new SqlIdempotencyStore($conn);

        $tenant = '01950000-0000-7000-8000-000000000010';
        $scope = '01950000-0000-7000-8000-000000000100';
        $principal = 'staff:01950000-0000-7000-8000-000000000001';
        $op = 'cms.page.create';

        // 1. Missing required key -> 400 missing_idempotency_key
        try {
            $store->claimDraft09($tenant, $scope, $principal, $op, null, ['title' => 'Hello']);
            self::fail('Expected 400 missing_idempotency_key.');
        } catch (ApiError $e) {
            self::assertSame(400, $e->status);
            self::assertSame(OperationsErrorCode::MissingIdempotencyKey->value, $e->errorCode);
        }

        // 2. First valid request acquires slot in_progress.
        $first = $store->claimDraft09($tenant, $scope, $principal, $op, 'idem-001', ['title' => 'Hello']);
        self::assertSame('acquired', $first['status']);

        // 3. Concurrent repeat while in_progress -> 409 idempotency_in_progress
        try {
            $store->claimDraft09($tenant, $scope, $principal, $op, 'idem-001', ['title' => 'Hello']);
            self::fail('Expected 409 idempotency_in_progress.');
        } catch (ApiError $e) {
            self::assertSame(409, $e->status);
            self::assertSame(OperationsErrorCode::IdempotencyInProgress->value, $e->errorCode);
        }

        // 4. Complete first request with HTTP 201.
        $store->completeDraft09($first['id'], 201, ['id' => 'page-1'], ['Content-Type' => 'application/json']);

        // 5. Exact replay after completion -> 201 + Idempotent-Replayed: true
        $replay = $store->claimDraft09($tenant, $scope, $principal, $op, 'idem-001', ['title' => 'Hello']);
        self::assertSame('replay', $replay['status']);
        self::assertSame(201, $replay['httpStatus']);
        self::assertSame('true', $replay['headers']['Idempotent-Replayed'] ?? null);
        self::assertSame(['id' => 'page-1'], $replay['body']);

        // 6. Repeat with same key and different payload -> 422 idempotency_payload_mismatch
        try {
            $store->claimDraft09($tenant, $scope, $principal, $op, 'idem-001', ['title' => 'Changed']);
            self::fail('Expected 422 idempotency_payload_mismatch.');
        } catch (ApiError $e) {
            self::assertSame(422, $e->status);
            self::assertSame(OperationsErrorCode::IdempotencyPayloadMismatch->value, $e->errorCode);
        }
    }

    public function test_begin_returns_in_progress_immediately_on_second_connection_and_prune_removes_expired_rows(): void
    {
        $connA = $this->connection;
        self::assertInstanceOf(Connection::class, $connA);

        $appB = new Application(dirname(__DIR__, 3));
        $capsuleB = new Capsule($appB);
        $capsuleB->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsuleB->setEventDispatcher(new Dispatcher($appB));
        $connB = $capsuleB->getConnection('pgsql');
        $connB->statement("SET search_path TO {$this->schemaName}");

        try {
            $dataScope = new DataScope(
                deploymentId: 'default',
                accountId: '01950000-0000-7000-8000-000000000010',
                workspaceId: '01950000-0000-7000-8000-000000000100',
                bindingId: 'default',
                bindingGeneration: 1,
                accountIncarnation: 'default',
                restoreEpoch: str_repeat('a', 64),
                principalKind: 'user',
                principalId: '01950000-0000-7000-8000-000000000001',
            );
            $idemScope = new IdempotencyScope(
                scope: $dataScope,
                clientId: 'client-1',
                apiMajor: 'v2',
                operationId: 'cms.page.create',
                retentionSeconds: IdempotencyPolicy::REQUIRED_JCS_7D->retentionSeconds(),
            );
            $fingerprint = hash('sha256', 'req-1');
            $contractHash = hash('sha256', 'contract-1');

            $storeA = new SqlIdempotencyStore($connA);
            $storeB = new SqlIdempotencyStore($connB);

            $connA->beginTransaction();
            try {
                $attemptA = $storeA->begin($idemScope, 'idem-lock-key', $fingerprint, $contractHash);
                self::assertSame(IdempotencyAttempt::Owner, $attemptA->disposition);

                $connB->beginTransaction();
                try {
                    $start = hrtime(true);
                    $attemptB = $storeB->begin($idemScope, 'idem-lock-key', $fingerprint, $contractHash);
                    $elapsedMs = (hrtime(true) - $start) / 1_000_000;
                    self::assertSame(IdempotencyAttempt::InProgress, $attemptB->disposition);
                    self::assertLessThan(500.0, $elapsedMs);
                } finally {
                    $connB->rollBack();
                }

                $storeA->fail($attemptA, '{"error":{"category":"validation","code":"validation_failed","details":{"field":"title"},"message":"bad","path":null,"retryable":false,"status":422},"kind":"error"}');
                $connA->commit();
            } catch (\Throwable $e) {
                if ($connA->transactionLevel() > 0) {
                    $connA->rollBack();
                }
                throw $e;
            }

            $storedRow = $connA->table('sys_api_idempotency')->where('idempotency_key', 'idem-lock-key')->first(['http_status']);
            self::assertNotNull($storedRow);
            self::assertSame(422, is_numeric($storedRow->http_status) ? (int) $storedRow->http_status : -1);

            self::assertSame(604_800, $connA->scalar(
                'SELECT EXTRACT(EPOCH FROM expires_at - updated_at)::int FROM sys_api_idempotency WHERE idempotency_key = ?',
                ['idem-lock-key'],
            ));

            $past = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-1 hour')->format('Y-m-d H:i:s.uP');
            $connA->table('sys_api_idempotency')->where('idempotency_key', 'idem-lock-key')->update(['expires_at' => $past]);
            self::assertSame(1, $storeA->prune(limit: 10));
            self::assertSame(0, $connA->table('sys_api_idempotency')->where('idempotency_key', 'idem-lock-key')->count());
        } finally {
            $connB->statement('SET search_path TO public');
            $connB->disconnect();
        }
    }
}
