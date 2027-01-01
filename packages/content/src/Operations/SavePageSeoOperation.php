<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Editing\DocumentDraftPatch;
use Flex\Content\Editing\PageMetadataInput;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\SaveDraft;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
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
#[ExposeRest(method: HttpMethod::POST, path: '/cms/pages/{nodeId}/seo', version: 'v2')]
#[RequiresPermission('cms.document.write')]
#[OperationSchema(
    inputSchema: [
        'type' => 'object',
        'required' => ['seo', 'expectedVersion'],
        'properties' => [
            'nodeId' => ['type' => 'string'],
            'locale' => ['type' => 'string'],
            'seo' => ['type' => 'object'],
            'expectedVersion' => ['type' => 'integer', 'minimum' => 0],
            'operationKey' => ['type' => 'string'],
        ],
        'additionalProperties' => false,
    ],
)]
final readonly class SavePageSeoOperation implements OperationHandler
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
        private ContextStateHolder $contexts,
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
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array{documentId: string, locale: string, version: int, seo: array<string, mixed>}
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        $ctx = $this->contexts->require();
        $rawSeo = is_array($input['seo'] ?? null) ? $this->normalizeMap($input['seo']) : [];

        return $this->execute(
            ctx: $ctx,
            documentId: $parameters['nodeId'] ?? (is_string($input['nodeId'] ?? null) ? $input['nodeId'] : ''),
            locale: is_string($input['locale'] ?? null) ? $input['locale'] : $ctx->locale,
            seoFields: $rawSeo,
            expectedVersion: is_int($input['expectedVersion'] ?? null) ? $input['expectedVersion'] : 0,
            actor: $context->principal(),
            operationKey: is_string($input['operationKey'] ?? null) ? $input['operationKey'] : null,
        );
    }

    /**
     * Merges validated SEO fields into the document draft's `seo` object (`PageBody.seo`).
     *
     * @param  array<string, mixed>  $seoFields
     * @return array{documentId: string, locale: string, version: int, seo: array<string, mixed>}
     */
    public function execute(
        ExecutionContext $ctx,
        string $documentId,
        string $locale,
        array $seoFields,
        int $expectedVersion,
        Principal $actor,
        ?string $operationKey = null,
    ): array {
        $docId = $this->resolveDocumentId($ctx, $documentId);
        $targetLocale = $locale !== '' ? $locale : $ctx->locale;
        $validated = $this->validateSeoFields($seoFields);

        $current = $this->readResolvedSeo($ctx, $docId, $targetLocale);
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
            $receipt = $this->saveDraft->saveDocument(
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
                $actual = $this->readResolvedSeo($ctx, $docId, $targetLocale)['version'];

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
        // The slot also supports clearing a value with null. Text follows the same rules as the page.
        $text = array_intersect_key($seoFields, ['title' => true, 'description' => true]);
        (new PageMetadataInput)->validate(['seo' => array_filter($text, static fn (mixed $value): bool => $value !== null)]);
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
