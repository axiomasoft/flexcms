<?php

declare(strict_types=1);

namespace FlexCMS\Sites;

final readonly class SiteKey
{
    public function __construct(public string $installationId, public string $siteId) {}

    public function equals(self $other): bool
    {
        return $this->installationId === $other->installationId
            && $this->siteId === $other->siteId;
    }

    /** @return array{installation_id: string, site_id: string} */
    public function columns(): array
    {
        return ['installation_id' => $this->installationId, 'site_id' => $this->siteId];
    }
}
