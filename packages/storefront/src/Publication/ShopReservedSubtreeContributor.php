<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Publication;

use FlexCMS\Publication\Contracts\ReservedSubtreeContributor;

final class ShopReservedSubtreeContributor implements ReservedSubtreeContributor
{
    public function reservedSubtrees(): array
    {
        return ['/shop'];
    }
}
