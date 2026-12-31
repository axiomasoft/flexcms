<?php

declare(strict_types=1);

namespace Flex\Publication\Seo;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Contracts\SitemapUrlContributor;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\ReleaseRef;
use Flex\Publication\Routes\CompileRoutes;

/**
 * Builds deterministic XML sitemap (`GET /sitemap.xml`) strictly from
 * `pub_routes` where `kind = 'canonical' AND indexable = true` plus optional
 * {@see SitemapUrlContributor} URLs, emitting `<lastmod>` and `xhtml:link` alternates.
 */
final readonly class SitemapGenerator
{
    /** @param iterable<SitemapUrlContributor> $contributors */
    public function __construct(
        private ReleaseRepository $releases,
        private iterable $contributors = [],
    ) {}

    public function generate(ExecutionContext $scope, ?ReleaseRef $ref = null, ?string $defaultLastmod = null): string
    {
        $targetRef = $ref ?? $this->releases->head($scope);
        $manifest = $targetRef->releaseNo === null ? null : $this->releases->load($scope, $targetRef);

        if ($manifest instanceof Manifest) {
            $domain = rtrim(strtolower($manifest->canonicalDomain !== '' ? $manifest->canonicalDomain : 'localhost'), '/');
            $byTarget = [];
            /** @var array<string, array{loc: string, targetKey: string, lastmod: ?string, changefreq: ?string, priority: ?string}> $urlsByLoc */
            $urlsByLoc = [];

            foreach ($this->releases->listRoutesForRelease($scope, $manifest->releaseNo) as $route) {
                if (($route['kind'] ?? '') !== 'canonical' || ! (bool) ($route['indexable'] ?? false)) {
                    continue;
                }
                $path = (string) ($route['normalized_path'] ?? '/');
                $owner = (string) ($route['owner'] ?? '');
                $target = (string) ($route['target'] ?? '');
                $locale = (string) ($route['locale'] ?? '');
                $href = 'https://'.$domain.CompileRoutes::encodeCanonicalPath($path);
                $targetKey = $owner.'|'.$target;
                $byTarget[$targetKey][$locale] = $href;
                $lastmod = is_string($route['updated_at'] ?? null) && $route['updated_at'] !== ''
                    ? $route['updated_at']
                    : $defaultLastmod;
                $urlsByLoc[$href] = [
                    'loc' => $href,
                    'targetKey' => $targetKey,
                    'lastmod' => $lastmod,
                    'changefreq' => null,
                    'priority' => null,
                ];
            }

            foreach ($this->contributors as $contributor) {
                foreach ($contributor->contribute($scope, $manifest) as $extra) {
                    $rawPath = trim($extra['path']);
                    if ($rawPath === '' || ! str_starts_with($rawPath, '/')) {
                        continue;
                    }
                    $locale = trim($extra['locale']);
                    $href = 'https://'.$domain.CompileRoutes::encodeCanonicalPath($rawPath);
                    $targetKey = is_string($extra['targetKey'] ?? null) && $extra['targetKey'] !== ''
                        ? $extra['targetKey']
                        : 'ext|'.$rawPath;
                    if ($locale !== '') {
                        $byTarget[$targetKey][$locale] = $href;
                    }
                    if (! isset($urlsByLoc[$href])) {
                        $urlsByLoc[$href] = [
                            'loc' => $href,
                            'targetKey' => $targetKey,
                            'lastmod' => isset($extra['lastmod']) && $extra['lastmod'] !== '' ? $extra['lastmod'] : $defaultLastmod,
                            'changefreq' => isset($extra['changefreq']) && $extra['changefreq'] !== '' ? $extra['changefreq'] : null,
                            'priority' => isset($extra['priority']) && $extra['priority'] !== '' ? $extra['priority'] : null,
                        ];
                    }
                }
            }

            $xmlLines = [
                '<?xml version="1.0" encoding="UTF-8"?>',
                '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">',
            ];

            $e = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            foreach ($urlsByLoc as $entry) {
                $xmlLines[] = '  <url>';
                $xmlLines[] = '    <loc>'.$e($entry['loc']).'</loc>';
                if ($entry['lastmod'] !== null && $entry['lastmod'] !== '') {
                    $xmlLines[] = '    <lastmod>'.$e($entry['lastmod']).'</lastmod>';
                }
                if ($entry['changefreq'] !== null) {
                    $xmlLines[] = '    <changefreq>'.$e($entry['changefreq']).'</changefreq>';
                }
                if ($entry['priority'] !== null) {
                    $xmlLines[] = '    <priority>'.$e($entry['priority']).'</priority>';
                }
                $alternates = $byTarget[$entry['targetKey']] ?? [];
                if (count($alternates) > 1) {
                    ksort($alternates, SORT_STRING);
                    foreach ($alternates as $loc => $altHref) {
                        $xmlLines[] = '    <xhtml:link rel="alternate" hreflang="'.$e($loc).'" href="'.$e($altHref).'" />';
                    }
                }
                $xmlLines[] = '  </url>';
            }
            $xmlLines[] = '</urlset>';

            return implode("\n", $xmlLines)."\n";
        }

        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            ."<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\" xmlns:xhtml=\"http://www.w3.org/1999/xhtml\">\n"
            ."</urlset>\n";
    }
}
