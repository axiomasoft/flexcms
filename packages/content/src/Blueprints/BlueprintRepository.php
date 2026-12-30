<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints;

use FlexCMS\Content\Blueprints\Compiler\SchemaSnapshot;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use stdClass;

/**
 * Persistence repository for compiled blueprint definitions (`cms_blueprints`).
 */
final readonly class BlueprintRepository
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    public function upsert(
        ExecutionContext $ctx,
        string $handle,
        TypeDefinition $type,
        SchemaSnapshot $snapshot,
        string $storageMode = 'physical',
    ): void {
        $physicalTable = 'ct_'.$handle;
        $defJson = json_encode($type->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->connection->statement(
            'INSERT INTO cms_blueprints
                (installation_id, handle, physical_table, schema_version, definition_hash, storage_mode, definition_json, compiled_at)
             VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), clock_timestamp())
             ON CONFLICT (installation_id, handle)
             DO UPDATE SET
                physical_table = EXCLUDED.physical_table,
                schema_version = EXCLUDED.schema_version,
                definition_hash = EXCLUDED.definition_hash,
                storage_mode = EXCLUDED.storage_mode,
                definition_json = EXCLUDED.definition_json,
                compiled_at = clock_timestamp()',
            [
                $ctx->installationId,
                $handle,
                $physicalTable,
                $type->schemaVersion,
                $snapshot->digest,
                $storageMode,
                $defJson,
            ],
        );
    }

    /** @return ?array<string, mixed> */
    public function find(ExecutionContext $ctx, string $handle): ?array
    {
        $row = $this->connection->table('cms_blueprints')
            ->where('installation_id', $ctx->installationId)
            ->where('handle', $handle)
            ->first();

        return $row !== null ? $this->mapRow($row) : null;
    }

    /** @return list<array<string, mixed>> */
    public function all(ExecutionContext $ctx): array
    {
        $rows = $this->connection->table('cms_blueprints')
            ->where('installation_id', $ctx->installationId)
            ->orderBy('handle')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->mapRow($row);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function mapRow(stdClass $row): array
    {
        $decoded = json_decode(is_string($row->definition_json ?? null) ? $row->definition_json : '{}', true);

        return [
            'installationId' => $row->installation_id,
            'handle' => $row->handle,
            'physicalTable' => $row->physical_table,
            'schemaVersion' => is_int($row->schema_version ?? null) || is_numeric($row->schema_version ?? null) ? (int) $row->schema_version : 0,
            'definitionHash' => $row->definition_hash,
            'storageMode' => $row->storage_mode,
            'definition' => is_array($decoded) ? $decoded : [],
            'compiledAt' => $row->compiled_at,
        ];
    }
}
