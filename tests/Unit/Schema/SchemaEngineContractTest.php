<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use FlexCMS\Schema\Analysis\MigrationInspector;
use FlexCMS\Schema\Analysis\MigrationStaticAnalyzer;
use FlexCMS\Schema\Analysis\PlanIndexValidator;
use FlexCMS\Schema\Analysis\SqlTokenLexer;
use FlexCMS\Schema\Contracts\VendorMigrationResolver;
use FlexCMS\Schema\Data\SchemaCatalogSnapshot;
use FlexCMS\Schema\Data\SchemaComposition;
use FlexCMS\Schema\Data\SchemaDiff;
use FlexCMS\Schema\Data\SchemaExecutionHooks;
use FlexCMS\Schema\Data\SchemaPlan;
use FlexCMS\Schema\Data\SchemaPolicy;
use FlexCMS\Schema\Data\SchemaReport;
use FlexCMS\Schema\Exceptions\SchemaDriftException;
use FlexCMS\Schema\Exceptions\SchemaException;
use FlexCMS\Schema\Exceptions\SchemaLockTimeoutException;
use FlexCMS\Schema\Exceptions\SchemaPlanException;
use FlexCMS\Schema\Exceptions\SchemaSplitConnectionException;
use FlexCMS\Schema\Exceptions\UnsafeDatabaseResetException;
use FlexCMS\Schema\Execution\ApplySchema;
use FlexCMS\Schema\Execution\CompareSchema;
use FlexCMS\Schema\Execution\DisposableDatabaseGuard;
use FlexCMS\Schema\Execution\PlanSchema;
use FlexCMS\Schema\Execution\SchemaGroupExecutor;
use FlexCMS\Schema\Execution\SchemaLockGuard;
use FlexCMS\Schema\Introspection\CatalogDeltaValidator;
use FlexCMS\Schema\Introspection\CatalogSnapshotDiffer;
use FlexCMS\Schema\Introspection\PgCatalogIntrospector;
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
                "FlexCMS\\Schema type {$type} failed to autoload.",
            );
        }
    }
}
