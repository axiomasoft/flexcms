<?php

declare(strict_types=1);

namespace Flex\Search\Projection\Contracts;

use Flex\Foundation\Data\Data\RecordRef;
use Flex\Search\Projection\Data\ProjectedValues;
use Flex\Search\Projection\Data\ProjectionContext;
use Flex\Search\Projection\Data\ProjectionFields;
use Flex\Search\Projection\Data\ProjectionSelection;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface SearchProjectionContributor
{
    public function describe(ProjectionContext $context): ProjectionFields;

    public function project(ProjectionContext $context, RecordRef $record, ProjectionSelection $selection): ProjectedValues;
}
