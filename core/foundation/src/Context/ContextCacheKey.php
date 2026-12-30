<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context;

use InvalidArgumentException;

final class ContextCacheKey
{
    public static function for(ExecutionContext $ctx, string $suffix): string
    {
        if ($suffix === '') {
            throw new InvalidArgumentException('Cache key suffix must be non-empty.');
        }

        return sprintf(
            't:%s:s:%s:l:%s:c:%s:%s',
            $ctx->tenantId,
            $ctx->scope->scopeId,
            $ctx->locale,
            $ctx->channel,
            $suffix,
        );
    }

    public static function assertAllowedStore(string $storeName): void
    {
        if (strtolower(trim($storeName)) === 'octane') {
            throw new InvalidArgumentException('The octane cache store is forbidden for ExecutionContext-scoped data.');
        }
    }
}
