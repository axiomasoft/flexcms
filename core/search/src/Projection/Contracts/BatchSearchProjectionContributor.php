<?php

declare(strict_types=1);

namespace Flex\Search\Projection\Contracts;

use Flex\Search\Projection\Data\ProjectedValues;
use Flex\Search\Projection\Data\ProjectionContext;
use Flex\Search\Projection\Data\ProjectionSelection;
use Flex\Search\Projection\Data\RecordRefs;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.1.0')]
interface BatchSearchProjectionContributor extends SearchProjectionContributor
{
    /**
     * @return array<string, ProjectedValues> Record ID => projected values
     */
    public function projectMany(ProjectionContext $context, RecordRefs $records, ProjectionSelection $selection): array;
}
