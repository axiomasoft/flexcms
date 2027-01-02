<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\PageBody;
use Flex\Content\Editing\PageSeoInput;
use Flex\Content\Editing\PageSeoPatch;
use Flex\Content\Exceptions\ContentException;
use Flex\Content\Internal\DocumentRows;
use Flex\Content\SavePageSeo;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\Input;
use Flex\Panels\Exceptions\SlotVersionConflictException;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use Illuminate\Support\Str;

/**
 * Single-writer operation owned by `packages/content` for persisting SEO metadata
 * into `PageBody.seo` / `cms_drafts.document['seo']` (ADR-007, K10).
 *
 * Guarantees:
 * - Never mutates `cms_revisions` or `pub_releases` (published HTML stays immutable until next release).
 * - Uses CAS `expectedVersion` via `SavePageSeo` and surfaces `409 version_conflict` (`slot:seo`).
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
        private DocumentRows $rows,
        private SavePageSeo $savePageSeo,
    ) {}

    /**
     * Reads current draft SEO metadata (or latest sealed revision SEO if no active draft exists).
     *
     * @return array{seo: array<string, mixed>, version: int, baseRevision: ?int}
     */
    public function readDraftSeo(ExecutionContext $ctx, string $documentId, string $locale): array
    {
        $key = new DocumentKey($ctx, $documentId, $locale);
        $target = $this->rows->readDraftTarget($ctx, $key) ?? throw new ContentException('hidden', 404, 'Document is unavailable.');
        $revision = $target['draft'] === null ? $this->rows->latestRevision($ctx, $key) : null;
        $body = $target['draft']->body ?? $revision?->body;

        return [
            'seo' => $body instanceof PageBody ? $body->seo : [],
            'version' => $target['draft']->version ?? 0,
            'baseRevision' => $target['draft']->baseRevision ?? $revision?->key->revision,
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
        #[Input('Idempotency key, 1 to 128 UTF-8 bytes.', min: 1, max: 128)] ?string $operationKey = null,
    ): array {
        $docId = $this->rows->requireDocumentId($ctx, $nodeId);
        $targetLocale = $locale ?? $ctx->locale;
        $changes = [];
        foreach ($seo as $field => $value) {
            PageSeoInput::Slot->assertValid($field, $value);
            $changes[$field] = $value;
        }

        $opKey = $operationKey ?? 'seo-'.Str::uuid7();

        try {
            $draft = $this->savePageSeo->handle($ctx, $actor, new PageSeoPatch(
                nodeId: $nodeId,
                documentId: $docId,
                locale: $targetLocale,
                expectedVersion: $expectedVersion,
                operationKey: $opKey,
                fields: $changes,
            ));
        } catch (ContentException $e) {
            if ($e->errorCode === 'version_conflict') {
                $actual = $this->readDraftSeo($ctx, $docId, $targetLocale)['version'];

                throw SlotVersionConflictException::forSlot('seo', $expectedVersion, $actual);
            }

            throw $e;
        }

        return [
            'documentId' => $docId,
            'locale' => $targetLocale,
            'version' => $draft->version,
            'seo' => $draft->body instanceof PageBody ? $draft->body->seo : [],
        ];
    }
}
