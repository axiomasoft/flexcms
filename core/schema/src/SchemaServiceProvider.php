<?php

declare(strict_types=1);

namespace Flex\Schema;

use Flex\Schema\Analysis\MigrationStaticAnalyzer;
use Flex\Schema\Execution\SchemaGroupExecutor;
use Flex\Schema\Execution\SchemaLockGuard;
use Flex\Schema\Execution\TenantModuleSchemaSets;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Contracts\Migration\SchemaSets;

/**
 * Registers the CoreX PG 17 schema engine services without touching any database during boot.
 */
final class SchemaServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->extend(SchemaSets::class, static fn (SchemaSets $sets): SchemaSets => new TenantModuleSchemaSets($sets));

        $this->app->singletonIf(
            MigrationStaticAnalyzer::class,
            static fn (): MigrationStaticAnalyzer => new MigrationStaticAnalyzer,
        );

        $this->app->singletonIf(
            SchemaLockGuard::class,
            static fn (Application $app): SchemaLockGuard => new SchemaLockGuard(
                db: $app->make(DatabaseManager::class),
            ),
        );

        $this->app->singletonIf(
            SchemaGroupExecutor::class,
            static fn (Application $app): SchemaGroupExecutor => new SchemaGroupExecutor(
                db: $app->make(DatabaseManager::class),
                migrator: $app->make(SchemaMigrator::class),
                compare: $app->make(Execution\CompareSchema::class),
                lockGuard: $app->make(SchemaLockGuard::class),
            ),
        );
    }
}
