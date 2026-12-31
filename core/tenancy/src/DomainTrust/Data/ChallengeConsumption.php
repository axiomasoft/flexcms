<?php

declare(strict_types=1);

namespace Flex\Tenancy\DomainTrust\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ChallengeConsumption
{
    public function __construct(public bool $consumed) {}
}
