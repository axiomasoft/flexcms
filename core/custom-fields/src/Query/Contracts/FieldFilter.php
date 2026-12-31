<?php

declare(strict_types=1);

namespace Flex\CustomFields\Query\Contracts;

use Flex\CustomFields\Query\Data\FilterNode;
use Flex\CustomFields\Query\Data\FilterPlan;
use Flex\CustomFields\Schemas\Data\FieldSchemaSnapshot;
use Flex\Foundation\Data\Data\DataScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface FieldFilter
{
    public function compile(DataScope $scope, FieldSchemaSnapshot $schema, FilterNode $filter): FilterPlan;
}
