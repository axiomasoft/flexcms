<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCMS\Wire\Client\WireDeadlineBudget;
use FlexCMS\Wire\Server\WireCall;
use FlexCMS\Wire\Server\WireCommandStore;
use FlexCMS\Wire\Server\WireReplayRace;
use FlexCMS\Wire\Signing\KeyRingInterface;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\Signing\WireHeaderConfig;
use FlexCMS\Wire\Signing\WireKey;
use FlexCMS\Wire\WireError;
use FlexCMS\Wire\WireOperation;
use FlexCMS\Wire\WireProtocol;
use FlexCMS\Wire\WireRequest;
use FlexCMS\Wire\WireResult;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\Support\TestEnvironment;

final class WireCommandStorePg17Test extends TestCase
{
    private string $schema = '';

    private string $role = '';

    private ?Connection $conn = null;

    private ?Connection $conn2 = null;

    protected function setUp(): void
    {
        parent::setUp();
        $suffix = bin2hex(random_bytes(4));
        $this->schema = 'wire_p04_'.$suffix;
        $this->role = 'wire_rls_'.$suffix;

        $app = new Application(dirname(__DIR__, 3));
        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql');
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'pgsql2');
        $capsule->setEventDispatcher(new Dispatcher($app));
        $capsule->setAsGlobal();

        $this->conn = $capsule->getConnection('pgsql');
        $this->conn2 = $capsule->getConnection('pgsql2');

        $this->conn->statement("CREATE SCHEMA \"{$this->schema}\"");
        $this->conn->statement("CREATE ROLE \"{$this->role}\" NOLOGIN NOBYPASSRLS");
        $this->conn->statement("GRANT USAGE ON SCHEMA \"{$this->schema}\" TO \"{$this->role}\"");

