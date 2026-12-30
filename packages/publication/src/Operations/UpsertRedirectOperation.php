<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Operations;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Redirects\RedirectManager;
use FlexCMS\Tools\Attributes\McpExposure;
use FlexCMS\Tools\Attributes\ToolAnnotations;

#[McpExposure(
    toolName: 'cms.redirect.upsert',
    category: 'draft',
    annotations: new ToolAnnotations(
        readOnlyHint: false,
        destructiveHint: false,
        idempotentHint: true,
        openWorldHint: false,
    ),
    description: 'Creates or updates a site-scoped HTTP redirect (301/302/307/308/410), rejecting self-loops and multi-hop chains.',
)]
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
        ?string $targetPath,
        int $statusCode = 301,
        bool $active = true,
        ?string $locale = null,
    ): array {
        $targetLocale = $locale !== null && $locale !== '' ? $locale : $ctx->locale;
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
