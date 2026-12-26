<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Queries;

use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Contracts\OfferSource;
use FlexStore\Storefront\Data\OfferSelection;

final class ConfiguredOffers implements OfferSource
{
    public function select(SiteScope $scope, Viewer $viewer, OfferSelection $selection): array
    {
        return $selection->ids;
    }
}
