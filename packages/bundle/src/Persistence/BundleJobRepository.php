<?php

declare(strict_types=1);

namespace FlexCMS\Bundle\Persistence;

use FlexCMS\Bundle\Data\BundleCursor;
use FlexCMS\Bundle\Data\BundleJob;
use FlexCMS\Bundle\Exceptions\BundleException;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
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
        private ?ConnectionInterface $connection = null,
    ) {}

    public function db(): ConnectionInterface
    {
        return $this->connection ?? DB::connection();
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

    /** @param array<string, mixed> $report */
    public function markCompleted(string $jobId, array $report = [], ?string $bundleSha256 = null): void
    {
        $update = [
            'status' => 'completed',
            'report' => json_encode($report === [] ? new stdClass : $report, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'finished_at' => gmdate('Y-m-d H:i:s.u+00'),
        ];
        if ($bundleSha256 !== null) {
            $update['bundle_sha256'] = $bundleSha256;
        }
        $this->db()->table('bnd_jobs')->where('job_id', strtolower($jobId))->update($update);
    }

    /** @param array<string, mixed> $report */
    public function markFailed(string $jobId, string $errorCode, array $report = []): void
    {
        $payload = ['errorCode' => substr($errorCode, 0, 64)] + $report;
        $this->db()->table('bnd_jobs')->where('job_id', strtolower($jobId))->update([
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
        $normalizedKey = substr($cursorKey, 0, 256);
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
        if ($jobId !== null && $jobId !== '') {
            $existing = $this->findJob($jobId);
            if (! $existing instanceof BundleJob) {
                throw new BundleException('job_not_found', 404, "Bundle job '{$jobId}' not found.");
            }
            if ($existing->installationId !== $ctx->installationId || $existing->siteId !== $ctx->scope->scopeId) {
                throw new BundleException('job_scope_mismatch', 403, "Bundle job '{$jobId}' belongs to a different site.");
            }
            if ($existing->direction !== $direction) {
                throw new BundleException('job_direction_mismatch', 422, "Bundle job '{$jobId}' has direction '{$existing->direction}', expected '{$direction}'.");
            }
            $this->markRunning($existing->jobId, $bundleSha256);

            return $this->findJob($existing->jobId) ?? $existing;
        }

        return $this->createJob($ctx, $direction, $bundleSha256, status: 'running');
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
