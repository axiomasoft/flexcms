<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Installation;

final readonly class SiteSeed
{
    public function __construct(public string $siteId, public string $domain) {}
}
