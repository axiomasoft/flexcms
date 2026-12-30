<?php

declare(strict_types=1);

namespace FlexCMS\Content\Operations;

use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Documents\DocumentKey;
use FlexCMS\Content\Documents\DraftDocument;
use FlexCMS\Content\Documents\RevisionKey;
use FlexCMS\Content\Exceptions\ContentException;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Tools\Attributes\McpExposure;
use FlexCMS\Tools\Attributes\ToolAnnotations;

#[McpExposure(
    toolName: 'cms.page.get',
    category: 'read',
    annotations: new ToolAnnotations(
        readOnlyHint: true,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: false,
    ),
    description: 'Reads a page draft or sealed revision envelope by nodeId and locale within the active site.',
)]
final readonly class GetPageOperation
{
    public const string OPERATION_ID = 'cms.page.get';

    public function __construct(
        private DocumentRepository $documents,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(ExecutionContext $ctx, string $nodeId, ?string $locale = null, ?int $revision = null): array
    {
        $targetLocale = $locale !== null && $locale !== '' ? $locale : $ctx->locale;
        $docKey = new DocumentKey($ctx, $nodeId, $targetLocale);

        if ($revision !== null && $revision > 0) {
            $rev = $this->documents->read($ctx, new RevisionKey($docKey, $revision));

            return [
                'source' => 'revision',
                'nodeId' => $nodeId,
                'locale' => $targetLocale,
                'revision' => $rev->key->revision,
                'kind' => $rev->kind->value,
                'hash' => $rev->documentHash,
                'document' => $rev->toDraftDocument()->toEnvelopeArray($rev->key->label($rev->kind)),
            ];
        }

        $draft = $this->documents->readDraft($ctx, $docKey);
        if ($draft instanceof DraftDocument) {
            return [
                'source' => 'draft',
                'nodeId' => $nodeId,
                'locale' => $targetLocale,
                'version' => $draft->version,
                'baseRevision' => $draft->baseRevision,
                'kind' => $draft->kind->value,
                'hash' => $draft->canonicalHash(),
                'document' => $draft->toEnvelopeArray(),
            ];
        }

        $latest = $this->documents->latestRevisionNumber($ctx, $docKey);
        if ($latest > 0) {
            $rev = $this->documents->read($ctx, new RevisionKey($docKey, $latest));

            return [
                'source' => 'revision',
                'nodeId' => $nodeId,
                'locale' => $targetLocale,
                'revision' => $rev->key->revision,
                'kind' => $rev->kind->value,
                'hash' => $rev->documentHash,
                'document' => $rev->toDraftDocument()->toEnvelopeArray($rev->key->label($rev->kind)),
            ];
        }

        throw new ContentException('not_found', 404, "Page '{$nodeId}' ({$targetLocale}) not found in active site.");
    }
}
