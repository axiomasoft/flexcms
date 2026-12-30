<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Foundation\Context\ExecutionContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use stdClass;

/**
 * Clean-slate v2 document manager over `cms_documents` (UUIDv7) and `cms_document_variants`.
 */
final readonly class DocumentManager
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    /**
     * @param  array<string, mixed>  $seoMeta
     * @param  array<string, mixed>  $customAttrs
     * @return array<string, mixed>
     */
    public function create(
        ExecutionContext $ctx,
        string $handle,
        NodeKind $kind,
        string $locale,
        string $slug,
        string $title,
        ?string $blueprintKey = null,
        ?string $parentId = null,
        array $seoMeta = [],
        array $customAttrs = [],
        ?string $documentId = null,
        int $sortOrder = 0,
        string $status = 'draft',
    ): array {
        $siteId = $ctx->scope->scopeId;
        $id = $documentId !== null ? strtolower($documentId) : (string) Str::uuid7();
        if (! Str::isUuid($id)) {
            throw new ContentException('invalid_document_id', 422, "Document ID '{$id}' must be a valid UUID.");
        }
        if ($handle === '' || strlen($handle) > 96) {
            throw new ContentException('invalid_handle', 422, "Document handle '{$handle}' is invalid.");
        }
        if ($locale === '' || strlen($locale) > 16) {
            throw new ContentException('invalid_locale', 422, "Document locale '{$locale}' is invalid.");
        }

        $seoJson = json_encode($seoMeta === [] ? new stdClass : $seoMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $attrsJson = json_encode($customAttrs === [] ? new stdClass : $customAttrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->connection->transaction(function () use ($ctx, $siteId, $id, $handle, $kind, $blueprintKey, $parentId, $sortOrder, $locale, $slug, $title, $seoJson, $attrsJson, $status): void {
            $now = gmdate('Y-m-d H:i:s.u+00');
            $this->connection->table('cms_documents')->insert([
                'installation_id' => $ctx->installationId,
                'site_id' => $siteId,
                'document_id' => $id,
                'handle' => $handle,
                'kind' => $kind->value,
                'blueprint_key' => $blueprintKey,
                'parent_id' => $parentId,
                'sort_order' => $sortOrder,
                'lock_version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->connection->statement(
                'INSERT INTO cms_document_variants
                    (installation_id, site_id, document_id, locale, slug, title, seo_meta, custom_attrs, status, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), CAST(? AS jsonb), ?, clock_timestamp())',
                [$ctx->installationId, $siteId, $id, $locale, $slug, $title, $seoJson, $attrsJson, $status],
            );
        });

        return [
            'installationId' => $ctx->installationId,
            'siteId' => $siteId,
            'documentId' => $id,
            'handle' => $handle,
            'kind' => $kind->value,
            'blueprintKey' => $blueprintKey,
            'parentId' => $parentId,
            'sortOrder' => $sortOrder,
            'locale' => $locale,
            'slug' => $slug,
            'title' => $title,
            'seoMeta' => $seoMeta,
            'customAttrs' => $customAttrs,
            'status' => $status,
        ];
    }

    /**
     * @param  ?array<string, mixed>  $seoMeta
     * @param  ?array<string, mixed>  $customAttrs
     */
    public function updateVariant(
        ExecutionContext $ctx,
        string $documentId,
        string $locale,
        string $slug,
        string $title,
        ?array $seoMeta = null,
        ?array $customAttrs = null,
        string $status = 'draft',
    ): void {
        $siteId = $ctx->scope->scopeId;
        $existing = $this->findVariant($ctx, $documentId, $locale);
        $seoValue = $seoMeta ?? (is_array($existing['seoMeta'] ?? null) ? $existing['seoMeta'] : []);
        $attrsValue = $customAttrs ?? (is_array($existing['customAttrs'] ?? null) ? $existing['customAttrs'] : []);
        $seoJson = json_encode($seoValue === [] ? new stdClass : $seoValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $attrsJson = json_encode($attrsValue === [] ? new stdClass : $attrsValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->connection->statement(
            'INSERT INTO cms_document_variants
                (installation_id, site_id, document_id, locale, slug, title, seo_meta, custom_attrs, status, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, CAST(? AS jsonb), CAST(? AS jsonb), ?, clock_timestamp())
             ON CONFLICT (installation_id, site_id, document_id, locale)
             DO UPDATE SET
                slug = EXCLUDED.slug,
                title = EXCLUDED.title,
                seo_meta = EXCLUDED.seo_meta,
                custom_attrs = EXCLUDED.custom_attrs,
                status = EXCLUDED.status,
                updated_at = clock_timestamp()',
            [$ctx->installationId, $siteId, $documentId, $locale, $slug, $title, $seoJson, $attrsJson, $status],
        );
    }

    public function move(ExecutionContext $ctx, string $documentId, ?string $parentId, int $sortOrder): void
    {
        if ($parentId !== null && strtolower($parentId) === strtolower($documentId)) {
            throw new ContentException('document_cycle', 422, 'Document cannot be its own parent.');
        }

        $updated = $this->connection->update(
            'UPDATE cms_documents
                SET parent_id = ?, sort_order = ?, lock_version = lock_version + 1, updated_at = clock_timestamp()
              WHERE installation_id = ? AND site_id = ? AND document_id = ?',
            [$parentId, $sortOrder, $ctx->installationId, $ctx->scope->scopeId, $documentId],
        );

        if ($updated !== 1) {
            throw new ContentException('document_not_found', 404, "Document '{$documentId}' not found.");
        }
    }

    public function delete(ExecutionContext $ctx, string $documentId): void
    {
        $this->connection->transaction(function () use ($ctx, $documentId): void {
            $siteId = $ctx->scope->scopeId;
            $hasRefs = $this->connection->table('cms_revisions')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $siteId)
                ->where('document_id', $documentId)
                ->exists();
            if ($hasRefs) {
                throw new ContentException('document_has_revisions', 409, 'Cannot delete document with sealed revisions.');
            }

            $this->connection->table('cms_drafts')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $siteId)
                ->where('document_id', $documentId)
                ->delete();

            $this->connection->table('cms_document_variants')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $siteId)
                ->where('document_id', $documentId)
                ->delete();

            $deleted = $this->connection->table('cms_documents')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $siteId)
                ->where('document_id', $documentId)
                ->delete();

            if ($deleted !== 1) {
                throw new ContentException('document_not_found', 404, "Document '{$documentId}' not found.");
            }
        });
    }

    /** @return ?array<string, mixed> */
    public function findById(ExecutionContext $ctx, string $documentId): ?array
    {
        $row = $this->connection->table('cms_documents')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('document_id', $documentId)
            ->first();

        return $row instanceof stdClass ? $this->mapDocument($row) : null;
    }

    /** @return ?array<string, mixed> */
    public function findByHandle(ExecutionContext $ctx, string $handle): ?array
    {
        $row = $this->connection->table('cms_documents')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('handle', $handle)
            ->first();

        return $row instanceof stdClass ? $this->mapDocument($row) : null;
    }

    /** @return ?array<string, mixed> */
    public function findVariant(ExecutionContext $ctx, string $documentId, string $locale): ?array
    {
        $row = $this->connection->table('cms_document_variants')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('document_id', $documentId)
            ->where('locale', $locale)
            ->first();

        if (! $row instanceof stdClass) {
            return null;
        }

        $seoDecoded = json_decode(is_string($row->seo_meta ?? null) ? $row->seo_meta : '{}', true);
        $attrsDecoded = json_decode(is_string($row->custom_attrs ?? null) ? $row->custom_attrs : '{}', true);

        return [
            'installationId' => $row->installation_id,
            'siteId' => $row->site_id,
            'documentId' => $row->document_id,
            'locale' => $row->locale,
            'slug' => $row->slug,
            'title' => $row->title,
            'seoMeta' => is_array($seoDecoded) ? $seoDecoded : [],
            'customAttrs' => is_array($attrsDecoded) ? $attrsDecoded : [],
            'status' => $row->status,
            'updatedAt' => $row->updated_at,
        ];
    }

    /** @return array<string, mixed> */
    private function mapDocument(stdClass $row): array
    {
        return [
            'installationId' => $row->installation_id,
            'siteId' => $row->site_id,
            'documentId' => $row->document_id,
            'handle' => $row->handle,
            'kind' => $row->kind,
            'blueprintKey' => $row->blueprint_key,
            'parentId' => $row->parent_id,
            'sortOrder' => is_int($row->sort_order ?? null) || is_numeric($row->sort_order ?? null) ? (int) $row->sort_order : 0,
            'lockVersion' => is_int($row->lock_version ?? null) || is_numeric($row->lock_version ?? null) ? (int) $row->lock_version : 1,
            'createdAt' => $row->created_at,
            'updatedAt' => $row->updated_at,
        ];
    }
}
