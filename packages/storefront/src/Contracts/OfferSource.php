<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Contracts;

use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Data\OfferSelection;

interface OfferSource
{
    /** @return list<string> Public aliases only. */
    public function select(SiteScope $scope, Viewer $viewer, OfferSelection $selection): array;
}
