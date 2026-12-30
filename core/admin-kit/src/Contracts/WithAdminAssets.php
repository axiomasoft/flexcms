<?php

declare(strict_types=1);

namespace FlexCMS\AdminKit\Contracts;

use FlexCMS\AdminKit\Assets\AdminAsset;

/**
 * Implemented by module panel providers that ship pre-built JS/CSS admin assets
 * published offline via `flex:admin:publish-assets` with SRI integrity hashes (K10).
 */
interface WithAdminAssets
{
    /**
     * @return list<AdminAsset>
     */
    public function adminAssets(): array;
}
