<?php

declare(strict_types=1);

namespace Flex\Intl\Currency\Contracts;

use Brick\Money\Money;
use Flex\Intl\Currency\Data\RateSnapshot;
use Flex\Intl\Currency\Laravel\ConversionPolicy;
use Flex\Intl\Currency\Laravel\ConversionReceipt;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CurrencyConverter
{
    public function convert(Money $amount, RateSnapshot $rate, ConversionPolicy $policy): ConversionReceipt;
}
