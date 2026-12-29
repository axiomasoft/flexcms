<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Redirects;

use FlexCMS\Publication\Internal\ScopeContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Persistence adapter over DDL-04 `pub_redirects` (site & locale scoped redirects).
 */
final class RedirectRepository
{
    public function __construct(
        private readonly ?ConnectionInterface $connection = null,
    ) {}

    private function db(): ConnectionInterface
    {
        return $this->connection ?? DB::connection();
    }

    /** @return ?array{id: string, locale: string, sourcePath: string, targetPath: string, statusCode: int, active: bool} */
    public function findActive(object $scope, string $sourcePath, ?string $locale = null): ?array
    {
        $ctx = ScopeContext::from($scope);
        $loc = $locale ?? $ctx->locale;

        $row = $this->db()->table('pub_redirects')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->siteId)
            ->where('locale', $loc)
            ->where('source_path', $sourcePath)
            ->where('is_active', true)
            ->first(['id', 'locale', 'source_path', 'target_path', 'status_code', 'is_active']);

        if ($row === null || ! is_string($row->source_path) || ! is_numeric($row->status_code)) {
            return null;
        }

        return [
            'id' => is_string($row->id) ? $row->id : '',
            'locale' => is_string($row->locale) ? $row->locale : $loc,
            'sourcePath' => $row->source_path,
            'targetPath' => is_string($row->target_path) ? $row->target_path : '',
            'statusCode' => (int) $row->status_code,
            'active' => (bool) $row->is_active,
        ];
    }

    /** @return list<array{id: string, locale: string, sourcePath: string, targetPath: string, statusCode: int, active: bool}> */
    public function listAll(object $scope, ?string $locale = null): array
    {
        $ctx = ScopeContext::from($scope);
        $query = $this->db()->table('pub_redirects')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->siteId);

        if ($locale !== null) {
            $query->where('locale', $locale);
        }

        $rows = $query->orderBy('locale')->orderBy('source_path')
            ->get(['id', 'locale', 'source_path', 'target_path', 'status_code', 'is_active']);

        $out = [];
        foreach ($rows as $row) {
            if (! is_string($row->source_path) || ! is_numeric($row->status_code)) {
                continue;
            }
            $out[] = [
                'id' => is_string($row->id) ? $row->id : '',
                'locale' => is_string($row->locale) ? $row->locale : $ctx->locale,
                'sourcePath' => $row->source_path,
                'targetPath' => is_string($row->target_path) ? $row->target_path : '',
                'statusCode' => (int) $row->status_code,
                'active' => (bool) $row->is_active,
            ];
        }

        return $out;
    }

    public function upsert(
        object $scope,
        string $sourcePath,
        string $targetPath,
        int $statusCode = 301,
        bool $active = true,
        ?string $locale = null,
    ): void {
        $ctx = ScopeContext::from($scope);
        $loc = $locale ?? $ctx->locale;

        $this->db()->statement(
            'INSERT INTO pub_redirects
                (id, installation_id, site_id, locale, source_path, target_path, status_code, is_active, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, clock_timestamp())
             ON CONFLICT (installation_id, site_id, locale, source_path)
             DO UPDATE SET
                target_path = EXCLUDED.target_path,
                status_code = EXCLUDED.status_code,
                is_active = EXCLUDED.is_active',
            [
                (string) Str::uuid7(),
                $ctx->installationId,
                $ctx->siteId,
                $loc,
                $sourcePath,
                $statusCode === 410 ? '' : $targetPath,
                $statusCode,
                $active ? 'true' : 'false',
            ],
        );
    }

    public function delete(object $scope, string $sourcePath, ?string $locale = null): void
    {
        $ctx = ScopeContext::from($scope);
        $loc = $locale ?? $ctx->locale;

        $this->db()->table('pub_redirects')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->siteId)
            ->where('locale', $loc)
            ->where('source_path', $sourcePath)
            ->delete();
    }
}
