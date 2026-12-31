<?php

declare(strict_types=1);

namespace Flex\Site\Data;

final readonly class SiteRef
{
    public function __construct(
        public string $installationId,
        public string $siteId,
    ) {}

    public function equals(self $other): bool
    {
        return $this->installationId === $other->installationId
            && $this->siteId === $other->siteId;
    }
}
