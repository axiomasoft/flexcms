<?php

declare(strict_types=1);

namespace Flex\CustomFields\Schemas\Contracts;

use Flex\CustomFields\Schemas\Data\FieldId;
use Flex\CustomFields\Schemas\Data\SchemaRevision;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface FieldSchemaDependencies
{
    /** @return list<string> */
    public function references(DataScope $scope, EntityHandle $entity, FieldId $field, SchemaRevision $revision): array;
}
