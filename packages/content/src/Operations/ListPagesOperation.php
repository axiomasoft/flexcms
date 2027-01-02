<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Contracts\DocumentRepository;
use Flex\Content\Documents\DocumentKey;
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
#[ExposeRest(method: HttpMethod::GET, path: '/cms/pages')]
#[RequiresPermission('cms.document.read')]
#[ExposeMcp('Lists page documents in the active site scope with their latest sealed revision numbers.')]
final readonly class ListPagesOperation
{
    public const string OPERATION_ID = 'cms.page.list';

    public function __construct(
        private DocumentRepository $documents,
    ) {}

    /**
     * @return array{siteId: string, locale: string, count: int, pages: list<array{nodeId: string, locale: string, latestRevision: int}>}
     */
    public function handle(
        ExecutionContext $ctx,
        ?string $locale = null,
        #[Input(min: 1, max: 500)] int $limit = 100,
    ): array {
        $pages = [];

        foreach ($this->documents->pageKeys($ctx) as $key) {
            if ($locale !== null && $key->locale !== $locale) {
                continue;
            }
            $pages[] = [
                'nodeId' => $key->nodeId,
                'locale' => $key->locale,
                'latestRevision' => $this->documents->latestRevisionNumber($ctx, new DocumentKey($ctx, $key->nodeId, $key->locale)),
            ];
            if (count($pages) >= $limit) {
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
