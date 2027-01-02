<?php

declare(strict_types=1);

namespace Flex\Schema;

use Flex\Schema\Analysis\MigrationStaticAnalyzer;
use Flex\Schema\Execution\SchemaGroupExecutor;
use Flex\Schema\Execution\SchemaLockGuard;
use Illuminate\Support\ServiceProvider;
use Override;

/**
 * Registers the Flex PG 17 schema engine services without touching any database during boot.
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

        $this->app->singletonIf(SchemaLockGuard::class);

        $this->app->singletonIf(SchemaGroupExecutor::class);
    }
}
