<?php

declare(strict_types=1);

namespace Flex\Content\Operations;

use Flex\Content\CreatePage;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;
use Illuminate\Support\Str;

#[Operation(
    id: self::OPERATION_ID,
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/cms/pages', successStatus: 201)]
#[RequiresPermission('cms.document.write')]
#[ExposeMcp('Creates a new page draft in the active site (never publishes directly; safe for AI agents under idempotency key).')]
#[OperationSchema(mcpCategory: 'draft')]
final readonly class CreatePageDraftOperation
{
    public const string OPERATION_ID = 'cms.page.create_draft';

    public function __construct(
        private CreatePage $createPage,
    ) {}

    /**
     * @return array{nodeId: string, locale: string, editorUrl: string}
     */
    public function handle(
        ExecutionContext $ctx,
        Principal $actor,
        string $slug,
        string $title,
        ?string $locale = null,
        ?string $operationKey = null,
    ): array {
        $locale ??= $ctx->locale;
        $operationKey ??= (string) Str::uuid7();
        $nodeId = $this->createPage->handle($ctx, $actor, static fn (): array => ['slug' => $slug, 'title' => $title, 'locale' => $locale, 'operationKey' => $operationKey]);

        return [
            'nodeId' => $nodeId,
            'locale' => $locale,
            'editorUrl' => '/admin/pages/'.rawurlencode($nodeId).'/edit?locale='.rawurlencode($locale),
        ];
    }
}
