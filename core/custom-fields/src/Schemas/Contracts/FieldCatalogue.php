<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas\Contracts;

use FlexCMS\CustomFields\Schemas\Data\FieldSchemaSnapshot;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface FieldCatalogue
{
    public function snapshot(DataScope $scope, EntityHandle $entity): FieldSchemaSnapshot;
}
