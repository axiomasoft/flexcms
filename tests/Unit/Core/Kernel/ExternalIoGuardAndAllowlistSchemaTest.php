<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use FlexCMS\Kernel\Database\ExternalIoGuard;
use FlexCMS\Kernel\Database\LocalPortTransactionGuard;
use FlexCMS\Kernel\Database\MigrationDownGuard;
use FlexCMS\Kernel\Database\UnsafeMigrationDownException;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Unit\Core\Kernel\Support\FakePgConnection;

final class ExternalIoGuardAndAllowlistSchemaTest extends TestCase
{
    public function test_external_io_guard_throws_inside_laravel_tx_and_raw_pdo_tx_and_passes_outside(): void
    {
        // Outside transaction: passes
        $db = new FakePgConnection;
        ExternalIoGuard::assertOutsideTransaction($db, 's3.put_object');
        self::addToAssertionCount(1);

        // Inside Laravel transaction (transactionLevel > 0): throws RuntimeException
        $db->beginTransaction();
        try {
            try {
                ExternalIoGuard::assertOutsideTransaction($db, 's3.put_object');
                self::fail('Expected RuntimeException inside active Laravel transaction.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('S04 violation', $e->getMessage());
                self::assertStringContainsString('s3.put_object', $e->getMessage());
            }
        } finally {
            $db->rollBack();
        }

        // Inside raw PDO::beginTransaction() (transactionLevel === 0, PDO::inTransaction() === true): throws RuntimeException
        $rawPdo = new PDO('sqlite::memory:');
        $rawConn = new FakePgConnection($rawPdo);
        $rawPdo->beginTransaction();
        try {
            self::assertSame(0, $rawConn->transactionLevel());
            self::assertTrue($rawPdo->inTransaction());

            try {
                ExternalIoGuard::assertOutsideTransaction($rawConn, 'http.webhook_egress');
                self::fail('Expected RuntimeException inside raw PDO transaction.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('S04 violation', $e->getMessage());
                self::assertStringContainsString('http.webhook_egress', $e->getMessage());
            }
        } finally {
            $rawPdo->rollBack();
        }
    }

    public function test_in_tx_allowlist_jcs_signature_is_deterministic(): void
    {
        $manifestArr = [
            'version' => 1,
            'entries' => [
                [
                    'class' => 'App\\Contracts\\SyncPort',
                    'method' => 'sync',
                    'reason' => 'Local-only port',
                ],
            ],
        ];

        $secret = 'deterministic-test-hmac-secret-32b';
        $signature = LocalPortTransactionGuard::signAllowlist($manifestArr, $secret);
        $expectedCanonical = (new JcsCanonicalizer)->canonicalizeValue($manifestArr, zeroFloat: true);
        self::assertSame(hash_hmac('sha256', $expectedCanonical, $secret), $signature);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $signature);
    }

    public function test_migration_down_guard_configured_policy_enforces_hash_equals_confirmation(): void
    {
        $db = new FakePgConnection;
        $db->databaseName = 'ephemeral_test_42';
        $db->ownershipComment = 'custom-owner:run-42';

        $cfg = [
            'app.env' => 'testing',
            'database.connections.tenant_direct.host' => '127.0.0.1',
            'database.connections.tenant_direct.database' => 'ephemeral_test_42',
            'database.connections.tenant_direct.migration_down_guard' => [
                'environments' => ['testing'],
                'host_allowlist' => ['127.0.0.1'],
                'database_patterns' => ['/^ephemeral_test_[0-9]+$/'],
                'comment_prefix' => 'custom-owner:',
                'confirm_env' => 'CONFIRM_TARGET_DB',
            ],
        ];
        $cfgResolver = static fn (string $k, mixed $d = null): mixed => $cfg[$k] ?? $d;

        // Matching confirmation passes
        MigrationDownGuard::assertAllowed(
            'tenant_direct',
            null,
            $db,
            static fn (string $k): ?string => $k === 'CONFIRM_TARGET_DB' ? 'ephemeral_test_42' : null,
            $cfgResolver,
        );
        self::addToAssertionCount(1);

        // Mismatched confirmation throws UnsafeMigrationDownException with code 99
        $this->expectException(UnsafeMigrationDownException::class);
        $this->expectExceptionCode(99);
        MigrationDownGuard::assertAllowed(
            'tenant_direct',
            null,
            $db,
            static fn (string $k): ?string => $k === 'CONFIRM_TARGET_DB' ? 'ephemeral_test_99' : null,
            $cfgResolver,
        );
    }
}
