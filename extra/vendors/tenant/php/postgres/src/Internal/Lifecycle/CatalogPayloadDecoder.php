<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use LogicException;
use Packman\Attributes\Internal;
use Tenant\Postgres\ArchiveManifest;
use Tenant\Postgres\ExportRef;
use Tenant\Postgres\OperationRef;

/** @internal Decodes serialized lifecycle JSON payloads (ArchiveManifest and ExportRef) from catalog rows or manifest files. */
#[Internal]
final class CatalogPayloadDecoder
{
    public static function manifest(string $json): ArchiveManifest
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new LogicException('Archive manifest JSON must decode to an object.');
        }

        $exportId = $decoded['exportId'] ?? null;
        $operationId = $decoded['operationId'] ?? null;
        $resourceRef = $decoded['resourceRef'] ?? null;
        $incarnation = $decoded['incarnation'] ?? null;
        $routeRevision = $decoded['routeRevision'] ?? null;
        $recoveryGeneration = $decoded['recoveryGeneration'] ?? null;
        $destinationRef = $decoded['destinationRef'] ?? null;
        $sha256 = $decoded['sha256'] ?? null;
        $sizeBytes = $decoded['sizeBytes'] ?? null;

        if (! is_string($exportId)
            || ! is_string($operationId)
            || ! is_string($resourceRef)
            || ! is_string($incarnation)
            || ! is_string($routeRevision)
            || ! is_string($recoveryGeneration)
            || ! is_string($destinationRef)
            || ! is_string($sha256)
            || ! is_int($sizeBytes)) {
            throw new LogicException('Archive manifest payload is malformed.');
        }

        return new ArchiveManifest(
            $exportId,
            $operationId,
            $resourceRef,
            $incarnation,
            $routeRevision,
            $recoveryGeneration,
            $destinationRef,
            $sha256,
            $sizeBytes,
        );
    }

    public static function exportRef(string $json): ExportRef
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new LogicException('Export reference JSON must decode to an object.');
        }

        $exportId = $decoded['exportId'] ?? null;
        $operation = $decoded['operation'] ?? null;
        if (! is_string($exportId) || ! is_array($operation)) {
            throw new LogicException('Export reference payload is malformed.');
        }

        $namespace = $operation['namespace'] ?? null;
        $operationId = $operation['operationId'] ?? null;
        $resourceRef = $operation['resourceRef'] ?? null;
        $incarnation = $operation['incarnation'] ?? null;

        if (! is_string($namespace)
            || ! is_string($operationId)
            || ! is_string($resourceRef)
            || ! is_string($incarnation)) {
            throw new LogicException('Export operation payload is malformed.');
        }

        return new ExportRef(
            $exportId,
            new OperationRef($namespace, $operationId, $resourceRef, $incarnation),
        );
    }
}
