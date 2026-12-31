<?php

declare(strict_types=1);

namespace Flex\Tenancy\Provisioning\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ClaimRequest
{
    public function __construct(
        public string $requestKey,
        public string $clusterId,
        public string $templateId,
        public string $requestDigest,
    ) {}
}
