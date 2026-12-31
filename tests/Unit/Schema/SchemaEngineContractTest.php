<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use Flex\Schema\Analysis\MigrationInspector;
use Flex\Schema\Analysis\MigrationStaticAnalyzer;
use Flex\Schema\Analysis\PlanIndexValidator;
use Flex\Schema\Analysis\SqlTokenLexer;
use Flex\Schema\Contracts\VendorMigrationResolver;
use Flex\Schema\Data\SchemaCatalogSnapshot;
use Flex\Schema\Data\SchemaComposition;
use Flex\Schema\Data\SchemaDiff;
use Flex\Schema\Data\SchemaExecutionHooks;
use Flex\Schema\Data\SchemaPlan;
use Flex\Schema\Data\SchemaPolicy;
use Flex\Schema\Data\SchemaReport;
use Flex\Schema\Exceptions\SchemaDriftException;
use Flex\Schema\Exceptions\SchemaException;
use Flex\Schema\Exceptions\SchemaLockTimeoutException;
use Flex\Schema\Exceptions\SchemaPlanException;
use Flex\Schema\Exceptions\SchemaSplitConnectionException;
use Flex\Schema\Exceptions\UnsafeDatabaseResetException;
use Flex\Schema\Execution\ApplySchema;
use Flex\Schema\Execution\CompareSchema;
use Flex\Schema\Execution\DisposableDatabaseGuard;
use Flex\Schema\Execution\PlanSchema;
use Flex\Schema\Execution\SchemaGroupExecutor;
use Flex\Schema\Execution\SchemaLockGuard;
use Flex\Schema\Introspection\CatalogDeltaValidator;
use Flex\Schema\Introspection\CatalogSnapshotDiffer;
use Flex\Schema\Introspection\PgCatalogIntrospector;
use PHPUnit\Framework\TestCase;

final class SchemaEngineContractTest extends TestCase
{
    public function test_all_twenty_seven_core_schema_types_are_autoloadable(): void
    {
        /** @var list<class-string> $types */
        $types = [
            VendorMigrationResolver::class,
            PgCatalogIntrospector::class,
            CatalogSnapshotDiffer::class,
            CatalogDeltaValidator::class,
            SqlTokenLexer::class,
            MigrationStaticAnalyzer::class,
            MigrationInspector::class,
            PlanIndexValidator::class,
            ApplySchema::class,
            CompareSchema::class,
            PlanSchema::class,
            SchemaGroupExecutor::class,
            SchemaLockGuard::class,
            DisposableDatabaseGuard::class,
            SchemaCatalogSnapshot::class,
            SchemaComposition::class,
            SchemaDiff::class,
            SchemaExecutionHooks::class,
            SchemaPlan::class,
            SchemaPolicy::class,
            SchemaReport::class,
            SchemaException::class,
            SchemaDriftException::class,
            SchemaLockTimeoutException::class,
            SchemaPlanException::class,
            SchemaSplitConnectionException::class,
            UnsafeDatabaseResetException::class,
        ];

        self::assertCount(27, $types);

        foreach ($types as $type) {
            self::assertTrue(
                class_exists($type) || interface_exists($type),
                "Flex\\Schema type {$type} failed to autoload.",
            );
        }
    }
}
