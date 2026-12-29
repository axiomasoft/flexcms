<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Packman\Attributes\Internal;
use Tenant\Postgres\ArchiveManifest;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Exceptions\ArchiveUnverified;
use Tenant\Postgres\Internal\Database\DbRow;

/** @internal Verifies recorded and delete-prerequisite archive manifests against the owning catalog row and archive store. */
#[Internal]
final readonly class ArchiveVerifier
{
    public function __construct(
        private LifecycleOperations $operations,
        private ?ArchiveStore $archives,
    ) {}

    public function verifyForDelete(object $operation): ArchiveManifest
    {
        $exportRefRaw = DbRow::optStr($operation, 'export_ref');
        if ($exportRefRaw === null) {
            throw new ArchiveUnverified('archive_unverified: retention requires original export');
        }
        $ref = CatalogPayloadDecoder::exportRef($exportRefRaw);
        $export = $this->operations->find($ref->operation->operationId);
        $resourceRef = DbRow::str($operation, 'resource_ref');
        $incarnation = DbRow::str($operation, 'incarnation');
        if (DbRow::str($export, 'kind') !== 'export'
            || DbRow::str($export, 'status') !== OperationStatus::Succeeded->value
            || DbRow::optStr($export, 'export_id') !== $ref->exportId
            || DbRow::str($export, 'key_namespace') !== $ref->operation->namespace
            || DbRow::str($export, 'resource_ref') !== $resourceRef
            || DbRow::str($export, 'incarnation') !== $incarnation
            || $ref->operation->resourceRef !== $resourceRef
            || $ref->operation->incarnation !== $incarnation
            || DbRow::str($export, 'route_revision') !== DbRow::str($operation, 'route_revision')
            || DbRow::str($export, 'recovery_generation') !== DbRow::str($operation, 'recovery_generation')) {
            throw new ArchiveUnverified('archive_unverified: original export binding differs');
        }
        // Preserve the source guarantee: a newer interrupted export invalidates older readiness.
        if ($this->operations->table()
            ->where('resource_ref', $resourceRef)
            ->where('incarnation', $incarnation)
            ->where('kind', 'export')
            ->where('id', '>', DbRow::str($export, 'id'))
            ->exists()) {
            throw new ArchiveUnverified('archive_unverified: newer export supersedes original readiness');
        }

        return $this->verifyRecorded($export);
    }

    public function verifyRecorded(object $operation): ArchiveManifest
    {
        $manifestJson = DbRow::optStr($operation, 'manifest');
        if ($manifestJson === null) {
            throw new ArchiveUnverified('archive_unverified: manifest unavailable');
        }
        $manifest = CatalogPayloadDecoder::manifest($manifestJson);
        $this->assertMatches($operation, $manifest);

        return $manifest;
    }

    public function assertMatches(object $operation, ArchiveManifest $manifest): void
    {
        if ($manifest->operationId !== DbRow::str($operation, 'id')
            || $manifest->exportId !== DbRow::optStr($operation, 'export_id')
            || $manifest->resourceRef !== DbRow::str($operation, 'resource_ref')
            || $manifest->incarnation !== DbRow::str($operation, 'incarnation')
            || $manifest->routeRevision !== DbRow::str($operation, 'route_revision')
            || $manifest->recoveryGeneration !== DbRow::str($operation, 'recovery_generation')
            || $manifest->destinationRef !== DbRow::optStr($operation, 'destination_ref')
            || $this->archives === null
            || ! $this->archives->verify($manifest)) {
            throw new ArchiveUnverified('archive_unverified: bytes or original ownership differ');
        }
    }
}
