<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Metadata\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Operations\Metadata\Data\MetadataView;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface EntityMetadata
{
    public function describe(DataScope $scope, EntityHandle $entity): MetadataView;
}
