<?php

declare(strict_types=1);

namespace Flex\Operations\Metadata\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Operations\Metadata\Data\MetadataView;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface EntityMetadata
{
    public function describe(DataScope $scope, EntityHandle $entity): MetadataView;
}
