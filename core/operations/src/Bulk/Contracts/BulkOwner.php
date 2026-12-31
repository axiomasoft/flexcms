<?php

declare(strict_types=1);

namespace Flex\Operations\Bulk\Contracts;

use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Operations\Bulk\Data\BulkContext;
use Flex\Operations\Bulk\Data\BulkFailurePage;
use Flex\Operations\Bulk\Data\BulkOwnerRef;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface BulkOwner
{
    public function admit(BulkContext $context): void;

    public function result(BulkContext $context, BulkOwnerRef $ref): ?JsonDocument;

    public function failures(BulkContext $context, BulkOwnerRef $ref, ?string $after, int $limit): ?BulkFailurePage;
}
