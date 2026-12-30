<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Formatting\Contracts;

use Brick\Money\Money;
use FlexCMS\Intl\Formatting\Data\FormatPolicy;
use FlexCMS\Intl\Formatting\Data\FormattedMoney;
use FlexCMS\Intl\Locale\Data\LocaleResolution;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MoneyFormatter
{
    public function format(Money $amount, LocaleResolution $locale, FormatPolicy $policy): FormattedMoney;
}
