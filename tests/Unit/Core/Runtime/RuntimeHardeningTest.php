<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Runtime;

use Flex\Foundation\Context\Contracts\ScopeAdmission;
use Flex\Foundation\Context\Data\AdmissionTicket;
use Flex\Foundation\Context\Data\AttemptEvidence;
use Flex\Foundation\Context\Data\OperationKey;
use Flex\Foundation\Context\Enums\AdmissionKind;
use Flex\Foundation\Context\Internal\LocalWorkTransactions;
use Flex\Foundation\Context\Internal\WorkProcessHealth;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Runtime\ConnectionHygiene;
use Flex\Runtime\Json\StrictJsonLexicalGuard;
use Flex\Runtime\Observability\OtelPiiRedactor;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RuntimeHardeningTest extends TestCase
{
    public function test_strict_json_guard_handles_large_objects_linearly_and_truncates_duplicate_keys(): void
    {
        $guard = new StrictJsonLexicalGuard(maxBytes: 4 * 1024 * 1024);

        $parts = [];
        for ($i = 0; $i < 40_000; $i++) {
            $parts[] = '"k'.$i.'":0';
        }
        $json = '{'.implode(',', $parts).'}';

        $start = hrtime(true);
        $guard->assertValidRawJson($json);
        $elapsedSeconds = (hrtime(true) - $start) / 1_000_000_000;
        self::assertLessThan(2.0, $elapsedSeconds);

        $longKey = str_repeat('a', 300);
        try {
            $guard->assertValidRawJson('{"'.$longKey.'":1,"'.$longKey.'":2}');
            self::fail('Expected duplicate key DomainProblem.');
        } catch (DomainProblem $problem) {
            self::assertSame('protocol.invalid_json_duplicate_key', $problem->errorCode);
            $ctxKey = $problem->context['key'] ?? null;
            self::assertIsString($ctxKey);
            self::assertSame(131, strlen($ctxKey));
            self::assertStringEndsWith('...', $ctxKey);
        }
    }

    public function test_otel_pii_redactor_fails_closed_on_pcre_errors_oversize_and_invalid_regex(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new OtelPiiRedactor(extraValueDetectors: ['broken' => '/[unclosed/']);
    }

    public function test_otel_pii_redactor_redacts_tagged_dollar_quotes_escape_strings_and_pcre_failures(): void
    {
        $redactor = new OtelPiiRedactor;

        $sql = "SELECT * FROM users WHERE note = \$body\$alice@example.test\$body\$ AND bio = E'it\\'s secret'";
        $sanitized = $redactor->sanitizeString($sql);
        self::assertStringNotContainsString('alice@example.test', $sanitized);
        self::assertStringNotContainsString('secret', $sanitized);
        self::assertStringContainsString('[REDACTED:sql_literal]', $sanitized);

        // Invalid UTF-8 triggers PCRE error on /u pattern and must fail closed instead of returning ''.
        $invalidUtf8 = "prefix \x80\x81 alice@example.test";
        self::assertSame('[REDACTED:unscannable]', $redactor->sanitizeString($invalidUtf8));

        // Oversize input is rejected without running regex passes.
        self::assertSame('[REDACTED:oversize]', $redactor->sanitizeString(str_repeat('x', 16_385)));

        // Catastrophic extra detector fails closed to [REDACTED:unscannable] instead of leaking input.
        $evil = new OtelPiiRedactor(extraValueDetectors: ['custom' => '/(a+)+$/']);
        $catastrophic = str_repeat('a', 15_000).'!';
        self::assertSame('[REDACTED:unscannable]', $evil->sanitizeString($catastrophic));
    }

    public function test_work_process_health_poison_persists_across_instances(): void
    {
        WorkProcessHealth::resetForTests();
        try {
            $sandboxA = new Container;
            $healthA = new WorkProcessHealth;
            $healthA->check();
            $healthA->stop($sandboxA);

            $healthB = new WorkProcessHealth;
            $this->expectException(RuntimeException::class);
            $healthB->check();
        } finally {
            WorkProcessHealth::resetForTests();
        }
    }

    public function test_local_work_transactions_reset_settles_waiting_tickets_as_unknown(): void
    {
        $settled = [];
        $admission = new class($settled) implements ScopeAdmission
        {
            /** @param list<array{id: string, outcome: string}> $settled */
            public function __construct(public array &$settled) {}

            public function acquire(DataScope $scope, OperationKey $key, AdmissionKind $kind): AdmissionTicket
            {
                throw new RuntimeException('Not used.');
            }

            public function settle(AdmissionTicket $ticket, AttemptEvidence $evidence): void
            {
                $this->settled[] = ['id' => $ticket->id, 'outcome' => $evidence->outcome];
            }
        };

        $scope = new DataScope(
            deploymentId: 'default',
            accountId: '01950000-0000-7000-8000-000000000001',
            workspaceId: null,
            bindingId: 'default',
            bindingGeneration: 1,
            accountIncarnation: 'default',
            restoreEpoch: str_repeat('a', 64),
            principalKind: 'user',
            principalId: 'staff-1',
        );
        $ticket = new AdmissionTicket(
            id: 'tkt-1',
            scope: $scope,
            controlRevision: 1,
            key: new OperationKey(id: 'op-1', attempt: 1),
            kind: AdmissionKind::LocalWrite,
        );
        $conn = self::createStub(Connection::class);
        $conn->method('transactionLevel')->willReturn(1);

        $tx = new LocalWorkTransactions;
        $tx->enter($admission, $ticket, $conn);
        $tx->reset();

        self::assertSame([['id' => 'tkt-1', 'outcome' => 'unknown']], $settled);
    }

    public function test_connection_hygiene_restores_timezone_isolation_and_sync_commit_after_discard_all(): void
    {
        /** @var list<array{string, string}> $restored */
        $restored = [];
        $execCalls = [];

        $stmt = self::createStub(PDOStatement::class);
        $stmt->method('execute')->willReturnCallback(static function (?array $params) use (&$restored): bool {
            if (is_array($params) && count($params) === 2 && is_string($params[0]) && is_string($params[1])) {
                $restored[] = [$params[0], $params[1]];
            }

            return true;
        });

        $pdo = self::createStub(PDO::class);
        $pdo->method('inTransaction')->willReturn(false);
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$execCalls): int {
            $execCalls[] = $sql;

            return 0;
        });
        $pdo->method('prepare')->willReturn($stmt);

        $conn = self::createStub(Connection::class);
        $conn->method('transactionLevel')->willReturn(0);
        $conn->method('getRawPdo')->willReturn($pdo);
        $conn->method('getRawReadPdo')->willReturn(null);
        $conn->method('getDriverName')->willReturn('pgsql');
        $conn->method('getConfig')->willReturnMap([
            ['search_path', 'public'],
            ['timezone', 'UTC'],
            ['isolation_level', 'serializable'],
            ['synchronous_commit', 'on'],
        ]);

        $db = self::createStub(DatabaseManager::class);
        $db->method('getConnections')->willReturn(['pgsql' => $conn]);

        (new ConnectionHygiene($db))->resetAll();

        self::assertSame(['DISCARD ALL'], $execCalls);
        self::assertSame([
            ['search_path', 'public, pg_temp'],
            ['TimeZone', 'UTC'],
            ['default_transaction_isolation', 'serializable'],
            ['synchronous_commit', 'on'],
        ], $restored);
    }
}
