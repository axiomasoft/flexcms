<?php

declare(strict_types=1);

namespace Flex\Tenancy\Membership\Data;

use Flex\Tenancy\Membership\Internal\Transport\Value;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class PairKey
{
    public function __construct(
        public string $accountId,
        public string $identityId,
    ) {
        Value::uuid($accountId);
        Value::uuid($identityId);
    }
}
