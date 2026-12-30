<?php

declare(strict_types=1);

namespace FlexCMS\CustomFields\Query\Contracts;

use FlexCMS\CustomFields\Query\Data\FilterNode;
use FlexCMS\CustomFields\Query\Data\FilterPlan;
use FlexCMS\CustomFields\Schemas\Data\FieldSchemaSnapshot;
use FlexCMS\Foundation\Data\Data\DataScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface FieldFilter
{
    public function compile(DataScope $scope, FieldSchemaSnapshot $schema, FilterNode $filter): FilterPlan;
}
