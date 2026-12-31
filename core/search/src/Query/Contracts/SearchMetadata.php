<?php

declare(strict_types=1);

namespace Flex\Search\Query\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\EntityHandle;
use Flex\Search\Query\Data\SearchDescription;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface SearchMetadata
{
    public function describe(DataScope $scope, EntityHandle $entity): SearchDescription;
}
