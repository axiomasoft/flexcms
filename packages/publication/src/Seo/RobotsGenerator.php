<?php

declare(strict_types=1);

namespace Flex\Publication\Seo;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ReleaseRepository;
use Flex\Publication\Data\Manifest;
use Flex\Publication\Data\ReleaseRef;

/**
 * Builds `GET /robots.txt` for the active site with canonical sitemap reference
 * and standard disallow rules for editorial/API paths.
 */
final readonly class RobotsGenerator
{
    public function __construct(private ReleaseRepository $releases) {}

    public function generate(ExecutionContext $scope, ?ReleaseRef $ref = null): string
    {
        $targetRef = $ref ?? $this->releases->head($scope);
        $manifest = $targetRef->releaseNo === null ? null : $this->releases->load($scope, $targetRef);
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
