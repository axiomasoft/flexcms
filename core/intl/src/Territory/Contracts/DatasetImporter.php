<?php

declare(strict_types=1);

namespace Flex\Intl\Territory\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Intl\Territory\Data\DatasetCandidate;
use Flex\Intl\Territory\Data\DatasetGeneration;
use Flex\Intl\Territory\Data\DatasetReceipt;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DatasetImporter
{
    public function publish(DataScope $scope, DatasetCandidate $candidate, DatasetGeneration $expected): DatasetReceipt;
}
