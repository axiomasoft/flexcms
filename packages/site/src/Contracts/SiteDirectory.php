<?php

declare(strict_types=1);

namespace FlexCMS\Site\Contracts;

use FlexCMS\Site\Models\Site;

interface SiteDirectory
{
    public function findById(string $installationId, string $siteId): ?Site;

    public function findByHandle(string $installationId, string $handle): ?Site;

    /** @return list<Site> */
    public function listActive(string $installationId): array;
}
