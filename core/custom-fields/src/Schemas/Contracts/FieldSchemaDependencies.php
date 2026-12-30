<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Schemas\Contracts;

use FlexCMS\CustomFields\Schemas\Data\FieldId;
use FlexCMS\CustomFields\Schemas\Data\SchemaRevision;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface FieldSchemaDependencies
{
    /** @return list<string> */
    public function references(DataScope $scope, EntityHandle $entity, FieldId $field, SchemaRevision $revision): array;
}
