<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\Input;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;

#[Operation(
    id: self::OPERATION_ID,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/cms/pages/{nodeId}')]
#[RequiresPermission('cms.document.read')]
#[ExposeMcp('Reads a page draft or sealed revision envelope by nodeId and locale within the active site.')]
final readonly class GetPageOperation
{
    public const string OPERATION_ID = 'cms.page.get';

    public function __construct(
        private DocumentRepository $documents,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function handle(
        ExecutionContext $ctx,
        string $nodeId,
        ?string $locale = null,
        #[Input(min: 1)] ?int $revision = null,
    ): array {
        $targetLocale = $locale ?? $ctx->locale;
        $docKey = new DocumentKey($ctx, $nodeId, $targetLocale);

        if ($revision !== null) {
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
