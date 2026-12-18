<?php

declare(strict_types=1);

namespace FlexCMS\MediaPublication\Contracts;

use FlexCMS\MediaPublication\GrantRef;
use FlexCMS\Sites\SiteScope;

interface ActiveImageLocations
{
    /** @return list<array{nodeId: string, locale: string, instance: string, slot: string}> */
    public function locations(SiteScope $site, GrantRef $ref): array;
}
