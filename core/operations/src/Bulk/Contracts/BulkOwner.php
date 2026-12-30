<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Bulk\Contracts;

use FlexCMS\Foundation\Data\Data\JsonDocument;
use FlexCMS\Operations\Bulk\Data\BulkContext;
use FlexCMS\Operations\Bulk\Data\BulkFailurePage;
use FlexCMS\Operations\Bulk\Data\BulkOwnerRef;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface BulkOwner
{
    public function admit(BulkContext $context): void;

    public function result(BulkContext $context, BulkOwnerRef $ref): ?JsonDocument;

    public function failures(BulkContext $context, BulkOwnerRef $ref, ?string $after, int $limit): ?BulkFailurePage;
}
