<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Redirects;

use FlexCMS\Sites\SiteScope;
use Illuminate\Support\Facades\DB;

/**
 * Persistence adapter over `pub_redirects` (site-scoped manual redirects).
 */
final class RedirectRepository
{
    /** @return ?array{sourcePath: string, targetUrl: ?string, statusCode: int, active: bool, note: ?string} */
    public function findActive(SiteScope $scope, string $sourcePath): ?array
    {
        $row = DB::table('pub_redirects')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('source_path', $sourcePath)
            ->where('active', true)
            ->first(['source_path', 'target_url', 'status_code', 'active', 'note']);

        if ($row === null || ! is_string($row->source_path) || ! is_int($row->status_code)) {
            return null;
        }

        return [
            'sourcePath' => $row->source_path,
            'targetUrl' => is_string($row->target_url) ? $row->target_url : null,
            'statusCode' => $row->status_code,
            'active' => (bool) $row->active,
            'note' => is_string($row->note) ? $row->note : null,
        ];
    }

    /** @return list<array{sourcePath: string, targetUrl: ?string, statusCode: int, active: bool, note: ?string}> */
    public function listAll(SiteScope $scope): array
    {
        $rows = DB::table('pub_redirects')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->orderBy('source_path')
            ->get(['source_path', 'target_url', 'status_code', 'active', 'note']);

        $out = [];
        foreach ($rows as $row) {
            if (! is_string($row->source_path) || ! is_int($row->status_code)) {
                continue;
            }
            $out[] = [
                'sourcePath' => $row->source_path,
                'targetUrl' => is_string($row->target_url) ? $row->target_url : null,
                'statusCode' => $row->status_code,
                'active' => (bool) $row->active,
                'note' => is_string($row->note) ? $row->note : null,
            ];
        }

        return $out;
    }

    public function upsert(
        SiteScope $scope,
        string $sourcePath,
        ?string $targetUrl,
        int $statusCode = 301,
        bool $active = true,
        ?string $note = null,
    ): void {
        $now = now();
        DB::table('pub_redirects')->updateOrInsert(
            [
                'installation_id' => $scope->installationId,
                'site_id' => $scope->siteId,
                'source_path' => $sourcePath,
            ],
            [
                'target_url' => $statusCode === 410 ? null : $targetUrl,
                'status_code' => $statusCode,
                'active' => $active,
                'note' => $note,
                'updated_at' => $now,
                'created_at' => $now,
            ],
        );
    }

    public function delete(SiteScope $scope, string $sourcePath): void
    {
        DB::table('pub_redirects')
            ->where('installation_id', $scope->installationId)
            ->where('site_id', $scope->siteId)
            ->where('source_path', $sourcePath)
            ->delete();
    }
}
