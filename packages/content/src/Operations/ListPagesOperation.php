<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;

#[Operation(
    id: self::OPERATION_ID,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/cms/pages', version: 'v2')]
#[RequiresPermission('cms.document.read')]
#[ExposeMcp(
    name: self::OPERATION_ID,
    description: 'Lists page documents in the active site scope with their latest sealed revision numbers.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    useOperationId: true,
)]
#[OperationSchema(
    inputSchema: [
        'type' => 'object',
        'properties' => [
            'locale' => ['type' => 'string'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 500],
        ],
        'additionalProperties' => false,
    ],
)]
final readonly class ListPagesOperation implements OperationHandler
{
    public const string OPERATION_ID = 'cms.page.list';

    public function __construct(
        private ContextStateHolder $contexts,
        private DocumentRepository $documents,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, string>  $parameters
     * @return array{siteId: string, locale: string, count: int, pages: list<array{nodeId: string, locale: string, latestRevision: int}>}
     */
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        $ctx = $this->contexts->require();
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
