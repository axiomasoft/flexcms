<?php

declare(strict_types=1);

namespace Flex\Site\Adapters;

use Flex\Site\Contracts\SiteDirectory;
use Flex\Site\Models\Site;

final readonly class EloquentSiteDirectory implements SiteDirectory
{
    public function findById(string $installationId, string $siteId): ?Site
    {
        return Site::query()->where('installation_id', $installationId)->where('site_id', $siteId)->first();
    }

    public function findByHandle(string $installationId, string $handle): ?Site
    {
        return Site::query()->where('installation_id', $installationId)->where('handle', $handle)->first();
    }

    public function listActive(string $installationId): array
    {
        return array_values(Site::query()->where('installation_id', $installationId)->where('is_active', true)->get()->sortBy('handle')->all());
    }
}
