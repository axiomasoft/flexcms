<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

use FlexCMS\Publication\Data\Manifest;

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
    public function contribute(object $scope, Manifest $manifest): array;
}
