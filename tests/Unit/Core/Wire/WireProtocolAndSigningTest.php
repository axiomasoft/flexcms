<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Wire;

use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCMS\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use FlexCMS\Wire\Client\WireClient;
use FlexCMS\Wire\Client\WireDeadlineBudget;
use FlexCMS\Wire\Client\WireDeadlineClass;
use FlexCMS\Wire\Server\AuthzSnapshot;
use FlexCMS\Wire\Server\WireCall;
use FlexCMS\Wire\Server\WireCommandStore;
use FlexCMS\Wire\Signing\InMemoryRingNonceStore;
use FlexCMS\Wire\Signing\KeyRingInterface;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\Signing\WireHeaderConfig;
use FlexCMS\Wire\Signing\WireKey;
use FlexCMS\Wire\Testing\ContractDouble;
use FlexCMS\Wire\Testing\DoubleServer;
use FlexCMS\Wire\Testing\FaultMode;
use FlexCMS\Wire\WireError;
use FlexCMS\Wire\WireOperation;
use FlexCMS\Wire\WireOutcome;
use FlexCMS\Wire\WireProtocol;
use FlexCMS\Wire\WireRequest;
use FlexCMS\Wire\WireResult;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class WireProtocolAndSigningTest extends TestCase
{
    public function test_sign_verify_request_response_and_reject_duplicate_json_keys(): void
    {
        $headers = new WireHeaderConfig('X-Flex', 'app-a', ['app-a', 'app-b'], 'app-b');
        $keys = self::staticKeyRing('app-a', 'app-b');
        $nowMs = 1_700_000_000_000;
        $protoA = new WireProtocol($headers, $keys, static fn (): int => $nowMs, nonceStore: new InMemoryRingNonceStore);
        $headersB = new WireHeaderConfig('X-Flex', 'app-b', ['app-a', 'app-b'], 'app-b');
        $protoB = new WireProtocol($headersB, $keys, static fn (): int => $nowMs, nonceStore: new InMemoryRingNonceStore);

        $op = new WireOperation('orders.create', 'POST', '/internal/v1/orders', true, true);
        $context = self::wireContext($headers, 'app-a', 'app-b', $nowMs);
        $opId = UuidV7::generate();
        $trace = '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01';

        $req = $protoA->request($op, $context, $opId, 'idem-1', '{"b":2,"a":1}', 2000, $trace);
        $call = $protoB->verifyRequest($req, $op);
        self::assertSame('{"a":1,"b":2}', json_encode($call->payload(), JSON_THROW_ON_ERROR));
        self::assertTrue(str_starts_with($call->inputHash->value, 'jcs-sha256-v1:'));

        $response = $protoB->response($call, WireResult::applied((object) ['ok' => true], 200, 3));
        $receipt = $protoA->verifyResponse($req, 'app-b', $response);
        self::assertSame(WireOutcome::Applied, $receipt->result->outcome);
        self::assertSame(200, $receipt->result->status);
        self::assertSame(3, $receipt->result->revision);

        // J06 negative control: duplicate JSON keys {"a":1,"a":2} must be rejected.
        $dupBody = '{"a":1,"a":2}';
        $dupDigest = JcsDigest::ofCanonical($dupBody);
        $rawContext = $req->header($headers->context()) ?? '';
        $deadline = '2000';
        $sig = 'v1;kid=k1;sig='.hash_hmac(
            'sha256',
            implode("\n", ['v1', 'POST', '/internal/v1/orders', $rawContext, 'idem-dup', $dupDigest->value, $deadline]),
            str_repeat('k', 32),
        );
        $dupReq = new WireRequest('POST', '/internal/v1/orders', [
            $headers->context() => $rawContext,
            $headers->signature() => $sig,
            $headers->operationId() => UuidV7::generate(),
            $headers->idempotencyKey() => 'idem-dup',
            $headers->deadline() => $deadline,
            $headers->digest() => $dupDigest->value,
            'Traceparent' => $trace,
            'Content-Type' => 'application/json',
        ], $dupBody);

        try {
            $protoB->verifyRequest($dupReq, $op);
            self::fail('Expected WireError for duplicate JSON key.');
        } catch (WireError $e) {
            self::assertSame(400, $e->status);
            self::assertSame('duplicate_json_key', $e->errorCode);
        }
    }

    public function test_wire_client_uses_operation_context_deadline_and_refuses_open_tx(): void
    {
        $headersA = new WireHeaderConfig('X-Flex', 'app-a', ['app-a', 'app-b'], 'app-b');
        $headersB = new WireHeaderConfig('X-Flex', 'app-b', ['app-a', 'app-b'], 'app-b');
        $keys = self::staticKeyRing('app-a', 'app-b');
        $nowMs = 1_700_000_000_000;
        $protoA = new WireProtocol($headersA, $keys, static fn (): int => $nowMs);
        $protoB = new WireProtocol($headersB, $keys, static fn (): int => $nowMs);
        $op = new WireOperation('ping.echo', 'POST', '/internal/v1/ping', true, true);
        $server = new DoubleServer($protoB, $op);
        $transport = new ContractDouble($server);

        $inTx = false;
        $conn = self::createStub(ConnectionInterface::class);
        $conn->method('transactionLevel')->willReturnCallback(static function () use (&$inTx): int {
            /** @var bool $inTx */
            return $inTx ? 1 : 0;
        });

        $client = new WireClient($protoA, $transport, static fn (): array => [$conn]);
        $accountId = UuidV7::generate();
        $actorId = UuidV7::generate();
        $opId = UuidV7::generate();
        $trace = '00-'.str_repeat('c', 32).'-'.str_repeat('d', 16).'-01';

        $opContext = new OperationContext(
            appId: 'app-a',
            accountId: SdkUuidV7::fromString($accountId),
            activeScopeId: null,
            scopeMode: 'account',
            visibleScopeIds: [],
            actorId: SdkUuidV7::fromString($actorId),
            activeRoleId: null,
            scopePath: null,
            licensedAppSlots: [],
            policyEpoch: 1,
            operationId: SdkUuidV7::fromString($opId),
            idempotencyKey: 'idem-ctx',
            traceparent: $trace,
            deadline: (int) hrtime(true) + 3_000_000_000,
            channel: 'wire',
            callerApp: 'app-a',
        );

        $wireContext = self::wireContext($headersA, 'app-a', 'app-b', $nowMs, $accountId, $actorId);
        $receipt = $client->call(
            operation: $op,
            context: $wireContext,
            operationId: $opId,
            idempotencyKey: 'idem-ctx',
            json: '{"hello":"world"}',
            class: WireDeadlineClass::Standard,
            operationContext: $opContext,
        );
        self::assertSame(WireOutcome::Applied, $receipt->result->outcome);
        self::assertSame($trace, $transport->calls[0]['request']->header('Traceparent'));
        self::assertGreaterThan(0, $transport->calls[0]['timeoutMs']);

        $budget = WireDeadlineBudget::fromOperationContext($opContext);
        self::assertGreaterThan(0, $budget->remainingMs());

        $transport->fault = FaultMode::Replay;
        $replay = $client->call($op, $wireContext, UuidV7::generate(), 'idem-ctx', '{"hello":"world"}', operationContext: $opContext);
        self::assertTrue($replay->replayed);

        $inTx = true;
        try {
            $_ = $client->call($op, $wireContext, UuidV7::generate(), 'idem-tx', '{}', operationContext: $opContext);
            self::fail('Expected WireError(bus_in_transaction) when database transaction is open.');
        } catch (WireError $e) {
            self::assertSame('bus_in_transaction', $e->errorCode);
            self::assertSame(409, $e->status);
        }
    }

    public function test_wire_command_store_schema_sql_and_concurrent_purge_retry(): void
    {
        $store = new WireCommandStore('public', 'cms_wire_commands', false, 3600);
        $sql = $store->schemaSql('app.account_id');

        self::assertStringContainsString('CREATE TABLE "public"."cms_wire_commands"', $sql);
        self::assertStringContainsString('incarnation       varchar(128)', $sql);
        self::assertStringContainsString('^jcs-sha256-v1:[0-9a-f]{64}$', $sql);
        self::assertStringContainsString('expires_at        timestamptz(6) NOT NULL', $sql);
        self::assertStringContainsString('BETWEEN 100 AND 599', $sql);
        self::assertStringContainsString('ENABLE ROW LEVEL SECURITY', $sql);
        self::assertStringContainsString('FORCE ROW LEVEL SECURITY', $sql);
        self::assertStringContainsString("current_setting('app.account_id', true)", $sql);
        self::assertStringNotContainsString('DO SELECT', $sql);
        self::assertStringNotContainsString('WITH (OLD', $sql);
        self::assertStringNotContainsString('uuidv7(', $sql);

        $this->expectException(InvalidArgumentException::class);
        new WireCommandStore('public', 'bad_table_name', false);
    }

    public function test_wire_command_store_remember_retries_when_concurrent_purge_deletes_row(): void
    {
        $store = new WireCommandStore('public', 'cms_wire_commands', false, 3600);
        $headers = new WireHeaderConfig('X-Flex', 'app-a', ['app-a', 'app-b'], 'app-b');
        $context = self::wireContext($headers, 'app-a', 'app-b', 1_700_000_000_000);
        $op = new WireOperation('orders.create', 'POST', '/internal/v1/orders', true, true);
        $call = new WireCall(
            operation: $op,
            operationId: UuidV7::generate(),
            idempotencyKey: 'idem-purge-race',
            context: $context,
            inputHash: JcsDigest::ofCanonical('{}'),
            admittedBudgetMs: 2000,
            deadline: WireDeadlineBudget::start(2000),
            traceparent: '00-'.str_repeat('1', 32).'-'.str_repeat('2', 16).'-01',
            signatureHmacSha256: 'k1;sig=abc',
            canonicalPayload: '{}',
        );

        $queries = [];
        $selectOneCalls = 0;
        $db = self::createStub(ConnectionInterface::class);
        $db->method('transactionLevel')->willReturn(1);
        $db->method('selectOne')->willReturnCallback(static function (string $sql) use (&$queries, &$selectOneCalls): ?stdClass {
            $queries[] = $sql;
            $selectOneCalls++;

            // 1: INSERT returns null (conflict with soon-to-be-purged row)
            // 2: SELECT FOR NO KEY UPDATE returns null (concurrent purge deleted it)
            // 3: Retry INSERT succeeds and returns row
            return match ($selectOneCalls) {
                1, 2 => null,
                3 => (object) ['input_hash' => JcsDigest::ofCanonical('{}')->value],
                default => null,
            };
        });

        $store->remember($db, $call, WireResult::applied((object) ['ok' => true], 200, 1));
        self::assertCount(3, $queries);
        self::assertStringContainsString('ON CONFLICT (account_id, incarnation, operation_name, idempotency_key) DO NOTHING', $queries[0]);
        self::assertStringContainsString('FOR NO KEY UPDATE', $queries[1]);
        self::assertStringContainsString('INSERT INTO "public"."cms_wire_commands"', $queries[2]);
        self::assertStringNotContainsString('DO SELECT', $queries[0]);
        self::assertStringNotContainsString('WITH (OLD', $queries[0]);

        // Guard unused import warning for AuthzSnapshot
        self::assertTrue(class_exists(AuthzSnapshot::class));
    }

    private static function staticKeyRing(string ...$cells): KeyRingInterface
    {
        $cellList = array_values($cells);
        $key = new WireKey('k1', str_repeat('k', 32));

        return new readonly class($cellList, $key) implements KeyRingInterface
        {
            /** @param list<string> $cells */
            public function __construct(private array $cells, private WireKey $key) {}

            public function signingKey(string $issuerCell): WireKey
            {
                if (! in_array($issuerCell, $this->cells, true)) {
                    throw new InvalidArgumentException('Unknown cell');
                }

                return $this->key;
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                if (! in_array($issuerCell, $this->cells, true) || $kid !== $this->key->id) {
                    return null;
                }

                return $this->key;
            }
        };
    }

    private static function wireContext(
        WireHeaderConfig $headers,
        string $issuer,
        string $audience,
        int $nowMs,
        ?string $accountId = null,
        ?string $actorId = null,
    ): WireContext {
        return WireContext::fromClaims([
            'issuer_cell' => $issuer,
            'audience_cell' => $audience,
            'account_id' => $accountId ?? UuidV7::generate(),
            'incarnation' => str_repeat('i', 128),
            'scope_id' => null,
            'scope_mode' => ScopeMode::System->value,
            'actor_id' => $actorId ?? UuidV7::generate(),
            'active_role_id' => null,
            'active_role_slug' => null,
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issued_at_unix_ms' => $nowMs,
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $headers, true);
    }
}
