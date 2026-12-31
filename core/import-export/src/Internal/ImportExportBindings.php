<?php

declare(strict_types=1);

namespace Flex\ImportExport\Internal;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\ProviderEffectLedger;
use Flex\Foundation\Context\Contracts\ScopeAdmission;
use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Foundation\Contracts\ModuleReferences;
use Flex\Foundation\Foundation\Contracts\ReferenceAdmission;
use Flex\Foundation\Storage\Contracts\TenantStorage;
use Flex\ImportExport\Contracts\ExportPublications;
use Flex\ImportExport\Contracts\ExportSchemaWitness;
use Flex\ImportExport\Contracts\ImportExportFactory;
use Flex\ImportExport\Contracts\TransferResultReader;
use Flex\ImportExport\Data\TransferLimits;
use Flex\ImportExport\Internal\Export\CurrentExportSchema;
use Flex\ImportExport\Internal\Export\SqlExportPublications;
use Flex\ImportExport\Internal\Transfer\SqlTransferResultReader;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

/** Composes the public session factory with the package-owned executors. */
#[Internal]
final class ImportExportBindings
{
    public static function register(Application $app): void
    {
        $app->scoped(TransferModuleReferences::class, static fn (Application $app): TransferModuleReferences => new TransferModuleReferences(
            connections: $app->make(DatabaseManager::class), current: $app->make(CurrentWorkScope::class),
        ));
        $app->tag([TransferModuleReferences::class], ModuleReferences::class);
        $app->scoped(TransferReferences::class, static fn (Application $app): TransferReferences => new TransferReferences(
            admission: $app->make(ReferenceAdmission::class), effects: $app->make(ProviderEffectLedger::class), tickets: $app->make(ScopeAdmission::class), clock: $app->make(ClockInterface::class),
        ));
        $app->scoped(CurrentExportSchema::class, static fn (Application $app): CurrentExportSchema => new CurrentExportSchema(
            static fn (): ?ExportSchemaWitness => $app->bound(ExportSchemaWitness::class) ? $app->make(ExportSchemaWitness::class) : null,
        ));
        $app->scoped(TransferResultReader::class, static fn (Application $app): TransferResultReader => new SqlTransferResultReader(
            connection: $app->make(DatabaseManager::class)->connection(),
            authorizer: $app->make(DataScopeAuthorizer::class),
            runtime: new SessionRuntime($app->make(CurrentWorkScope::class)),
            storage: $app->make(TenantStorage::class),
            schema: $app->make(CurrentExportSchema::class),
        ));
        $app->scoped(ExportPublications::class, static fn (Application $app): ExportPublications => new SqlExportPublications(
            connection: $app->make(DatabaseManager::class)->connection(),
            storage: $app->make(TenantStorage::class),
            authorizer: $app->make(DataScopeAuthorizer::class),
            runtime: new SessionRuntime($app->make(CurrentWorkScope::class)),
            references: $app->make(TransferReferences::class),
            clock: $app->make(ClockInterface::class),
            schema: $app->make(CurrentExportSchema::class),
        ));
        $app->scoped(ImportExportFactory::class, static function (Application $app): SqlImportExportFactory {
            $options = $app->make(ImportExportOptions::class);

            return new SqlImportExportFactory(
                database: $app->make(DatabaseManager::class),
                runtime: new SessionRuntime($app->make(CurrentWorkScope::class)),
                authorizer: $app->make(DataScopeAuthorizer::class),
                clock: $app->make(ClockInterface::class),
                storage: $app->make(TenantStorage::class),
                references: $app->make(TransferReferences::class),
                schema: $app->make(CurrentExportSchema::class),
                limits: new TransferLimits(maxRecordBytes: $options->limitsMaxRecordBytes, maxFields: $options->limitsMaxFields, batchRows: $options->limitsBatchRows, maxMemoryMiB: $options->limitsMaxMemoryMiB),
            );
        });
    }
}
