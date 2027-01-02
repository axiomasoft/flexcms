<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\Contracts\DocumentRepository;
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

        foreach ($this->documents->latestPageRevisions($ctx) as $nodeId => $locales) {
            foreach ($locales as $pageLocale => $revision) {
                if ($locale === null || $pageLocale === $locale) {
                    $pages[] = ['nodeId' => "{$nodeId}", 'locale' => $pageLocale, 'latestRevision' => $revision];
                }
            }
        }
        $pages = array_slice($pages, 0, $limit);

        return [
            'siteId' => $ctx->scope->scopeId,
            'locale' => $locale ?? $ctx->locale,
            'count' => count($pages),
            'pages' => $pages,
        ];
    }
}
