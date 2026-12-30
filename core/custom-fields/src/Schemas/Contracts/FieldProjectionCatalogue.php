<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas\Contracts;

use FlexCMS\CustomFields\Schemas\Data\FieldProjectionSchema;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Provides policy-independent structural capabilities for trusted server-side composition.
 * Use FieldCatalogue for caller-visible field descriptions and FieldValues for authorized values.
 */
#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface FieldProjectionCatalogue
{
    public function snapshot(DataScope $scope, EntityHandle $entity): FieldProjectionSchema;
}
