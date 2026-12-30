<?php

declare(strict_types=1);

namespace FlexCMS\Search\Query\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\EntityHandle;
use FlexCMS\Search\Query\Data\SearchDescription;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface SearchMetadata
{
    public function describe(DataScope $scope, EntityHandle $entity): SearchDescription;
}
