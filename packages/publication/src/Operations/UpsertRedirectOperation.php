<?php

declare(strict_types=1);

namespace Flex\Publication\Operations;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Invocation\Attributes\Input;
use Flex\Foundation\Invocation\Attributes\OperationSchema;
use Flex\Publication\Redirects\RedirectManager;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresPermission;

#[Operation(
    id: self::OPERATION_ID,
    mutation: true,
    idempotency: IdempotencyPolicy::OPTIONAL,
    version: 'v2',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/cms/redirects')]
#[RequiresPermission('cms.document.write')]
#[ExposeMcp('Creates or updates a site-scoped HTTP redirect (301/302/307/308/410), rejecting self-loops and multi-hop chains.')]
#[OperationSchema(mcpCategory: 'draft')]
final readonly class UpsertRedirectOperation
{
    public const string OPERATION_ID = 'cms.redirect.upsert';

    public function __construct(
        private RedirectManager $redirects,
    ) {}

    /**
     * @return array{ok: true, sourcePath: string, targetPath: ?string, statusCode: int, locale: string}
     */
    public function handle(
        ExecutionContext $ctx,
        string $sourcePath,
        ?string $targetPath = null,
        #[Input(in: [301, 302, 307, 308, 410])] int $statusCode = 301,
        bool $active = true,
        ?string $locale = null,
    ): array {
        $targetLocale = $locale ?? $ctx->locale;
        $this->redirects->save($ctx, $sourcePath, $targetPath, $statusCode, $active, $targetLocale);

        return [
            'ok' => true,
            'sourcePath' => $sourcePath,
            'targetPath' => $targetPath,
            'statusCode' => $statusCode,
            'locale' => $targetLocale,
        ];
    }
}
