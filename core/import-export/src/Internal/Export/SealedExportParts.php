<?php

declare(strict_types=1);

namespace Flex\ImportExport\Internal\Export;

use Flex\Foundation\Data\Contracts\DataScopeAuthorizer;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\FieldSelection;
use Flex\Foundation\Data\Data\RecordRef;
use Flex\Foundation\Data\Enums\FieldUse;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Storage\Contracts\TenantStorage;
use Flex\ImportExport\Exceptions\ExportUnavailable;
use Flex\ImportExport\Internal\SessionIdentity;
use Flex\Kernel\Support\TypedValue;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Internal;
use Throwable;

#[Internal]
final readonly class SealedExportParts
{
    public function __construct(
        private ConnectionInterface $connection,
        private TenantStorage $storage,
        private DataScopeAuthorizer $authorizer,
        private ?CurrentExportSchema $schema,
    ) {}

    /** @param list<string> $fields */
    public function authorize(DataScope $scope, string $entity, string $id, FieldUse $use, array $fields = []): void
    {
        if (! $this->authorizer->authorize(scope: $scope, record: new RecordRef(entity: $entity, id: $id), fields: new FieldSelection($fields), use: $use)->allowed) {
            throw new ExportUnavailable('Export is unavailable under current policy.');
        }
    }

    public function manifest(DataScope $scope, string $jobId, bool $published): object
    {
        if (! $this->storage->capabilities()->export) {
            throw new ExportUnavailable('Export storage is unavailable.');
        }
        $job = $this->connection->table('xfer_jobs')->where('id', $jobId)->where('mode', 'export')->first()
            ?? throw new ExportUnavailable('Export job is unavailable.');
        SessionIdentity::assertScope(job: $job, scope: $scope);

        if ($published && TypedValue::field(row: $job, name: 'state') !== 'completed') {
            throw new ExportUnavailable('Export completion is unavailable.');
        }
        $this->authorize(scope: $scope, entity: 'import-export.transfer', id: $jobId, use: FieldUse::Read);

        $manifest = $this->connection->table('xfer_export_manifests')->where('job_id', $jobId)
            ->whereIn('state', $published ? ['published'] : ['sealed', 'published'])->first()
            ?? throw new ExportUnavailable('Export manifest is unavailable.');

        if (! hash_equals(TypedValue::text(TypedValue::field(row: $manifest, name: 'restore_epoch')), $scope->restoreEpoch)
            || ! hash_equals(TypedValue::text(TypedValue::field(row: $manifest, name: 'schema_hash')), TypedValue::text(TypedValue::field(row: $job, name: 'schema_hash')))) {
            throw new ExportUnavailable('Export scope or schema has changed.');
        }
        $this->authorize(scope: $scope, entity: 'import-export.manifest', id: TypedValue::text(TypedValue::field(row: $manifest, name: 'id')), use: FieldUse::Export);
        $this->assertSchema(scope: $scope, manifest: $manifest);

        return $manifest;
    }

    /** @return array{manifestId: string, partsHash: string, parts: list<array{number: string, sha256: string, byteLength: int, records: int}>} */
    public function summary(DataScope $scope, object $manifest): array
    {
        $id = TypedValue::text(TypedValue::field(row: $manifest, name: 'id'));
        $partsHash = TypedValue::text(TypedValue::field(row: $manifest, name: 'parts_hash'));
        $parts = [];
        $identity = [];
        foreach ($this->connection->table('xfer_export_parts')->where('manifest_id', $id)->orderBy('part_no')->get() as $part) {
            $number = TypedValue::text(TypedValue::field(row: $part, name: 'part_no'));
            $hash = TypedValue::text(TypedValue::field(row: $part, name: 'hash'));
            $length = TypedValue::integer(TypedValue::field(row: $part, name: 'byte_length'));

            if ($number !== (string) count($parts)) {
                throw new ExportUnavailable('Export part roster is incomplete.');
            }
            $records = 0;
            $this->verifyBytes(scope: $scope, part: $part, count: $records);
            $parts[] = ['number' => $number, 'sha256' => $hash, 'byteLength' => $length, 'records' => $records];
            $identity[] = "{$number}:{$hash}:{$length}";
        }

        if ($parts === [] || ! hash_equals($partsHash, hash('sha256', implode("\n", $identity)))) {
            throw new ExportUnavailable('Export part roster digest failed.');
        }
        $this->authorize(scope: $scope, entity: 'import-export.manifest', id: $id, use: FieldUse::Export);
        $this->assertSchema(scope: $scope, manifest: $manifest);

        return ['manifestId' => $id, 'partsHash' => $partsHash, 'parts' => $parts];
    }

    public function assertSchema(DataScope $scope, object $manifest): void
    {
        $this->schema?->assertCurrent(
            scope: $scope,
            expected: TypedValue::text(TypedValue::field(row: $manifest, name: 'schema_hash')),
            roster: JsonDocuments::capture(json_decode(TypedValue::text(TypedValue::field(row: $manifest, name: 'roster')), true, flags: JSON_THROW_ON_ERROR)),
        );
    }

    public function verifyBytes(DataScope $scope, object $part, int &$count = 0): string
    {
        try {
            $bytes = $this->storage->disk()->get(TypedValue::text(TypedValue::field(row: $part, name: 'immutable_ref')));
        } catch (Throwable $error) {
            throw new ExportUnavailable('Immutable export part could not be read.', previous: $error);
        }

        if (TypedValue::field(row: $part, name: 'state') !== 'verified' || ! is_string($bytes)
            || strlen($bytes) !== TypedValue::integer(TypedValue::field(row: $part, name: 'byte_length'))
            || ! hash_equals(TypedValue::text(TypedValue::field(row: $part, name: 'hash')), hash('sha256', $bytes))) {
            throw new ExportUnavailable('Immutable export part verification failed.');
        }

        $count = 0;
        foreach (explode("\n", rtrim($bytes, "\n")) as $line) {
            if ($line === '') {
                continue;
            }
            $record = TypedValue::map(json_decode($line, true, flags: JSON_THROW_ON_ERROR));
            $fields = TypedValue::map($record['values'] ?? null);
            $this->authorize(scope: $scope, entity: TypedValue::text($record['entity'] ?? null), id: TypedValue::text($record['externalId'] ?? null), use: FieldUse::Export, fields: array_keys($fields));
            $count++;
        }

        $counts = TypedValue::map(json_decode(TypedValue::text(TypedValue::field(row: $part, name: 'row_counts')), true, flags: JSON_THROW_ON_ERROR));

        if ($count !== ($counts['records'] ?? null)) {
            throw new ExportUnavailable('Export row count does not match its receipt.');
        }

        return $bytes;
    }
}
