<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Currency\Contracts;

use FlexCMS\Intl\Currency\Data\RateLookup;
use FlexCMS\Intl\Currency\Data\RateQuery;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RateProvider
{
    public function lookup(RateQuery $query): RateLookup;
}
