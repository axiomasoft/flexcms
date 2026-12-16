<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Contracts;

use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\Sites\SiteScope;

interface Retention
{
    /** Under owner locks, verify expiry and absence from prepared, retained and other snapshots. */
    public function canRelease(SiteScope $site, GrantRef $ref): bool;
}
