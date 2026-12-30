<?php

declare(strict_types=1);

namespace FlexCMS\Migrate\Persistence;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Migrate\Data\MigrationCursor;
use FlexCMS\Migrate\Data\MigrationJob;
use FlexCMS\Migrate\Exceptions\MigrateException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Persistence repository exclusively over `mig_jobs` and `mig_cursors`.
 */
final readonly class MigrationJobRepository
{
    /** @var list<string> */
    private const array SOURCE_KINDS = ['site_bundle_v2', 'wordpress_wxr', 'bitrix', 'commerceml_1c'];

    /** @var list<string> */
    private const array DIRECTIONS = ['import', 'export'];

    public function __construct(
        private ?ConnectionInterface $connection = null,
    ) {}

    public function db(): ConnectionInterface
    {
        return $this->connection ?? DB::connection();
    }

    public function createJob(
        ExecutionContext $ctx,
        string $sourceKind,
        string $direction,
        string $startedBy,
        ?string $bundleDigest = null,
        string $status = 'pending',
        ?string $jobId = null,
    ): MigrationJob {
        if (! in_array($sourceKind, self::SOURCE_KINDS, true)) {
            throw new MigrateException('invalid_source_kind', 422, "Unsupported migration source_kind '{$sourceKind}'.");
        }
        if (! in_array($direction, self::DIRECTIONS, true)) {
            throw new MigrateException('invalid_direction', 422, "Unsupported migration direction '{$direction}'.");
        }

        $id = $jobId !== null ? strtolower($jobId) : (string) Str::uuid7();
        $now = gmdate('Y-m-d H:i:s.u+00');

        $this->db()->table('mig_jobs')->insert([
            'id' => $id,
            'installation_id' => $ctx->installationId,
            'site_id' => $ctx->scope->scopeId,
            'source_kind' => $sourceKind,
            'direction' => $direction,
            'status' => $status,
            'bundle_digest' => $bundleDigest,
            'stats_json' => '{}',
            'error_code' => null,
            'started_by' => $startedBy,
            'created_at' => $now,
            'finished_at' => null,
        ]);

        return $this->findJob($id) ?? throw new MigrateException('job_create_failed', 500, 'Failed to read created migration job.');
    }

    public function findJob(string $jobId): ?MigrationJob
    {
        $row = $this->db()->table('mig_jobs')->where('id', strtolower($jobId))->first();

        return $row instanceof stdClass ? $this->hydrateJob($row) : null;
    }

    public function markRunning(string $jobId, ?string $bundleDigest = null): void
    {
        $update = [
            'status' => 'running',
            'error_code' => null,
        ];
        if ($bundleDigest !== null) {
            $update['bundle_digest'] = $bundleDigest;
        }
        $this->db()->table('mig_jobs')->where('id', strtolower($jobId))->update($update);
    }

    /** @param array<string, mixed> $stats */
    public function markCompleted(string $jobId, array $stats = [], ?string $bundleDigest = null): void
    {
        $update = [
            'status' => 'completed',
            'stats_json' => json_encode($stats === [] ? new stdClass : $stats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'error_code' => null,
            'finished_at' => gmdate('Y-m-d H:i:s.u+00'),
        ];
        if ($bundleDigest !== null) {
            $update['bundle_digest'] = $bundleDigest;
        }
        $this->db()->table('mig_jobs')->where('id', strtolower($jobId))->update($update);
    }

    /** @param array<string, mixed> $stats */
    public function markFailed(string $jobId, string $errorCode, array $stats = []): void
    {
        $this->db()->table('mig_jobs')->where('id', strtolower($jobId))->update([
            'status' => 'failed',
            'error_code' => substr($errorCode, 0, 64),
            'stats_json' => json_encode($stats === [] ? new stdClass : $stats, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'finished_at' => gmdate('Y-m-d H:i:s.u+00'),
        ]);
    }

    public function findCursor(string $jobId, string $entityKind, string $externalId): ?MigrationCursor
    {
        $row = $this->db()->table('mig_cursors')
            ->where('job_id', strtolower($jobId))
            ->where('entity_kind', $entityKind)
            ->where('external_id', $externalId)
            ->first();

        return $row instanceof stdClass ? $this->hydrateCursor($row) : null;
    }

    /** @return list<MigrationCursor> */
    public function listCursors(string $jobId, ?string $entityKind = null): array
    {
        $query = $this->db()->table('mig_cursors')
            ->where('job_id', strtolower($jobId))
            ->orderBy('entity_kind')
            ->orderBy('external_id');

        if ($entityKind !== null) {
            $query->where('entity_kind', $entityKind);
        }

        $out = [];
        foreach ($query->get() as $row) {
            $out[] = $this->hydrateCursor($row);
        }

        return $out;
    }

    public function recordCursor(
        string $jobId,
        string $entityKind,
        string $externalId,
        string $localId,
        string $payloadHash,
    ): MigrationCursor {
        $existing = $this->findCursor($jobId, $entityKind, $externalId);
        if ($existing instanceof MigrationCursor) {
            return $existing;
        }

        $now = gmdate('Y-m-d H:i:s.u+00');
        $this->db()->table('mig_cursors')->insertOrIgnore([
            'job_id' => strtolower($jobId),
            'entity_kind' => substr($entityKind, 0, 64),
            'external_id' => substr($externalId, 0, 191),
            'local_id' => substr($localId, 0, 191),
            'payload_hash' => $payloadHash,
            'migrated_at' => $now,
        ]);

        return $this->findCursor($jobId, $entityKind, $externalId)
            ?? throw new MigrateException('cursor_write_failed', 500, 'Failed to persist migration cursor.');
    }

    public function requireOrStartJob(
        ExecutionContext $ctx,
        string $sourceKind,
        string $direction,
        string $startedBy,
        ?string $jobId,
        ?string $bundleDigest = null,
    ): MigrationJob {
        if ($jobId !== null && $jobId !== '') {
            $existing = $this->findJob($jobId);
            if (! $existing instanceof MigrationJob) {
                throw new MigrateException('job_not_found', 404, "Migration job '{$jobId}' not found.");
            }
            if ($existing->installationId !== $ctx->installationId || $existing->siteId !== $ctx->scope->scopeId) {
                throw new MigrateException('job_scope_mismatch', 403, "Migration job '{$jobId}' belongs to a different site.");
            }
            if ($existing->sourceKind !== $sourceKind) {
                throw new MigrateException('job_source_mismatch', 422, "Migration job '{$jobId}' has source_kind '{$existing->sourceKind}', expected '{$sourceKind}'.");
            }
            $this->markRunning($existing->id, $bundleDigest);

            return $this->findJob($existing->id) ?? $existing;
        }

        return $this->createJob($ctx, $sourceKind, $direction, $startedBy, $bundleDigest, status: 'running');
    }

    private function hydrateJob(stdClass $row): MigrationJob
    {
        $rawStats = is_string($row->stats_json ?? null) ? json_decode($row->stats_json, true) : [];
        $stats = [];
        if (is_array($rawStats)) {
            foreach ($rawStats as $k => $v) {
                $stats[(string) $k] = $v;
            }
        }

        return new MigrationJob(
            id: is_string($row->id ?? null) ? $row->id : '',
            installationId: is_string($row->installation_id ?? null) ? $row->installation_id : '',
            siteId: is_string($row->site_id ?? null) ? $row->site_id : '',
            sourceKind: is_string($row->source_kind ?? null) ? $row->source_kind : '',
            direction: is_string($row->direction ?? null) ? $row->direction : '',
            status: is_string($row->status ?? null) ? $row->status : '',
            bundleDigest: is_string($row->bundle_digest ?? null) ? $row->bundle_digest : null,
            stats: $stats,
            errorCode: is_string($row->error_code ?? null) ? $row->error_code : null,
            startedBy: is_string($row->started_by ?? null) ? $row->started_by : '',
            createdAt: is_string($row->created_at ?? null) ? $row->created_at : '',
            finishedAt: is_string($row->finished_at ?? null) ? $row->finished_at : null,
        );
    }

    private function hydrateCursor(stdClass $row): MigrationCursor
    {
        return new MigrationCursor(
            jobId: is_string($row->job_id ?? null) ? $row->job_id : '',
            entityKind: is_string($row->entity_kind ?? null) ? $row->entity_kind : '',
            externalId: is_string($row->external_id ?? null) ? $row->external_id : '',
            localId: is_string($row->local_id ?? null) ? $row->local_id : '',
            payloadHash: is_string($row->payload_hash ?? null) ? $row->payload_hash : '',
            migratedAt: is_string($row->migrated_at ?? null) ? $row->migrated_at : '',
        );
    }
}