        $store = new WireCommandStore($this->schema, 'cms_wire_commands', false, 3600);
        $schemaSql = $store->schemaSql('app.account_id');
        /** @var literal-string $schemaSql */
        $this->conn->unprepared($schemaSql);
        $this->conn->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON \"{$this->schema}\".\"cms_wire_commands\" TO \"{$this->role}\"");
    }

    protected function tearDown(): void
    {
        if ($this->conn2 instanceof Connection) {
            $this->conn2->disconnect();
        }
        if ($this->conn instanceof Connection) {
            if ($this->schema !== '') {
                $this->conn->statement("DROP SCHEMA IF EXISTS \"{$this->schema}\" CASCADE");
            }
            if ($this->role !== '') {
                $this->conn->statement("DROP ROLE IF EXISTS \"{$this->role}\"");
            }
            $this->conn->disconnect();
        }
        parent::tearDown();
    }

    public function test_j06_pg17_idempotency_parity_rls_and_advisory_locked_purge(): void
    {
        $conn = $this->conn;
        $conn2 = $this->conn2;
        self::assertInstanceOf(Connection::class, $conn);
        self::assertInstanceOf(Connection::class, $conn2);

        $store = new WireCommandStore($this->schema, 'cms_wire_commands', false, 3600);
        $tenantA = UuidV7::generate();
        $tenantB = UuidV7::generate();
        $actorA = UuidV7::generate();
        $actorB = UuidV7::generate();
        $incarnation = str_repeat('z', 128);
        $payload = '{"amount":100}';
        $call = $this->makeCall($tenantA, $actorA, $incarnation, 'idem-1', $payload);

        // 1. Fresh remember() under read committed with NOBYPASSRLS role.
        $conn->transaction(function (Connection $tx) use ($store, $call, $tenantA): void {
            $iso = $tx->selectOne('SHOW transaction_isolation');
            self::assertInstanceOf(stdClass::class, $iso);
            self::assertSame('read committed', $iso->transaction_isolation);

            $tx->statement("SET LOCAL ROLE \"{$this->role}\"");
            $tx->selectOne("SELECT pg_catalog.set_config('app.account_id', ?, true)", [$tenantA], false);

            $store->tryLock($tx, $call);
            self::assertNull($store->observeReplay($tx, $call));
            $store->remember($tx, $call, WireResult::applied((object) ['order_id' => 'ord-1'], 200, 7));
        });

        // 2. Replay with same key/payload/scope triggers WireReplayRace with replayed === true.
        $conn->transaction(function (Connection $tx) use ($store, $call, $tenantA): void {
            $tx->statement("SET LOCAL ROLE \"{$this->role}\"");
            $tx->selectOne("SELECT pg_catalog.set_config('app.account_id', ?, true)", [$tenantA], false);

            $replay = $store->observeReplay($tx, $call);
            self::assertNotNull($replay);
            self::assertTrue($replay->replayed);
            self::assertSame(200, $replay->status);
            self::assertSame(7, $replay->revision);

            try {
                $store->remember($tx, $call, WireResult::applied((object) ['order_id' => 'ord-1'], 200, 7));
                self::fail('Expected WireReplayRace.');
            } catch (WireReplayRace $race) {
                self::assertTrue($race->replay->replayed);
                self::assertSame('ord-1', $race->replay->data->order_id ?? null);
            }
        });

        // 3. Same key, different payload -> 409 idempotency_payload_mismatch.
        $diffPayload = $this->makeCall($tenantA, $actorA, $incarnation, 'idem-1', '{"amount":999}');
        $conn->transaction(function (Connection $tx) use ($store, $diffPayload, $tenantA): void {
            $tx->statement("SET LOCAL ROLE \"{$this->role}\"");
            $tx->selectOne("SELECT pg_catalog.set_config('app.account_id', ?, true)", [$tenantA], false);

            try {
                $store->remember($tx, $diffPayload, WireResult::applied((object) ['ok' => true], 200, 8));
                self::fail('Expected idempotency_payload_mismatch.');
            } catch (WireError $e) {
                self::assertSame(409, $e->status);
                self::assertSame('idempotency_payload_mismatch', $e->errorCode);
            }
        });

        // 4. Same key, different actor/scope -> 409 idempotency_scope_mismatch.
        $diffActor = $this->makeCall($tenantA, $actorB, $incarnation, 'idem-1', $payload);
        $conn->transaction(function (Connection $tx) use ($store, $diffActor, $tenantA): void {
            $tx->statement("SET LOCAL ROLE \"{$this->role}\"");
            $tx->selectOne("SELECT pg_catalog.set_config('app.account_id', ?, true)", [$tenantA], false);

            try {
                $store->remember($tx, $diffActor, WireResult::applied((object) ['ok' => true], 200, 8));
                self::fail('Expected idempotency_scope_mismatch.');
            } catch (WireError $e) {
                self::assertSame(409, $e->status);
                self::assertSame('idempotency_scope_mismatch', $e->errorCode);
            }
        });

        // 5. InitPlan RLS isolates Tenant B from Tenant A.
        $conn->transaction(function (Connection $tx) use ($tenantB): void {
            $tx->statement("SET LOCAL ROLE \"{$this->role}\"");
            $tx->selectOne("SELECT pg_catalog.set_config('app.account_id', ?, true)", [$tenantB], false);

            $row = $tx->selectOne("SELECT count(*) AS cnt FROM \"{$this->schema}\".\"cms_wire_commands\"");
            self::assertInstanceOf(stdClass::class, $row);
            self::assertIsNumeric($row->cnt);
            self::assertSame(0, (int) $row->cnt);
        });

        // 6. Duplicate JSON keys rejected via WireProtocol.
        $headers = new WireHeaderConfig('X-Flex', 'app-b', ['app-a', 'app-b'], 'app-b');
        $keyRing = new readonly class implements KeyRingInterface
        {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('k1', str_repeat('s', 32));
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'k1' ? $this->signingKey($issuerCell) : null;
            }
        };
        $proto = new WireProtocol($headers, $keyRing);
        $senderHeaders = new WireHeaderConfig('X-Flex', 'app-a', ['app-a', 'app-b'], 'app-b');
        $senderProto = new WireProtocol($senderHeaders, $keyRing);
        $dupBody = '{"a":1,"a":2}';
        $req = $senderProto->request($call->operation, $call->context, UuidV7::generate(), 'idem-dup', '{}', 2000, $call->traceparent);
        $dupDigest = JcsDigest::ofCanonical($dupBody);
        $rawCtx = $req->header($headers->context()) ?? '';
        $sig = 'v1;kid=k1;sig='.hash_hmac(
            'sha256',
            implode("\n", ['v1', 'POST', '/internal/v1/orders', $rawCtx, 'idem-dup', $dupDigest->value, '2000']),
            str_repeat('s', 32),
        );
        $dupReq = new WireRequest('POST', '/internal/v1/orders', [
            $headers->context() => $rawCtx,
            $headers->signature() => $sig,
            $headers->operationId() => UuidV7::generate(),
            $headers->idempotencyKey() => 'idem-dup',
            $headers->deadline() => '2000',
            $headers->digest() => $dupDigest->value,
            'Traceparent' => $call->traceparent,
            'Content-Type' => 'application/json',
        ], $dupBody);

        try {
            $proto->verifyRequest($dupReq, $call->operation);
            self::fail('Expected duplicate_json_key WireError.');
        } catch (WireError $e) {
            self::assertSame(400, $e->status);
            self::assertSame('duplicate_json_key', $e->errorCode);
        }

        // 7. Advisory-locked purge skips locked expired row, deletes unlocked expired row.
        $expiredCall = $this->makeCall($tenantA, $actorA, $incarnation, 'idem-expired', $payload);
        $conn->transaction(static function (Connection $tx) use ($store, $expiredCall): void {
            $store->remember($tx, $expiredCall, WireResult::applied((object) ['ok' => true], 200, 1));
        });
        $conn->update(
            "UPDATE \"{$this->schema}\".\"cms_wire_commands\" SET expires_at = pg_catalog.clock_timestamp() - interval '10 seconds' WHERE idempotency_key = 'idem-expired'"
        );

        // Hold advisory lock (seed 6051) on conn2 while conn runs purge().
        $conn2->beginTransaction();
        try {
            $store->tryLock($conn2, $expiredCall);
            self::assertSame(0, $store->purge($conn));
        } finally {
            $conn2->rollBack();
        }

        // Once lock is released, purge deletes only the expired row and keeps 'idem-1'.
        self::assertSame(1, $store->purge($conn));
        $remaining = $conn->selectOne("SELECT count(*) AS cnt FROM \"{$this->schema}\".\"cms_wire_commands\"");
        self::assertInstanceOf(stdClass::class, $remaining);
        self::assertIsNumeric($remaining->cnt);
        self::assertSame(1, (int) $remaining->cnt);
    }

    private function makeCall(
        string $accountId,
        string $actorId,
        string $incarnation,
        string $idempotencyKey,
        string $canonicalJson,
    ): WireCall {
        $headers = new WireHeaderConfig('X-Flex', 'app-a', ['app-a', 'app-b'], 'app-b');
        $context = WireContext::fromClaims([
            'issuer_cell' => 'app-a',
            'audience_cell' => 'app-b',
            'account_id' => $accountId,
            'incarnation' => $incarnation,
            'scope_id' => null,
            'scope_mode' => ScopeMode::System->value,
            'actor_id' => $actorId,
            'active_role_id' => null,
            'active_role_slug' => null,
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issued_at_unix_ms' => (int) floor(microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $headers, true);

        return new WireCall(
            operation: new WireOperation('orders.create', 'POST', '/internal/v1/orders', true, true),
            operationId: UuidV7::generate(),
            idempotencyKey: $idempotencyKey,
            context: $context,
            inputHash: JcsDigest::ofCanonical($canonicalJson),
            admittedBudgetMs: 2000,
            deadline: WireDeadlineBudget::start(2000),
            traceparent: '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01',
            signatureHmacSha256: 'k1;sig=abc',
            canonicalPayload: $canonicalJson,
        );
    }
}
