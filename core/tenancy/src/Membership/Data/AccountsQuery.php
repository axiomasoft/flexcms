<?php

declare(strict_types=1);

namespace Flex\Tenancy\Membership\Data;

use Flex\Tenancy\Membership\Internal\Transport\Value;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class AccountsQuery
{
    public function __construct(public string $identityId, public string $product)
    {
        Value::uuid($identityId);
        Value::product($product);
    }
}
