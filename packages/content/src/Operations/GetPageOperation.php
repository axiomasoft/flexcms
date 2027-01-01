<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Content\Documents\DraftDocument;
use Flex\Content\Documents\RevisionKey;
use Flex\Content\Exceptions\ContentException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\Operation;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use RuntimeException;

#[Operation(
    id: self::OPERATION_ID,
    method: 'GET',
    path: '/cms/pages/{nodeId}',
    ability: 'cms.document.read',
    inputSchema: [
        'type' => 'object',
        'required' => ['nodeId'],
        'properties' => [
            'nodeId' => ['type' => 'string'],
            'locale' => ['type' => 'string'],
            'revision' => ['type' => 'integer', 'minimum' => 1],
        ],
        'additionalProperties' => false,
    ],
    mcp: true,
    mcpCategory: 'read',
    description: 'Reads a page draft or sealed revision envelope by nodeId and locale within the active site.',
)]
final readonly class GetPageOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.page.get';

    public function __construct(
        private DocumentRepository $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array<string, mixed>
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        if (! app()->bound(ExecutionContext::class)) {
            throw new RuntimeException('ExecutionContext is not bound for the active site.');
        }
        $ctx = app(ExecutionContext::class);
        $nodeId = $parameters['nodeId'] ?? (is_string($input['nodeId'] ?? null) ? $input['nodeId'] : '');
        $locale = is_string($input['locale'] ?? null) && $input['locale'] !== '' ? $input['locale'] : null;
        $rawRev = $input['revision'] ?? null;
        $revision = is_int($rawRev) ? $rawRev : (is_numeric($rawRev) ? (int) $rawRev : null);

        return $this->execute(ctx: $ctx, nodeId: $nodeId, locale: $locale, revision: $revision);
    }

    /**
     * @return array<string, mixed>
     */
    public function execute(ExecutionContext $ctx, string $nodeId, ?string $locale = null, ?int $revision = null): array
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
