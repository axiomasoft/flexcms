<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Data\Manifest;

/**
 * Extension port allowing optional products/modules (e.g. Store catalog, Docs, Blog)
 * to contribute canonical indexable URLs to `GET /sitemap.xml` without coupling Publication to them.
 */
interface SitemapUrlContributor
{
    /**
     * @return list<array{
     *     path: string,
     *     locale: string,
     *     lastmod?: string,
     *     changefreq?: string,
     *     priority?: string,
     *     targetKey?: string,
     * }>
     */
    public function contribute(ExecutionContext $scope, Manifest $manifest): array;
}
