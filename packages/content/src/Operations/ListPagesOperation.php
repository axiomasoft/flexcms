<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Tools\Attributes\McpExposure;
use Flex\Tools\Attributes\ToolAnnotations;

#[McpExposure(
    toolName: 'cms.page.list',
    category: 'read',
    annotations: new ToolAnnotations(
        readOnlyHint: true,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: false,
    ),
    description: 'Lists page documents in the active site scope with their latest sealed revision numbers.',
)]
final readonly class ListPagesOperation
{
    public const string OPERATION_ID = 'cms.page.list';

    public function __construct(
        private DocumentRepository $documents,
    ) {}

    /**
     * @return array{siteId: string, locale: string, count: int, pages: list<array{nodeId: string, locale: string, latestRevision: int}>}
     */
    public function handle(ExecutionContext $ctx, ?string $locale = null, int $limit = 100): array
    {
        $max = max(1, min(500, $limit));
        $pages = [];

        foreach ($this->documents->pageKeys($ctx) as $key) {
            if ($locale !== null && $locale !== '' && $key->locale !== $locale) {
                continue;
            }
            $pages[] = [
                'nodeId' => $key->nodeId,
                'locale' => $key->locale,
                'latestRevision' => $this->documents->latestRevisionNumber($ctx, new DocumentKey($ctx, $key->nodeId, $key->locale)),
            ];
            if (count($pages) >= $max) {
                break;
            }
        }

        return [
            'siteId' => $ctx->scope->scopeId,
            'locale' => $locale ?? $ctx->locale,
            'count' => count($pages),
            'pages' => $pages,
        ];
    }
}
