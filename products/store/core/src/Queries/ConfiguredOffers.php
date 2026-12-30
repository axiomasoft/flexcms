<?php

declare(strict_types=1);

namespace FlexStore\Core\Queries;

use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Contracts\OfferSource;
use FlexStore\Core\Data\OfferSelection;

final class ConfiguredOffers implements OfferSource
{
    public function select(ExecutionContext $context, Principal $principal, OfferSelection $selection): array
    {
        return $selection->ids;
    }
}
