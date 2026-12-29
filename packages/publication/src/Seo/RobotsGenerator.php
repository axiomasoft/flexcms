<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Seo;

use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Data\Manifest;
use FlexCMS\Sites\SiteScope;

/**
 * Builds `GET /robots.txt` for the active site with canonical sitemap reference
 * and standard disallow rules for editorial/API paths.
 */
final readonly class RobotsGenerator
{
    public function __construct(private GenerationRepository $generations) {}

    public function generate(SiteScope $scope): string
    {
        $head = $this->generations->head($scope);
        $manifest = $head->generation === null ? null : $this->generations->load($scope, $head);
        $domain = $manifest instanceof Manifest && $manifest->canonicalDomain !== ''
            ? rtrim(strtolower($manifest->canonicalDomain), '/')
            : null;

        $lines = [
            'User-agent: *',
            'Disallow: /admin/',
            'Disallow: /api/',
            'Disallow: /preview/',
            'Allow: /',
        ];

        if ($domain !== null) {
            $lines[] = '';
            $lines[] = 'Sitemap: https://'.$domain.'/sitemap.xml';
        }

        return implode("\n", $lines)."\n";
    }
}
