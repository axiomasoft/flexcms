<?php

declare(strict_types=1);

namespace FlexCMS\Seo\Repositories;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Exceptions\SlotVersionConflictException;
use FlexCMS\Seo\Data\SeoMetaRecord;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use stdClass;

/**
 * Single-writer repository for `seo_meta_revisions` (non-CMS entities ONLY).
 * CMS documents (`content.document`) store SEO strictly inside `PageBody.seo` via `packages/content`.
 */
final readonly class SeoMetaRepository
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    public function findDraft(
        ExecutionContext $ctx,
        string $entityType,
        string $entityId,
        string $locale,
    ): ?SeoMetaRecord {
        $this->assertNotCmsDocument($entityType);

        $row = $this->connection->table('seo_meta_revisions')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('entity_type', $entityType)
            ->where('entity_id', strtolower($entityId))
            ->where('locale', $locale)
            ->whereNull('revision')
            ->first();

        return $row instanceof stdClass ? $this->mapRow($row) : null;
    }

    public function findRevision(
        ExecutionContext $ctx,
        string $entityType,
        string $entityId,
        string $locale,
        int $revision,
    ): ?SeoMetaRecord {
        $this->assertNotCmsDocument($entityType);

        $row = $this->connection->table('seo_meta_revisions')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('entity_type', $entityType)
            ->where('entity_id', strtolower($entityId))
            ->where('locale', $locale)
            ->where('revision', $revision)
            ->first();

        return $row instanceof stdClass ? $this->mapRow($row) : null;
    }

    /**
     * Upserts a non-CMS SEO draft using optimistic locking (`expectedVersion`).
     * Throws `SlotVersionConflictException::forSlot('seo', ...)` (409) on mismatch.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveDraft(
        ExecutionContext $ctx,
        string $entityType,
        string $entityId,
        string $locale,
        array $data,
        int $expectedVersion,
    ): SeoMetaRecord {
        $this->assertNotCmsDocument($entityType);
        $normalizedId = strtolower($entityId);

        /** @var SeoMetaRecord $saved */
        $saved = $this->connection->transaction(function () use ($ctx, $entityType, $normalizedId, $locale, $data, $expectedVersion): SeoMetaRecord {
            $existing = $this->connection->table('seo_meta_revisions')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $ctx->scope->scopeId)
                ->where('entity_type', $entityType)
                ->where('entity_id', $normalizedId)
                ->where('locale', $locale)
                ->whereNull('revision')
                ->lockForUpdate()
                ->first();

            $metaTitle = array_key_exists('metaTitle', $data)
                ? (is_string($data['metaTitle']) ? $data['metaTitle'] : null)
                : ($existing instanceof stdClass && is_string($existing->meta_title ?? null) ? $existing->meta_title : null);
            $metaDescription = array_key_exists('metaDescription', $data)
                ? (is_string($data['metaDescription']) ? $data['metaDescription'] : null)
                : ($existing instanceof stdClass && is_string($existing->meta_description ?? null) ? $existing->meta_description : null);
            $canonicalUrl = array_key_exists('canonicalUrl', $data)
                ? (is_string($data['canonicalUrl']) ? $data['canonicalUrl'] : null)
                : ($existing instanceof stdClass && is_string($existing->canonical_url ?? null) ? $existing->canonical_url : null);
            $ogImageId = array_key_exists('ogImageId', $data)
                ? (is_string($data['ogImageId']) && $data['ogImageId'] !== '' ? $data['ogImageId'] : null)
                : ($existing instanceof stdClass && is_string($existing->og_image_id ?? null) ? $existing->og_image_id : null);
            $robots = array_key_exists('robots', $data)
                ? (is_string($data['robots']) ? $data['robots'] : null)
                : ($existing instanceof stdClass && is_string($existing->robots ?? null) ? $existing->robots : null);

            if (! $existing instanceof stdClass) {
                if ($expectedVersion !== 0) {
                    throw SlotVersionConflictException::forSlot('seo', $expectedVersion, null);
                }

                $this->connection->statement(
                    'INSERT INTO seo_meta_revisions
                        (installation_id, site_id, entity_type, entity_id, locale, revision, meta_title, meta_description, canonical_url, og_image_id, robots, version, updated_at)
                     VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, 1, clock_timestamp())',
                    [
                        $ctx->installationId,
                        $ctx->scope->scopeId,
                        $entityType,
                        $normalizedId,
                        $locale,
                        $metaTitle,
                        $metaDescription,
                        $canonicalUrl,
                        $ogImageId,
                        $robots,
                    ],
                );

                return new SeoMetaRecord(
                    entityType: $entityType,
                    entityId: $normalizedId,
                    locale: $locale,
                    revision: null,
                    metaTitle: $metaTitle,
                    metaDescription: $metaDescription,
                    canonicalUrl: $canonicalUrl,
                    ogImageId: $ogImageId,
                    robots: $robots,
                    version: 1,
                );
            }

            $actualVersion = is_numeric($existing->version ?? null) ? (int) $existing->version : 1;
            if ($actualVersion !== $expectedVersion) {
                throw SlotVersionConflictException::forSlot('seo', $expectedVersion, $actualVersion);
            }

            $nextVersion = $actualVersion + 1;
            $updated = $this->connection->affectingStatement(
                'UPDATE seo_meta_revisions
                    SET meta_title = ?,
                        meta_description = ?,
                        canonical_url = ?,
                        og_image_id = ?,
                        robots = ?,
                        version = ?,
                        updated_at = clock_timestamp()
                  WHERE installation_id = ?
                    AND site_id = ?
                    AND entity_type = ?
                    AND entity_id = ?
                    AND locale = ?
                    AND revision IS NULL
                    AND version = ?',
                [
                    $metaTitle,
                    $metaDescription,
                    $canonicalUrl,
                    $ogImageId,
                    $robots,
                    $nextVersion,
                    $ctx->installationId,
                    $ctx->scope->scopeId,
                    $entityType,
                    $normalizedId,
                    $locale,
                    $expectedVersion,
                ],
            );

            if ($updated !== 1) {
                throw SlotVersionConflictException::forSlot('seo', $expectedVersion, $actualVersion);
            }

            return new SeoMetaRecord(
                entityType: $entityType,
                entityId: $normalizedId,
                locale: $locale,
                revision: null,
                metaTitle: $metaTitle,
                metaDescription: $metaDescription,
                canonicalUrl: $canonicalUrl,
                ogImageId: $ogImageId,
                robots: $robots,
                version: $nextVersion,
            );
        });

        return $saved;
    }

    public function sealRevision(
        ExecutionContext $ctx,
        string $entityType,
        string $entityId,
        string $locale,
        int $revision,
    ): SeoMetaRecord {
        $this->assertNotCmsDocument($entityType);
        if ($revision < 1) {
            throw new InvalidArgumentException('SEO revision number must be >= 1.');
        }

        $draft = $this->findDraft($ctx, $entityType, $entityId, $locale);
        if (! $draft instanceof SeoMetaRecord) {
            throw new InvalidArgumentException("No SEO draft found for {$entityType}:{$entityId}/{$locale}.");
        }

        $normalizedId = strtolower($entityId);
        $this->connection->statement(
            'INSERT INTO seo_meta_revisions
                (installation_id, site_id, entity_type, entity_id, locale, revision, meta_title, meta_description, canonical_url, og_image_id, robots, version, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, clock_timestamp())',
            [
                $ctx->installationId,
                $ctx->scope->scopeId,
                $entityType,
                $normalizedId,
                $locale,
                $revision,
                $draft->metaTitle,
                $draft->metaDescription,
                $draft->canonicalUrl,
                $draft->ogImageId,
                $draft->robots,
                $draft->version,
            ],
        );

        return new SeoMetaRecord(
            entityType: $entityType,
            entityId: $normalizedId,
            locale: $locale,
            revision: $revision,
            metaTitle: $draft->metaTitle,
            metaDescription: $draft->metaDescription,
            canonicalUrl: $draft->canonicalUrl,
            ogImageId: $draft->ogImageId,
            robots: $draft->robots,
            version: $draft->version,
        );
    }

    public function deleteForEntity(
        ExecutionContext $ctx,
        string $entityType,
        string $entityId,
        ?string $locale = null,
    ): int {
        if ($entityType === 'content.document') {
            return 0;
        }

        $query = $this->connection->table('seo_meta_revisions')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('entity_type', $entityType)
            ->where('entity_id', strtolower($entityId));

        if ($locale !== null && $locale !== '') {
            $query->where('locale', $locale);
        }

        return $query->delete();
    }

    private function assertNotCmsDocument(string $entityType): void
    {
        if ($entityType === 'content.document') {
            throw new InvalidArgumentException(
                'SEO metadata for content.document must be stored in PageBody.seo via packages/content, never in seo_meta_revisions.',
            );
        }
    }

    private function mapRow(stdClass $row): SeoMetaRecord
    {
        return new SeoMetaRecord(
            entityType: is_string($row->entity_type ?? null) ? $row->entity_type : '',
            entityId: is_string($row->entity_id ?? null) ? $row->entity_id : '',
            locale: is_string($row->locale ?? null) ? $row->locale : '',
            revision: is_numeric($row->revision ?? null) ? (int) $row->revision : null,
            metaTitle: is_string($row->meta_title ?? null) ? $row->meta_title : null,
            metaDescription: is_string($row->meta_description ?? null) ? $row->meta_description : null,
            canonicalUrl: is_string($row->canonical_url ?? null) ? $row->canonical_url : null,
            ogImageId: is_string($row->og_image_id ?? null) ? $row->og_image_id : null,
            robots: is_string($row->robots ?? null) ? $row->robots : null,
            version: is_numeric($row->version ?? null) ? (int) $row->version : 1,
        );
    }
}
