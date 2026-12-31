<?php

declare(strict_types=1);

namespace Flex\Search\Index\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Search\Index\Data\IndexTarget;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface ActiveGenerations
{
    public function active(DataScope $scope, EntityHandle $entity): ?IndexTarget;
}
