<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Editing\PageSeoInput;
use Flex\Content\Editing\PageSeoPatch;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\SaveDraft;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\Input;
use Flex\Panels\Exceptions\SlotVersionConflictException;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;
use stdClass;

/**
 * Single-writer operation owned by `packages/content` for persisting SEO metadata
 * into `PageBody.seo` / `cms_drafts.document['seo']` (ADR-007, K10).
 *
 * Guarantees:
 * - Never mutates `cms_revisions` or `pub_releases` (published HTML stays immutable until next release).
 * - Uses CAS `expectedVersion` via `SaveDraft::saveDocument()` and surfaces `409 version_conflict` (`slot:seo`).
 */
#[Operation(
    id: self::OPERATION_ID,
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    summary: 'Persists validated SEO metadata into a page draft without mutating sealed revisions.',
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/cms/pages/{nodeId}/seo')]
#[RequiresPermission('cms.document.write')]
final readonly class SavePageSeoOperation
{
    public const string OPERATION_ID = 'cms.page.save_seo';

    public function __construct(
        private ConnectionInterface $connection,
        private SaveDraft $saveDraft,
    ) {}

    /**
     * Reads current draft SEO metadata (or latest sealed revision SEO if no active draft exists).
     *
     * @return array{seo: array<string, mixed>, version: int, baseRevision: ?int}
     */
    public function readDraftSeo(ExecutionContext $ctx, string $documentId, string $locale): array
    {
        return $this->readResolvedSeo($ctx, $this->resolveDocumentId($ctx, $documentId), $locale);
    }

    /** @return array{seo: array<string, mixed>, version: int, baseRevision: ?int} */
    private function readResolvedSeo(ExecutionContext $ctx, string $docId, string $locale): array
    {
        $siteId = $ctx->scope->scopeId;

        $draft = $this->connection->table('cms_drafts')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $siteId)
            ->where('document_id', $docId)
            ->where('locale', $locale)
            ->whereRaw("(document->'discarded') IS DISTINCT FROM 'true'::jsonb")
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
     * @param  array<string, mixed>  $seo
     * @return array{documentId: string, locale: string, version: int, seo: array<string, mixed>}
     */
    public function handle(
        ExecutionContext $ctx,
        Principal $actor,
        string $nodeId,
        #[Input(schema: ['type' => 'object'])] array $seo,
        #[Input(min: 0)] int $expectedVersion,
        ?string $locale = null,
        ?string $operationKey = null,
    ): array {
        $docId = $this->resolveDocumentId($ctx, $nodeId);
        $targetLocale = $locale ?? $ctx->locale;
        $changes = [];
        foreach ($seo as $field => $value) {
            PageSeoInput::Slot->assertValid($field, $value);
            $changes[$field] = $value;
        }

        $opKey = $operationKey ?? 'seo-'.Str::uuid7();

        try {
            $receipt = $this->saveDraft->saveDocument(
                ctx: $ctx,
                patch: new PageSeoPatch(
                    nodeId: $nodeId,
                    documentId: $docId,
                    locale: $targetLocale,
                    expectedVersion: $expectedVersion,
                    operationKey: $opKey,
                    fields: $changes,
                ),
                principal: $actor,
            );
        } catch (ContentException $e) {
            if ($e->errorCode === 'version_conflict') {
                $actual = $this->readResolvedSeo($ctx, $docId, $targetLocale)['version'];

                throw SlotVersionConflictException::forSlot('seo', $expectedVersion, $actual);
            }

            throw $e;
        }

        $savedSeo = is_array($receipt->document['seo'] ?? null)
            ? $this->normalizeMap($receipt->document['seo'])
            : $changes;

        return [
            'documentId' => $docId,
            'locale' => $targetLocale,
            'version' => $receipt->version,
            'seo' => $savedSeo,
        ];
    }

    private function resolveDocumentId(ExecutionContext $ctx, string $documentId): string
    {
        $query = $this->connection->table('cms_documents')
            ->where('installation_id', $ctx->installationId)
            ->where('site_id', $ctx->scope->scopeId);
        $id = DocumentRows::whereNodeId($query, $documentId)->value('document_id');
        if (! is_string($id)) {
            throw new ContentException('hidden', 404, 'Document is unavailable.');
        }

        return $id;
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
