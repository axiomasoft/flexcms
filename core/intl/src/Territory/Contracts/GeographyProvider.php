<?php

declare(strict_types=1);

namespace Flex\Intl\Territory\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Intl\Territory\Data\DatasetManifest;
use Flex\Intl\Territory\Data\GeographyQuery;
use Flex\Intl\Territory\Data\ReferenceCursor;
use Flex\Intl\Territory\Data\ReferencePage;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface GeographyProvider
{
    public function describe(DataScope $scope): DatasetManifest;

    public function query(DataScope $scope, GeographyQuery $query, ?ReferenceCursor $after = null): ReferencePage;
}
