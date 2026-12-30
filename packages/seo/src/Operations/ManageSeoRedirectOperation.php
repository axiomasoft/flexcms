<?php

declare(strict_types=1);

namespace FlexCMS\Seo\Operations;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Operations\UpsertRedirectOperation;

/**
 * Delegates all SEO redirect mutations strictly to `packages/publication`'s `pub_redirects` writer.
 */
final readonly class ManageSeoRedirectOperation
{
    public const string OPERATION_ID = 'seo.redirect.upsert';

    public function __construct(
        private UpsertRedirectOperation $upsertRedirect,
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
        return $this->upsertRedirect->handle(
            ctx: $ctx,
            sourcePath: $sourcePath,
            targetPath: $targetPath,
            statusCode: $statusCode,
            active: $active,
            locale: $locale,
        );
    }
}
