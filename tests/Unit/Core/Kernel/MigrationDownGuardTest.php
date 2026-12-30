<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Kernel;

use FlexCMS\Kernel\Database\MigrationDownGuard;
use FlexCMS\Kernel\Database\MigrationDownGuardConfig;
use FlexCMS\Kernel\Database\UnsafeMigrationDownException;
use PHPUnit\Framework\TestCase;
use Tests\Unit\Core\Kernel\Support\FakePgConnection;

final class MigrationDownGuardTest extends TestCase
{
    private function makeAuthorizedConnection(
        string $dbName = 'app_test_11223344_acc',
        string $comment = 'app-test-run:11223344',
    ): FakePgConnection {
        $db = new FakePgConnection;
        $db->databaseName = $dbName;
        $db->ownershipComment = $comment;

        return $db;
    }

    /**
     * @param  array<string, ?string>  $envOverrides
     * @return callable(string): ?string
     */
    private function makeEnvResolver(array $envOverrides = []): callable
    {
        $env = array_merge([
            'APP_ENV' => 'testing',
            'TEST_RUN_ID' => '11223344',
            'TEST_ALLOWED_DB_HOSTS' => '127.0.0.1,localhost',
            'CONFIRM_DESTRUCTIVE_DB' => 'app_test_11223344_acc',
        ], $envOverrides);

        return static fn (string $key): ?string => $env[$key] ?? null;
    }

    /**
     * @param  array<string, mixed>  $cfgOverrides
     * @return callable(string, mixed=): mixed
     */
    private function makeConfigResolver(array $cfgOverrides = []): callable
    {
        $cfg = array_merge([
            'app.env' => 'testing',
            'database.connections.pgsql.host' => '127.0.0.1',
            'database.connections.pgsql.database' => 'app_test_11223344_acc',
        ], $cfgOverrides);

        return static fn (string $key, mixed $default = null): mixed => $cfg[$key] ?? $default;
    }

    public function test_allows_down_only_when_all_four_factors_and_confirmation_hold(): void
    {
        $db = $this->makeAuthorizedConnection(comment: 'app-test-run:11223344:kind=account:pid=123');

        MigrationDownGuard::assertAllowed(
            'pgsql',
            null,
            $db,
            $this->makeEnvResolver(),
            $this->makeConfigResolver(),
        );

        self::assertCount(1, $db->executedStatements);
        self::assertStringContainsString('pg_catalog.shobj_description', $db->executedStatements[0]['sql']);
        self::assertStringContainsString('pg_catalog.current_database()', $db->executedStatements[0]['sql']);
    }

    public function test_allows_disposable_sim_database_pattern_with_matching_comment_and_confirmation(): void
    {
        $simDb = 'acc_0123456789abcdef_sim_deadbeef';
        $db = $this->makeAuthorizedConnection($simDb, 'app_test_run:11223344;owner:ci');

        MigrationDownGuard::assertAllowed(
            'pgsql',
            null,
            $db,
            $this->makeEnvResolver(['CONFIRM_DESTRUCTIVE_DB' => $simDb]),
            $this->makeConfigResolver(['database.connections.pgsql.database' => $simDb]),
        );

        self::addToAssertionCount(1);
    }

    public function test_rejects_non_testing_environment_with_exit_code_99(): void
    {
        $db = $this->makeAuthorizedConnection();

        $this->expectException(UnsafeMigrationDownException::class);
        $this->expectExceptionCode(99);

        MigrationDownGuard::assertAllowed(
            'pgsql',
            null,
            $db,
            $this->makeEnvResolver(['APP_ENV' => 'production']),
            $this->makeConfigResolver(['app.env' => 'production']),
        );
    }

    public function test_rejects_unscoped_database_name_with_exit_code_99(): void
    {
        $db = $this->makeAuthorizedConnection('app_prod_main', 'app-test-run:11223344');

        $this->expectException(UnsafeMigrationDownException::class);
        $this->expectExceptionCode(99);

        MigrationDownGuard::assertAllowed(
            'pgsql',
            null,
            $db,
            $this->makeEnvResolver(['CONFIRM_DESTRUCTIVE_DB' => 'app_prod_main']),
            $this->makeConfigResolver(['database.connections.pgsql.database' => 'app_prod_main']),
        );
    }

