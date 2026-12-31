<?php

declare(strict_types=1);

namespace Flex\Search\Query\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Search\Index\Data\IndexTarget;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface LiveCandidateDriver extends CandidateDriver
{
    public function target(DataScope $scope, EntityHandle $entity, string $mappingDigest): IndexTarget;
}
