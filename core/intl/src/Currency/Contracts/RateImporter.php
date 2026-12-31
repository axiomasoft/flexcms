<?php

declare(strict_types=1);

namespace Flex\Intl\Currency\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\WriteToken;
use Flex\Intl\Currency\Data\RateBatch;
use Flex\Intl\Currency\Data\RateImportReceipt;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RateImporter
{
    public function import(DataScope $scope, RateBatch $batch, WriteToken $token): RateImportReceipt;
}
