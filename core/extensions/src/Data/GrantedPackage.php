<?php

declare(strict_types=1);

namespace Flex\Extensions\Data;

final readonly class GrantedPackage
{
    public function __construct(
        public PackagePurchase $purchase,
        public int $grantVersion,
        public string $manifest,
    ) {}
}
