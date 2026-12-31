<?php

declare(strict_types=1);

namespace Flex\Site\Data;

final readonly class BindingMatch
{
    public function __construct(
        public string $installationId,
        public string $accountId,
        public string $siteId,
        public string $bindingId,
        public string $host,
        public string $pathPrefix,
        public string $locale,
        public string $defaultLocale,
        public string $appId,
    ) {}

    public function siteRef(): SiteRef
    {
        return new SiteRef($this->installationId, $this->siteId);
    }
}
