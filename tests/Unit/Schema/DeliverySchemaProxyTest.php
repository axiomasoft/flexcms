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
use FlexCMS\Delivery\Schema\ApplySchema as LegacyApplySchema;
use FlexCMS\Delivery\Schema\CatalogDeltaValidator as LegacyCatalogDeltaValidator;
use FlexCMS\Delivery\Schema\CatalogSnapshotDiffer as LegacyCatalogSnapshotDiffer;
use FlexCMS\Delivery\Schema\CompareSchema as LegacyCompareSchema;
use FlexCMS\Delivery\Schema\Contracts\VendorMigrationResolver as LegacyVendorMigrationResolver;
use FlexCMS\Delivery\Schema\DisposableDatabaseGuard as LegacyDisposableDatabaseGuard;
use FlexCMS\Delivery\Schema\Exceptions\SchemaDriftException as LegacySchemaDriftException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaException as LegacySchemaException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaLockTimeoutException as LegacySchemaLockTimeoutException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaPlanException as LegacySchemaPlanException;
use FlexCMS\Delivery\Schema\Exceptions\SchemaSplitConnectionException as LegacySchemaSplitConnectionException;
use FlexCMS\Delivery\Schema\Exceptions\UnsafeDatabaseResetException as LegacyUnsafeDatabaseResetException;
use FlexCMS\Delivery\Schema\MigrationInspector as LegacyMigrationInspector;
use FlexCMS\Delivery\Schema\MigrationStaticAnalyzer as LegacyMigrationStaticAnalyzer;
use FlexCMS\Delivery\Schema\PgCatalogIntrospector as LegacyPgCatalogIntrospector;
use FlexCMS\Delivery\Schema\PlanIndexValidator as LegacyPlanIndexValidator;
use FlexCMS\Delivery\Schema\PlanSchema as LegacyPlanSchema;
use FlexCMS\Delivery\Schema\SchemaCatalogSnapshot as LegacySchemaCatalogSnapshot;
use FlexCMS\Delivery\Schema\SchemaComposition as LegacySchemaComposition;
use FlexCMS\Delivery\Schema\SchemaDiff as LegacySchemaDiff;
use FlexCMS\Delivery\Schema\SchemaExecutionHooks as LegacySchemaExecutionHooks;
use FlexCMS\Delivery\Schema\SchemaGroupExecutor as LegacySchemaGroupExecutor;
use FlexCMS\Delivery\Schema\SchemaLockGuard as LegacySchemaLockGuard;
use FlexCMS\Delivery\Schema\SchemaPlan as LegacySchemaPlan;
use FlexCMS\Delivery\Schema\SchemaPolicy as LegacySchemaPolicy;
use FlexCMS\Delivery\Schema\SchemaReport as LegacySchemaReport;
use FlexCMS\Delivery\Schema\SqlTokenLexer as LegacySqlTokenLexer;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class DeliverySchemaProxyTest extends TestCase
{
    public function test_all_twenty_seven_legacy_delivery_schema_proxies_alias_core_schema(): void
    {
        /** @var array<class-string, class-string> $aliases */
        $aliases = [
            LegacyVendorMigrationResolver::class => VendorMigrationResolver::class,
            LegacyPgCatalogIntrospector::class => PgCatalogIntrospector::class,
            LegacyCatalogSnapshotDiffer::class => CatalogSnapshotDiffer::class,
            LegacyCatalogDeltaValidator::class => CatalogDeltaValidator::class,
            LegacySqlTokenLexer::class => SqlTokenLexer::class,
            LegacyMigrationStaticAnalyzer::class => MigrationStaticAnalyzer::class,
            LegacyMigrationInspector::class => MigrationInspector::class,
            LegacyPlanIndexValidator::class => PlanIndexValidator::class,
            LegacyApplySchema::class => ApplySchema::class,
            LegacyCompareSchema::class => CompareSchema::class,
            LegacyPlanSchema::class => PlanSchema::class,
            LegacySchemaGroupExecutor::class => SchemaGroupExecutor::class,
            LegacySchemaLockGuard::class => SchemaLockGuard::class,
            LegacyDisposableDatabaseGuard::class => DisposableDatabaseGuard::class,
            LegacySchemaCatalogSnapshot::class => SchemaCatalogSnapshot::class,
            LegacySchemaComposition::class => SchemaComposition::class,
            LegacySchemaDiff::class => SchemaDiff::class,
            LegacySchemaExecutionHooks::class => SchemaExecutionHooks::class,
            LegacySchemaPlan::class => SchemaPlan::class,
            LegacySchemaPolicy::class => SchemaPolicy::class,
            LegacySchemaReport::class => SchemaReport::class,
            LegacySchemaException::class => SchemaException::class,
            LegacySchemaDriftException::class => SchemaDriftException::class,
            LegacySchemaLockTimeoutException::class => SchemaLockTimeoutException::class,
            LegacySchemaPlanException::class => SchemaPlanException::class,
            LegacySchemaSplitConnectionException::class => SchemaSplitConnectionException::class,
            LegacyUnsafeDatabaseResetException::class => UnsafeDatabaseResetException::class,
        ];

        self::assertCount(27, $aliases);

        foreach ($aliases as $legacy => $target) {
            $exists = class_exists($legacy) || interface_exists($legacy);
            self::assertTrue($exists, "Legacy proxy {$legacy} failed to load.");
            $reflection = new ReflectionClass($legacy);
            self::assertSame($target, $reflection->getName(), "Proxy {$legacy} must alias {$target}.");
        }
    }
}
