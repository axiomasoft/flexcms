<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Installation;

use FlexCMS\Sites\SiteKey;

final readonly class SiteReceipt
{
    public function __construct(public SiteKey $key, public string $domain) {}
}
