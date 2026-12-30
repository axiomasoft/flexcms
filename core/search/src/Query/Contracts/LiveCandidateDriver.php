<?php

declare(strict_types=1);

namespace FlexCMS\Search\Query\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Search\Index\Data\IndexTarget;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface LiveCandidateDriver extends CandidateDriver
{
    public function target(DataScope $scope, EntityHandle $entity, string $mappingDigest): IndexTarget;
}
