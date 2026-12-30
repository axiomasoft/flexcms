<?php

declare(strict_types=1);

namespace FlexCMS\Content\Operations;

use FlexCMS\Content\Editing\DocumentDraftPatch;
use FlexCMS\Content\Editing\SaveDraft as EditingSaveDraft;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Panels\Exceptions\SlotVersionConflictException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use stdClass;

/**
 * Single-writer operation owned by `packages/content` for persisting SEO metadata
 * into `PageBody.seo` / `cms_drafts.document['seo']` (ADR-007, K10).
 *
 * Guarantees:
 * - Never mutates `cms_revisions` or `pub_releases` (published HTML stays immutable until next release).
 * - Uses CAS `expectedVersion` via `Editing\SaveDraft` and surfaces `409 version_conflict` (`slot:seo`).
 */
final readonly class SavePageSeoOperation
{
    public const string OPERATION_ID = 'cms.page.save_seo';

    /** @var list<string> */
    private const array ALLOWED_FIELDS = [
        'title',
        'description',
        'canonical',
        'ogImage',
        'ogImageId',
        'ogTitle',
        'ogDescription',
        'ogType',
        'twitterCard',
        'robots',
        'index',
    ];

    public function __construct(
        private ConnectionInterface $connection,
        private EditingSaveDraft $saveDraft,
    ) {}

    /**
     * Reads current draft SEO metadata (or latest sealed revision SEO if no active draft exists).
     *
     * @return array{seo: array<string, mixed>, version: int, baseRevision: ?int}
     */
    public function readDraftSeo(ExecutionContext $ctx, string $documentId, string $locale): array
    {
        $docId = $this->resolveDocumentId($ctx, $documentId);
        $siteId = $ctx->scope->scopeId;

        $draft = $this->connection->table('cms_drafts')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $siteId)
            ->where('document_id', $docId)
            ->where('locale', $locale)
            ->first(['document', 'version', 'base_revision']);

        if ($draft instanceof stdClass) {
            $doc = $this->decodeMap($draft->document ?? '{}');
            $seo = is_array($doc['seo'] ?? null) ? $this->normalizeMap($doc['seo']) : [];

            return [
                'seo' => $seo,
                'version' => is_numeric($draft->version ?? null) ? (int) $draft->version : 1,
                'baseRevision' => is_numeric($draft->base_revision ?? null) ? (int) $draft->base_revision : null,
            ];
        }

        $latestRev = $this->connection->table('cms_revisions')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $siteId)
            ->where('document_id', $docId)
            ->where('locale', $locale)
            ->orderByDesc('revision')
            ->first(['document', 'revision']);

        if ($latestRev instanceof stdClass) {
            $doc = $this->decodeMap($latestRev->document ?? '{}');
            $seo = is_array($doc['seo'] ?? null) ? $this->normalizeMap($doc['seo']) : [];

            return [
                'seo' => $seo,
                'version' => 0,
                'baseRevision' => is_numeric($latestRev->revision ?? null) ? (int) $latestRev->revision : null,
            ];
        }

        return [
            'seo' => [],
            'version' => 0,
            'baseRevision' => null,
        ];
    }

    /**
     * Merges validated SEO fields into the document draft's `seo` object (`PageBody.seo`).
     *
     * @param  array<string, mixed>  $seoFields
     * @return array{documentId: string, locale: string, version: int, seo: array<string, mixed>}
     */
    public function handle(
        ExecutionContext $ctx,
        string $documentId,
        string $locale,
        array $seoFields,
        int $expectedVersion,
        ?Principal $actor = null,
        ?string $operationKey = null,
    ): array {
        $docId = $this->resolveDocumentId($ctx, $documentId);
        $targetLocale = $locale !== '' ? $locale : $ctx->locale;
        $validated = $this->validateSeoFields($seoFields);

        $current = $this->readDraftSeo($ctx, $docId, $targetLocale);
        $baseDoc = [];
        $baseRevision = $current['baseRevision'];

        if ($expectedVersion === 0 && $current['version'] === 0 && $baseRevision !== null) {
            $revRow = $this->connection->table('cms_revisions')
                ->where('installation_id', $ctx->installationId)
                ->where('site_id', $ctx->scope->scopeId)
                ->where('document_id', $docId)
                ->where('locale', $targetLocale)
                ->where('revision', $baseRevision)
                ->first(['document']);
            if ($revRow instanceof stdClass) {
                $baseDoc = $this->decodeMap($revRow->document ?? '{}');
            }
        }

        $mergedSeo = array_replace($current['seo'], $validated);
        $patchPayload = $expectedVersion === 0 ? $baseDoc : [];
        $patchPayload['seo'] = $mergedSeo;

        $opKey = ($operationKey !== null && $operationKey !== '')
            ? $operationKey
            : 'seo-'.Str::uuid7();

        try {
            $receipt = $this->saveDraft->handle(
                ctx: $ctx,
                patch: new DocumentDraftPatch(
                    documentId: $docId,
                    locale: $targetLocale,
                    expectedVersion: $expectedVersion,
                    operationKey: $opKey,
                    patch: $patchPayload,
                    baseRevision: $baseRevision,
                ),
                principal: $actor,
            );
        } catch (ContentException $e) {
            if ($e->httpStatus === 409) {
                $actual = $this->readDraftSeo($ctx, $docId, $targetLocale)['version'];

                throw SlotVersionConflictException::forSlot('seo', $expectedVersion, $actual);
            }

            throw $e;
        }

        $savedSeo = is_array($receipt->document['seo'] ?? null)
            ? $this->normalizeMap($receipt->document['seo'])
            : $mergedSeo;

        return [
            'documentId' => $docId,
            'locale' => $targetLocale,
            'version' => $receipt->version,
            'seo' => $savedSeo,
        ];
    }

    /**
     * @param  array<string, mixed>  $seoFields
     * @return array<string, mixed>
     */
    private function validateSeoFields(array $seoFields): array
    {
        $out = [];
        foreach ($seoFields as $key => $value) {
            if (! in_array($key, self::ALLOWED_FIELDS, true)) {
                throw new ContentException('invalid_seo', 422, "Unsupported SEO field '{$key}'.");
            }
            if ($key === 'index') {
                if (! is_bool($value)) {
                    throw new ContentException('invalid_seo', 422, 'SEO field index must be boolean.');
                }
                $out[$key] = $value;

                continue;
            }
            if ($value !== null && ! is_string($value)) {
                throw new ContentException('invalid_seo', 422, "SEO field '{$key}' must be a string or null.");
            }
            if (is_string($value) && str_contains($value, "\0")) {
                throw new ContentException('invalid_seo', 422, "SEO field '{$key}' must not contain null bytes.");
            }
            if ($key === 'ogImageId' && is_string($value) && $value !== '' && ! Str::isUuid($value)) {
                throw new ContentException('invalid_seo', 422, 'SEO field ogImageId must be a valid UUID.');
            }
            $out[$key] = $value;
        }

        return $out;
    }

    private function resolveDocumentId(ExecutionContext $ctx, string $documentId): string
    {
        if (Str::isUuid($documentId)) {
            return strtolower($documentId);
        }

        $row = $this->connection->table('cms_documents')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId)
            ->where('handle', $documentId)
            ->first(['document_id']);

        if ($row instanceof stdClass && is_string($row->document_id ?? null) && $row->document_id !== '') {
            return strtolower($row->document_id);
        }

        return strtolower($documentId);
    }

    /** @return array<string, mixed> */
    private function decodeMap(mixed $raw): array
    {
        if (is_array($raw)) {
            return $this->normalizeMap($raw);
        }
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $this->normalizeMap($decoded) : [];
    }

    /**
     * @param  array<mixed>  $data
     * @return array<string, mixed>
     */
    private function normalizeMap(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $out[(string) $k] = $v;
        }

        return $out;
    }
}
