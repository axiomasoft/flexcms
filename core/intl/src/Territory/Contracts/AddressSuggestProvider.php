<?php

declare(strict_types=1);

namespace FlexCMS\Intl\Territory\Contracts;

use FlexCMS\Intl\Territory\Data\AddressQuery;
use FlexCMS\Intl\Territory\Data\SuggestionLimits;
use FlexCMS\Intl\Territory\Data\SuggestionResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AddressSuggestProvider
{
    public function suggest(AddressQuery $query, SuggestionLimits $limits): SuggestionResult;
}
