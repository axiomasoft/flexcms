<?php

declare(strict_types=1);

namespace Flex\CustomFields\Schemas\Contracts;

use Flex\CustomFields\Schemas\Data\FieldSchemaSnapshot;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface FieldCatalogue
{
    public function snapshot(DataScope $scope, EntityHandle $entity): FieldSchemaSnapshot;
}
