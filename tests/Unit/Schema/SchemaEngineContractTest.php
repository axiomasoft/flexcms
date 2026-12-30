<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use CoreX\Schema\Analysis\MigrationInspector;
use CoreX\Schema\Analysis\MigrationStaticAnalyzer;
use CoreX\Schema\Analysis\PlanIndexValidator;
use CoreX\Schema\Analysis\SqlTokenLexer;
use CoreX\Schema\Contracts\VendorMigrationResolver;
use CoreX\Schema\Data\SchemaCatalogSnapshot;
use CoreX\Schema\Data\SchemaComposition;
use CoreX\Schema\Data\SchemaDiff;
use CoreX\Schema\Data\SchemaExecutionHooks;
use CoreX\Schema\Data\SchemaPlan;
use CoreX\Schema\Data\SchemaPolicy;
use CoreX\Schema\Data\SchemaReport;
use CoreX\Schema\Exceptions\SchemaDriftException;
use CoreX\Schema\Exceptions\SchemaException;
use CoreX\Schema\Exceptions\SchemaLockTimeoutException;
use CoreX\Schema\Exceptions\SchemaPlanException;
use CoreX\Schema\Exceptions\SchemaSplitConnectionException;
use CoreX\Schema\Exceptions\UnsafeDatabaseResetException;
use CoreX\Schema\Execution\ApplySchema;
use CoreX\Schema\Execution\CompareSchema;
use CoreX\Schema\Execution\DisposableDatabaseGuard;
use CoreX\Schema\Execution\PlanSchema;
use CoreX\Schema\Execution\SchemaGroupExecutor;
use CoreX\Schema\Execution\SchemaLockGuard;
use CoreX\Schema\Introspection\CatalogDeltaValidator;
use CoreX\Schema\Introspection\CatalogSnapshotDiffer;
use CoreX\Schema\Introspection\PgCatalogIntrospector;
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
                "CoreX\\Schema type {$type} failed to autoload.",
            );
        }
    }
}
