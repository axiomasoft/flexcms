<?php

declare(strict_types=1);

/**
 * Loads all 27 deprecated FlexCMS\Delivery\Schema\* -> CoreX\Schema\* class aliases
 * for static analysis (PHPStan bootstrapFiles).
 */
require_once __DIR__.'/Contracts/VendorMigrationResolver.php';
require_once __DIR__.'/PgCatalogIntrospector.php';
require_once __DIR__.'/CatalogSnapshotDiffer.php';
require_once __DIR__.'/CatalogDeltaValidator.php';
require_once __DIR__.'/SqlTokenLexer.php';
require_once __DIR__.'/MigrationStaticAnalyzer.php';
require_once __DIR__.'/MigrationInspector.php';
require_once __DIR__.'/PlanIndexValidator.php';
require_once __DIR__.'/ApplySchema.php';
require_once __DIR__.'/CompareSchema.php';
require_once __DIR__.'/PlanSchema.php';
require_once __DIR__.'/SchemaGroupExecutor.php';
require_once __DIR__.'/SchemaLockGuard.php';
require_once __DIR__.'/DisposableDatabaseGuard.php';
require_once __DIR__.'/SchemaCatalogSnapshot.php';
require_once __DIR__.'/SchemaComposition.php';
require_once __DIR__.'/SchemaDiff.php';
require_once __DIR__.'/SchemaExecutionHooks.php';
require_once __DIR__.'/SchemaPlan.php';
require_once __DIR__.'/SchemaPolicy.php';
require_once __DIR__.'/SchemaReport.php';
require_once __DIR__.'/Exceptions/SchemaException.php';
require_once __DIR__.'/Exceptions/SchemaDriftException.php';
require_once __DIR__.'/Exceptions/SchemaLockTimeoutException.php';
require_once __DIR__.'/Exceptions/SchemaPlanException.php';
require_once __DIR__.'/Exceptions/SchemaSplitConnectionException.php';
require_once __DIR__.'/Exceptions/UnsafeDatabaseResetException.php';
