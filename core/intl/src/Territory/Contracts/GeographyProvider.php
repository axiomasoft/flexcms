<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Territory\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Intl\Territory\Data\DatasetManifest;
use FlexCMS\Intl\Territory\Data\GeographyQuery;
use FlexCMS\Intl\Territory\Data\ReferenceCursor;
use FlexCMS\Intl\Territory\Data\ReferencePage;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface GeographyProvider
{
    public function describe(DataScope $scope): DatasetManifest;

    public function query(DataScope $scope, GeographyQuery $query, ?ReferenceCursor $after = null): ReferencePage;
}
