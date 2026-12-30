<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Currency\Contracts;

use FlexCMS\Intl\Currency\Data\CurrencyInfo;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CurrencyMetadata
{
    public function get(string $currencyCode): CurrencyInfo;
}
