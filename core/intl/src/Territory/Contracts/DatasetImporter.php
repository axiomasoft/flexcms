<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Territory\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Intl\Territory\Data\DatasetCandidate;
use FlexCMS\Intl\Territory\Data\DatasetGeneration;
use FlexCMS\Intl\Territory\Data\DatasetReceipt;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DatasetImporter
{
    public function publish(DataScope $scope, DatasetCandidate $candidate, DatasetGeneration $expected): DatasetReceipt;
}
