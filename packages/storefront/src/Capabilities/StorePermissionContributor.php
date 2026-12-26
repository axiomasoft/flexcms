<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Capabilities;

use FlexCMS\Sites\Contracts\ModulePermissionContributor;

final class StorePermissionContributor implements ModulePermissionContributor
{
    public function modulePermissions(): array
    {
        return ['orders', 'catalog'];
    }
}
