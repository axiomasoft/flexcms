<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\Operation;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use RuntimeException;

#[Operation(
    id: self::OPERATION_ID,
    method: 'GET',
    path: '/cms/pages',
    ability: 'cms.document.read',
    inputSchema: [
        'type' => 'object',
        'properties' => [
            'locale' => ['type' => 'string'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
        ],
        'additionalProperties' => false,
    ],
    mcp: true,
    mcpCategory: 'read',
    description: 'Lists page documents in the active site scope with their latest sealed revision numbers.',
)]
final readonly class ListPagesOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.page.list';

    public function __construct(
        private DocumentRepository $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array{siteId: string, locale: string, count: int, pages: list<array{nodeId: string, locale: string, latestRevision: int}>}
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        if (! app()->bound(ExecutionContext::class)) {
            throw new RuntimeException('ExecutionContext is not bound for the active site.');
        }
        $ctx = app(ExecutionContext::class);
        $locale = is_string($input['locale'] ?? null) && $input['locale'] !== '' ? $input['locale'] : null;
        $rawLimit = $input['limit'] ?? 100;
        $limit = is_int($rawLimit) ? $rawLimit : (is_numeric($rawLimit) ? (int) $rawLimit : 100);

        return $this->execute(ctx: $ctx, locale: $locale, limit: $limit);
    }

    /**
     * @return array{siteId: string, locale: string, count: int, pages: list<array{nodeId: string, locale: string, latestRevision: int}>}
     */
    public function execute(ExecutionContext $ctx, ?string $locale = null, int $limit = 100): array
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
