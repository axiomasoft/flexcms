<?php

declare(strict_types=1);

namespace Flex\Bundle\Persistence;

use Flex\Bundle\Data\BundleCursor;
use Flex\Bundle\Data\BundleJob;
use Flex\Bundle\Exceptions\BundleException;
use Flex\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use stdClass;

/**
 * Persistence repository exclusively over `bnd_jobs` and `bnd_cursors`.
 */
final readonly class BundleJobRepository
{
    /** @var list<string> */
    private const array DIRECTIONS = ['export', 'import'];

    /** @var list<string> */
    private const array STATUSES = ['queued', 'running', 'completed', 'failed'];

    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    public function db(): ConnectionInterface
    {
        return $this->connection;
    }

    public function createJob(
        ExecutionContext $ctx,
        string $direction,
        ?string $bundleSha256 = null,
        string $status = 'queued',
        ?string $jobId = null,
    ): BundleJob {
        if (! in_array($direction, self::DIRECTIONS, true)) {
            throw new BundleException('invalid_direction', 422, "Unsupported bundle direction '{$direction}'.");
        }
        if (! in_array($status, self::STATUSES, true)) {
            throw new BundleException('invalid_status', 422, "Unsupported bundle status '{$status}'.");
        }

        $id = $jobId !== null ? strtolower($jobId) : (string) Str::uuid7();
        $now = gmdate('Y-m-d H:i:s.u+00');

        $this->db()->table('bnd_jobs')->insert([
            'job_id' => $id,
            'installation_id' => $ctx->installationId,
            'site_id' => $ctx->scope->scopeId,
            'direction' => $direction,
            'bundle_sha256' => $bundleSha256,
            'status' => $status,
            'report' => null,
            'created_at' => $now,
            'finished_at' => null,
        ]);

        return $this->findJob($id) ?? throw new BundleException('job_create_failed', 500, 'Failed to read created bundle job.');
    }

    public function findJob(string $jobId): ?BundleJob
    {
        $row = $this->db()->table('bnd_jobs')->where('job_id', strtolower($jobId))->first();

        return $row instanceof stdClass ? $this->hydrateJob($row) : null;
    }

    public function lockJob(string $jobId): ?BundleJob
    {
        $row = $this->db()->table('bnd_jobs')->where('job_id', strtolower($jobId))->lockForUpdate()->first();

        return $row instanceof stdClass ? $this->hydrateJob($row) : null;
    }

    public function markRunning(string $jobId, ?string $bundleSha256 = null): void
    {
        $update = [
            'status' => 'running',
        ];
        if ($bundleSha256 !== null) {
            $update['bundle_sha256'] = $bundleSha256;
        }
        $this->db()->table('bnd_jobs')->where('job_id', strtolower($jobId))->update($update);
    }

    public function findIncompleteImportJob(ExecutionContext $ctx, string $bundleSha256): ?BundleJob
    {
        $row = $this->db()->table('bnd_jobs')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('direction', 'import')
            ->where('bundle_sha256', $bundleSha256)
            ->whereIn('status', ['queued', 'running', 'failed'])
            ->orderByDesc('created_at')
            ->first();

        return $row instanceof stdClass ? $this->hydrateJob($row) : null;
    }

    /** @param array<string, mixed> $checkpoint */
    public function saveCheckpoint(string $jobId, array $checkpoint): void
    {
        $normalizedJobId = strtolower($jobId);
        $report = $this->readReportMap($normalizedJobId);
        $report['privateCheckpoint'] = $checkpoint;

        $this->db()->table('bnd_jobs')->where('job_id', $normalizedJobId)->update([
            'report' => json_encode($report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ]);
    }

    /** @param array<string, mixed> $report */
    public function markCompleted(string $jobId, array $report = [], ?string $bundleSha256 = null): void
    {
        $normalizedJobId = strtolower($jobId);
        if (! array_key_exists('privateCheckpoint', $report)) {
            $existing = $this->readReportMap($normalizedJobId);
            if (array_key_exists('privateCheckpoint', $existing)) {
                $report['privateCheckpoint'] = $existing['privateCheckpoint'];
            }
        }

        $update = [
            'status' => 'completed',
            'report' => json_encode($report === [] ? new stdClass : $report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'finished_at' => gmdate('Y-m-d H:i:s.u+00'),
        ];
        if ($bundleSha256 !== null) {
            $update['bundle_sha256'] = $bundleSha256;
        }
        $this->db()->table('bnd_jobs')->where('job_id', $normalizedJobId)->update($update);
    }

    /** @param array<string, mixed> $report */
    public function markFailed(string $jobId, string $errorCode, array $report = []): void
    {
        $normalizedJobId = strtolower($jobId);
        $payload = ['errorCode' => substr($errorCode, 0, 64)] + $report;
        if (! array_key_exists('privateCheckpoint', $payload)) {
            $existing = $this->readReportMap($normalizedJobId);
            if (array_key_exists('privateCheckpoint', $existing)) {
                $payload['privateCheckpoint'] = $existing['privateCheckpoint'];
            }
        }

        $this->db()->table('bnd_jobs')->where('job_id', $normalizedJobId)->where('status', 'running')->update([
            'status' => 'failed',
            'report' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'finished_at' => gmdate('Y-m-d H:i:s.u+00'),
        ]);
    }

    public function findCursor(string $jobId, string $section): ?BundleCursor
    {
        $row = $this->db()->table('bnd_cursors')
            ->where('job_id', strtolower($jobId))
            ->where('section', $section)
            ->first();

        return $row instanceof stdClass ? $this->hydrateCursor($row) : null;
    }

    /** @return list<BundleCursor> */
    public function listCursors(string $jobId): array
    {
        $query = $this->db()->table('bnd_cursors')
            ->where('job_id', strtolower($jobId))
            ->orderBy('section');

        $out = [];
        foreach ($query->get() as $row) {
            $out[] = $this->hydrateCursor($row);
        }

        return $out;
    }

    public function recordCursor(string $jobId, string $section, string $cursorKey): BundleCursor
    {
        $normalizedJobId = strtolower($jobId);
        $normalizedSection = substr($section, 0, 32);
        $normalizedKey = mb_strcut($cursorKey, 0, 256, 'UTF-8');
        $now = gmdate('Y-m-d H:i:s.u+00');

        $this->db()->table('bnd_cursors')->upsert(
            [[
                'job_id' => $normalizedJobId,
                'section' => $normalizedSection,
                'cursor_key' => $normalizedKey,
                'updated_at' => $now,
            ]],
            ['job_id', 'section'],
            ['cursor_key', 'updated_at'],
        );

        return $this->findCursor($normalizedJobId, $normalizedSection)
            ?? throw new BundleException('cursor_write_failed', 500, 'Failed to persist bundle cursor.');
    }

    public function requireOrStartJob(
        ExecutionContext $ctx,
        string $direction,
        ?string $jobId,
        ?string $bundleSha256 = null,
    ): BundleJob {
        $existing = null;
        $inTransaction = $this->db()->transactionLevel() > 0;
        if ($jobId !== null && $jobId !== '') {
            $existing = $inTransaction ? $this->lockJob($jobId) : $this->findJob($jobId);
            if (! $existing instanceof BundleJob) {
                throw new BundleException('job_not_found', 404, "Bundle job '{$jobId}' not found.");
            }
            if ($existing->installationId !== $ctx->installationId || $existing->siteId !== $ctx->scope->scopeId) {
                throw new BundleException('job_scope_mismatch', 403, "Bundle job '{$jobId}' belongs to a different site.");
            }
            if ($existing->direction !== $direction) {
                throw new BundleException('job_direction_mismatch', 422, "Bundle job '{$jobId}' has direction '{$existing->direction}', expected '{$direction}'.");
            }
            if ($existing->bundleSha256 !== null && $bundleSha256 !== null && ! hash_equals($existing->bundleSha256, $bundleSha256)) {
                throw new BundleException('job_bundle_mismatch', 409, "Bundle job '{$jobId}' belongs to a different bundle archive.");
            }
        } elseif ($direction === 'import' && $bundleSha256 !== null && $bundleSha256 !== '') {
            // Serialize the initial lookup even when there is no job row to lock yet.
            if ($inTransaction) {
                $this->db()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
                    'bundle/'.$ctx->installationId.'/'.$ctx->scope->scopeId.'/'.$bundleSha256,
                ]);
            }
            $existing = $this->findIncompleteImportJob($ctx, $bundleSha256);
            if ($inTransaction && $existing instanceof BundleJob) {
                $existing = $this->lockJob($existing->jobId) ?? throw new BundleException('job_not_found', 404, 'Import job disappeared.');
            }
        }

        if (! $existing instanceof BundleJob) {
            return $this->createJob($ctx, $direction, $bundleSha256, status: 'running');
        }
        if ($existing->status === 'completed') {
            return $existing;
        }

        // A crash before the first checkpoint is safe to resume only if no earlier writer left cursors.
        if ($direction === 'import' && ! is_array($existing->report['privateCheckpoint'] ?? null)
            && $this->listCursors($existing->jobId) !== []) {
            throw new BundleException('checkpoint_unavailable', 409, 'Cannot resume an import from cursors alone.');
        }
        $this->markRunning($existing->jobId, $bundleSha256);

        return $this->findJob($existing->jobId) ?? $existing;
    }

    /** @return array<string, mixed> */
    private function readReportMap(string $normalizedJobId): array
    {
        $row = $this->db()->table('bnd_jobs')->where('job_id', $normalizedJobId)->first(['report']);
        if (! $row instanceof stdClass || ! is_string($row->report ?? null)) {
            return [];
        }
        $decoded = json_decode($row->report, true);
        if (! is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }

    private function hydrateJob(stdClass $row): BundleJob
    {
        $report = null;
        if (is_string($row->report ?? null)) {
            $decoded = json_decode($row->report, true);
            if (is_array($decoded)) {
                $report = [];
                foreach ($decoded as $k => $v) {
                    $report[(string) $k] = $v;
                }
            }
        }

        return new BundleJob(
            jobId: is_string($row->job_id ?? null) ? $row->job_id : '',
            installationId: is_string($row->installation_id ?? null) ? $row->installation_id : '',
            siteId: is_string($row->site_id ?? null) ? $row->site_id : '',
            direction: is_string($row->direction ?? null) ? $row->direction : '',
            bundleSha256: is_string($row->bundle_sha256 ?? null) ? $row->bundle_sha256 : null,
            status: is_string($row->status ?? null) ? $row->status : '',
            report: $report,
            createdAt: is_string($row->created_at ?? null) ? $row->created_at : '',
            finishedAt: is_string($row->finished_at ?? null) ? $row->finished_at : null,
        );
    }

    private function hydrateCursor(stdClass $row): BundleCursor
    {
        return new BundleCursor(
            jobId: is_string($row->job_id ?? null) ? $row->job_id : '',
            section: is_string($row->section ?? null) ? $row->section : '',
            cursorKey: is_string($row->cursor_key ?? null) ? $row->cursor_key : '',
            updatedAt: is_string($row->updated_at ?? null) ? $row->updated_at : '',
        );
    }
}
