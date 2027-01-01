<?php

declare(strict_types=1);

namespace Flex\Publication\Config;

use Flex\Publication\Cache\LaravelPageCache;
use Flex\Publication\Data\PublicationCacheOptions;
use Packman\Config\Contracts\ConfigReader;
use Packman\Config\Contracts\ConfigSection;

final class PublicationCacheConfigSection implements ConfigSection
{
    public function key(): string
    {
        return 'publication';
    }

    public function settingsClass(): string
    {
        return PublicationCacheOptions::class;
    }

    public function compile(ConfigReader $config): PublicationCacheOptions
    {
        return new PublicationCacheOptions(
            releaseStore: $config->nullableString('release_cache_store'),
            candidateStore: $config->nullableString('candidate_cache_store'),
            pageStore: $config->nullableString('page_cache_store'),
            pageTtlSeconds: $config->int('page_cache_ttl', LaravelPageCache::DEFAULT_TTL_SECONDS, 1, 7 * 86400),
        );
    }
}
