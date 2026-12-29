<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Seo;

use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Publication\Routes\CompileRoutes;
use FlexCMS\Sites\SiteScope;

/**
 * Builds deterministic XML sitemap (`GET /sitemap.xml`) from the active
 * generation's indexable canonical routes, including `xhtml:link` hreflang alternates.
 */
final readonly class SitemapGenerator
{
    public function __construct(private GenerationRepository $generations) {}

    public function generate(SiteScope $scope): string
    {
        $head = $this->generations->head($scope);
        $manifest = $head->generation === null ? null : $this->generations->load($scope, $head);

        $urls = [];
        if ($manifest instanceof Manifest) {
            $domain = rtrim(strtolower($manifest->canonicalDomain !== '' ? $manifest->canonicalDomain : 'localhost'), '/');
            $byTarget = [];
            foreach ($manifest->routes as $route) {
                if ($route->kind !== 'canonical' || ! $route->indexable) {
                    continue;
                }
                $href = 'https://'.$domain.CompileRoutes::encodeCanonicalPath($route->normalizedPath);
                $byTarget[$route->owner.'|'.$route->target][$route->locale] = $href;
                $urls[] = [
                    'loc' => $href,
                    'targetKey' => $route->owner.'|'.$route->target,
                ];
            }

            $xmlLines = [
                '<?xml version="1.0" encoding="UTF-8"?>',
                '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">',
            ];

            $e = static fn (string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            foreach ($urls as $entry) {
                $xmlLines[] = '  <url>';
                $xmlLines[] = '    <loc>'.$e($entry['loc']).'</loc>';
                $alternates = $byTarget[$entry['targetKey']] ?? [];
                if (count($alternates) > 1) {
                    ksort($alternates, SORT_STRING);
                    foreach ($alternates as $locale => $altHref) {
                        $xmlLines[] = '    <xhtml:link rel="alternate" hreflang="'.$e($locale).'" href="'.$e($altHref).'" />';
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
