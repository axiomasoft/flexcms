<?php

declare(strict_types=1);

namespace Flex\ImportExport\Internal\Export;

use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Storage\Contracts\TenantStorage;
use Flex\ImportExport\Contracts\ExportPublications;
use Flex\ImportExport\Data\Export\ExportManifest;
use Flex\ImportExport\Data\TransferRef;
use Flex\ImportExport\Exceptions\ExportUnavailable;
use Flex\ImportExport\Internal\SessionRuntime;
use Flex\ImportExport\Internal\TransferReferences;
use Flex\Kernel\Support\TypedValue;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Psr\Clock\ClockInterface;

#[Internal]
final readonly class SqlExportPublications implements ExportPublications
{
    public function __construct(
        private Connection $connection,
        private TenantStorage $storage,
        private DataScopeAuthorizer $authorizer,
        private SessionRuntime $runtime,
        private TransferReferences $references,
        private ClockInterface $clock,
        private CurrentExportSchema $schema,
    ) {}

    public function publish(DataScope $scope, TransferRef $transfer, ExportManifest $manifest): void
    {
        if ($this->connection->transactionLevel() !== 0) {
            throw new ExportUnavailable('Export publication requires an independent owner transaction.');
        }

        $this->connection->transaction(function () use ($scope, $transfer, $manifest): void {
            if ($this->connection->getDriverName() === 'pgsql') {
                $this->connection->statement('SET LOCAL TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            }
            $this->runtime->assertCurrent(connection: $this->connection, scope: $scope);
            $verify = new SealedExportParts(connection: $this->connection, storage: $this->storage, authorizer: $this->authorizer, schema: $this->schema);
            $stored = $verify->manifest(scope: $scope, jobId: $transfer->id, published: false);

            if (TypedValue::field(row: $stored, name: 'id') !== $manifest->id || TypedValue::field(row: $stored, name: 'parts_hash') !== $manifest->partsHash
                || TypedValue::field(row: $stored, name: 'schema_hash') !== $manifest->schemaHash || $scope->restoreEpoch !== $manifest->restoreEpoch
                || ! TypedValue::sameMap(left: TypedValue::map(json_decode(TypedValue::text(TypedValue::field(row: $stored, name: 'roster')), true, flags: JSON_THROW_ON_ERROR)), right: JsonDocuments::map($manifest->roster))) {
                throw new ExportUnavailable('Export publication does not address the sealed manifest.');
            }
            $verify->summary(scope: $scope, manifest: $stored);

            if (TypedValue::field(row: $stored, name: 'state') === 'published') {
                return;
            }

            $this->references->enlist(scope: $scope, connection: $this->connection, stamp: JsonDocuments::map($manifest->roster));
            $changed = $this->connection->table('xfer_export_manifests')->where('id', $manifest->id)->where('job_id', $transfer->id)
                ->where('state', 'sealed')->where('parts_hash', $manifest->partsHash)->update(['state' => 'published', 'published_at' => $this->clock->now()]);

            if ($changed !== 1) {
                throw new ExportUnavailable('Export publication could not acknowledge the seal.');
            }
            $this->connection->table('xfer_jobs')->where('id', $transfer->id)->update(['state' => 'completed']);
        });
    }
}
