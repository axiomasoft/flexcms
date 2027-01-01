<?php

declare(strict_types=1);

namespace Flex\Access\Data;

use Packman\Attributes\Api;

/**
 * Authorization decision for the resolved scope.
 * NotFound prevents leaking resource existence across site/scope boundaries.
 */
#[Api(since: '2.0')]
enum AccessDecision: string
{
    case Allow = 'allow';
    case Deny = 'deny';
    case NotFound = 'not_found';

    public function isAllowed(): bool
    {
        return $this === self::Allow;
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::Allow => 200,
            self::Deny => 403,
            self::NotFound => 404,
        };
    }

    public function errorCode(): ?string
    {
        return match ($this) {
            self::Allow => null,
            self::Deny => 'forbidden',
            self::NotFound => 'not_found',
        };
    }
}
