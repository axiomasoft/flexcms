<?php

declare(strict_types=1);

namespace FlexCMS\Schema;

use FlexCMS\Schema\Analysis\MigrationStaticAnalyzer;
use FlexCMS\Schema\Execution\SchemaGroupExecutor;
use FlexCMS\Schema\Execution\SchemaLockGuard;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Schema\Contracts\Migration\SchemaMigrator;

/**
 * Registers the CoreX PG 17 schema engine services without touching any database during boot.
 */
final class SchemaServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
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
