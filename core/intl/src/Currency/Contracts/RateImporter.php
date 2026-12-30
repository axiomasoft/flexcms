<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Currency\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Data\Data\WriteToken;
use FlexCMS\Intl\Currency\Data\RateBatch;
use FlexCMS\Intl\Currency\Data\RateImportReceipt;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RateImporter
{
    public function import(DataScope $scope, RateBatch $batch, WriteToken $token): RateImportReceipt;
}
