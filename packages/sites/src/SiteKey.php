<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

final readonly class SiteKey
{
    public function __construct(public string $installationId, public string $siteId) {}

    public function columns(): array
    {
        return ['installation_id' => $this->installationId, 'site_id' => $this->siteId];
    }
}
