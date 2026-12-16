<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Contracts;

use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\Sites\SiteScope;

interface ActiveGrantUses
{
    /** Exact membership in the current T11 manifest. */
    public function contains(SiteScope $site, GrantRef $ref): bool;
}
