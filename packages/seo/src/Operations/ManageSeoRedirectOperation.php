<?php

declare(strict_types=1);

namespace Flex\Seo\Operations;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Operations\UpsertRedirectOperation;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;

/**
 * Delegates all SEO redirect mutations strictly to `packages/publication`'s `pub_redirects` writer.
 */
#[Operation(id: self::OPERATION_ID, mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, version: 'v2')]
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
        return $this->upsertRedirect->execute(
            ctx: $ctx,
            sourcePath: $sourcePath,
            targetPath: $targetPath,
            statusCode: $statusCode,
            active: $active,
            locale: $locale,
        );
    }
}
