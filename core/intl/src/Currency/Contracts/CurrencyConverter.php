<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Currency\Contracts;

use Brick\Money\Money;
use FlexCMS\Intl\Currency\Data\RateSnapshot;
use FlexCMS\Intl\Currency\Laravel\ConversionPolicy;
use FlexCMS\Intl\Currency\Laravel\ConversionReceipt;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CurrencyConverter
{
    public function convert(Money $amount, RateSnapshot $rate, ConversionPolicy $policy): ConversionReceipt;
}