    public function test_rejects_missing_or_mismatched_pg_shdescription_comment_with_exit_code_99(): void
    {
        $db = $this->makeAuthorizedConnection(comment: 'app-test-run:112233445:kind=account:pid=123');

        $this->expectException(UnsafeMigrationDownException::class);
        $this->expectExceptionCode(99);

        MigrationDownGuard::assertAllowed(
            'pgsql',
            null,
            $db,
            $this->makeEnvResolver(),
            $this->makeConfigResolver(),
        );
    }

    public function test_rejects_a_different_write_database_even_with_matching_comment(): void
    {
        $db = $this->makeAuthorizedConnection('app_prod_main');

        $this->expectException(UnsafeMigrationDownException::class);
        $this->expectExceptionCode(99);
        MigrationDownGuard::assertAllowed('pgsql', null, $db, $this->makeEnvResolver(), $this->makeConfigResolver());
    }

    public function test_rejects_missing_db_connection_comment_probe_with_exit_code_99(): void
    {
        $this->expectException(UnsafeMigrationDownException::class);
        $this->expectExceptionCode(99);

        MigrationDownGuard::assertAllowed(
            'pgsql',
            null,
            null,
            $this->makeEnvResolver(),
            $this->makeConfigResolver(),
        );
    }

    public function test_rejects_disallowed_db_host_with_exit_code_99(): void
    {
        $db = $this->makeAuthorizedConnection();

        $this->expectException(UnsafeMigrationDownException::class);
        $this->expectExceptionCode(99);

        MigrationDownGuard::assertAllowed(
            'pgsql',
            null,
            $db,
            $this->makeEnvResolver(),
            $this->makeConfigResolver(['database.connections.pgsql.host' => 'prod-db.internal']),
        );
    }

    public function test_rejects_missing_or_mismatched_explicit_confirmation_with_exit_code_99(): void
    {
        $db = $this->makeAuthorizedConnection();

        $this->expectException(UnsafeMigrationDownException::class);
        $this->expectExceptionCode(99);

        MigrationDownGuard::assertAllowed(
            'pgsql',
            null,
            $db,
            $this->makeEnvResolver(['CONFIRM_DESTRUCTIVE_DB' => 'wrong_db']),
            $this->makeConfigResolver(),
        );
    }

    public function test_supports_configured_host_prefix_and_extra_patterns(): void
    {
        $config = new MigrationDownGuardConfig(
            prefix: 'chassis_host',
            runIdEnvVar: 'HOST_TEST_RUN_ID',
            allowedHostsEnvVar: 'HOST_ALLOWED_DB_HOSTS',
            confirmDbEnvVar: 'HOST_CONFIRM_DESTRUCTIVE_DB',
            defaultAllowedHosts: ['pg-test-host'],
            extraDbNamePatterns: ['/^custom_ephemeral_[0-9]+$/'],
        );

        $db = new FakePgConnection(host: 'pg-test-host');
        $db->databaseName = 'custom_ephemeral_42';
        $db->ownershipComment = 'chassis_host-test-run:run99';

        MigrationDownGuard::configureDefault($config);
        try {
            MigrationDownGuard::assertAllowed(
                'pgsql',
                null,
                $db,
                static fn (string $k): ?string => match ($k) {
                    'HOST_TEST_RUN_ID' => 'run99',
                    'HOST_CONFIRM_DESTRUCTIVE_DB' => 'custom_ephemeral_42',
                    default => null,
                },
                $this->makeConfigResolver([
                    'database.connections.pgsql.host' => 'pg-test-host',
                    'database.connections.pgsql.database' => 'custom_ephemeral_42',
                ]),
            );
            self::addToAssertionCount(1);
        } finally {
            MigrationDownGuard::configureDefault(null);
        }
    }
}
