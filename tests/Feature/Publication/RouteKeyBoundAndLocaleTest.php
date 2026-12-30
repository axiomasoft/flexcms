<?php

declare(strict_types=1);

namespace Tests\Feature\Publication;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Publication\Routes\CompileRoutes;
use Illuminate\Database\QueryException;

final class RouteKeyBoundAndLocaleTest extends PublicationTestCase
{
    public function test_path_over_1536_bytes_is_rejected_by_check_and_normalizer(): void
    {
        $ctx = $this->makeContext();
        $conn = $this->conn();

        $exact1536 = '/'.str_repeat('a', 1535);
        $over1537 = '/'.str_repeat('a', 1536);

        self::assertSame(1536, strlen(CompileRoutes::normalizeRequestPath($exact1536)['normalized']));

        try {
            CompileRoutes::normalizeRequestPath($over1537);
            self::fail('Expected path_too_long.');
        } catch (PublicationException $e) {
            self::assertSame('path_too_long', $e->errorCode);
        }

        $this->seedReleaseRow($ctx, 1);

        // Exact 1536B succeeds in PG
        $conn->statement(
            'INSERT INTO pub_routes (installation_id, site_id, locale, release_no, normalized_path, owner, target, kind, indexable)
             VALUES (?, ?, ?, 1, ?, ?, ?, ?, true)',
            [$ctx->installationId, $ctx->scope->scopeId, 'ru', $exact1536, 'cms.page', 'doc-ok', 'canonical'],
        );

        // 1537B rejected by CHECK pub_routes_path_ck
        try {
            $conn->statement(
                'INSERT INTO pub_routes (installation_id, site_id, locale, release_no, normalized_path, owner, target, kind, indexable)
                 VALUES (?, ?, ?, 1, ?, ?, ?, ?, true)',
                [$ctx->installationId, $ctx->scope->scopeId, 'ru', $over1537, 'cms.page', 'doc-long', 'canonical'],
            );
            self::fail('Expected PG CHECK failure for path > 1536 bytes.');
        } catch (QueryException $e) {
            self::assertSame('23514', $e->getCode());
        }
    }

    public function test_nfd_path_rejected_by_pg_nfc_check(): void
    {
        $ctx = $this->makeContext();
        $conn = $this->conn();
        $this->seedReleaseRow($ctx, 1);

        $nfdPath = "/cafe\u{0301}";
        try {
            $conn->statement(
                'INSERT INTO pub_routes (installation_id, site_id, locale, release_no, normalized_path, owner, target, kind, indexable)
                 VALUES (?, ?, ?, 1, ?, ?, ?, ?, true)',
                [$ctx->installationId, $ctx->scope->scopeId, 'ru', $nfdPath, 'cms.page', 'doc-nfd', 'canonical'],
            );
            self::fail('Expected PG CHECK failure for NFD normalized_path.');
        } catch (QueryException $e) {
            self::assertSame('23514', $e->getCode());
        }

        // NFC form succeeds
        $conn->statement(
            'INSERT INTO pub_routes (installation_id, site_id, locale, release_no, normalized_path, owner, target, kind, indexable)
             VALUES (?, ?, ?, 1, ?, ?, ?, ?, true)',
            [$ctx->installationId, $ctx->scope->scopeId, 'ru', '/café', 'cms.page', 'doc-nfc', 'canonical'],
        );
        self::assertSame(1, $conn->table('pub_routes')->where('normalized_path', '/café')->count());
    }

    public function test_cross_locale_duplicate_about_rejected_by_external_unique_index(): void
    {
        $ctx = $this->makeContext();
        $conn = $this->conn();
        $this->seedReleaseRow($ctx, 1);

        $conn->statement(
            'INSERT INTO pub_routes (installation_id, site_id, locale, release_no, normalized_path, owner, target, kind, indexable)
             VALUES (?, ?, ?, 1, ?, ?, ?, ?, true)',
            [$ctx->installationId, $ctx->scope->scopeId, 'ru', '/about', 'cms.page', 'doc-ru', 'canonical'],
        );

        try {
            $conn->statement(
                'INSERT INTO pub_routes (installation_id, site_id, locale, release_no, normalized_path, owner, target, kind, indexable)
                 VALUES (?, ?, ?, 1, ?, ?, ?, ?, true)',
                [$ctx->installationId, $ctx->scope->scopeId, 'en', '/about', 'cms.page', 'doc-en', 'canonical'],
            );
            self::fail('Expected PG UNIQUE violation pub_routes_external_uq for duplicate /about across locales.');
        } catch (QueryException $e) {
            self::assertSame('23505', $e->getCode());
            self::assertStringContainsString('pub_routes_external_uq', $e->getMessage());
        }
    }

    private function seedReleaseRow(ExecutionContext $ctx, int $releaseNo): void
    {
        $this->conn()->statement(
            'INSERT INTO pub_releases
                (installation_id, site_id, release_no, base_release_no, operation_key, input_hash, subject_id, impact_hash, manifest, manifest_hash, event_id, created_at)
             VALUES (?, ?, ?, NULL, ?, ?, ?, ?, CAST(? AS jsonb), ?, ?, clock_timestamp())',
            [
                $ctx->installationId,
                $ctx->scope->scopeId,
                $releaseNo,
                "seed-rel-{$releaseNo}",
                str_repeat('1', 64),
                self::AUTHOR_ID,
                str_repeat('2', 64),
                json_encode(['documents' => new \stdClass, 'routes' => [], 'placements' => []], JSON_THROW_ON_ERROR),
                str_repeat('3', 64),
                '01950000-0000-7000-8000-00000000800'.$releaseNo,
            ],
        );
    }
}
