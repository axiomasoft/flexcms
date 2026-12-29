<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Extensions\ReadGrant;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/**
 * Host adapter bridging `FlexCMS\Extensions\ReadGrant` to `Publication`'s
 * `ExtensionGate` contract so `packages/extensions` has zero imports from
 * `packages/publication`.
 */
final readonly class ExtensionGateAdapter implements ExtensionGate
{
    public function __construct(
        private ReadGrant $grants,
        private ?ExtensionGate $prior = null,
    ) {}

    /** @return array<string, mixed>|null */
    public function palette(SiteScope $site, Viewer $viewer, string $id): ?array
    {
        return $this->grants->palette($site, $viewer, $id);
    }

    /** @return array{allowed: bool, reason: string, grantVersion: int, fallback: bool} */
    public function forRender(object $scope, string $package, int $grantVersion): array
    {
        if (! str_contains($package, '@') && $this->prior instanceof ExtensionGate) {
            return $this->prior->forRender($scope, $package, $grantVersion);
        }
        if (! $scope instanceof SiteScope) {
            return ['allowed' => false, 'reason' => 'scope_mismatch', 'grantVersion' => 0, 'fallback' => true];
        }

        return $this->grants->forRender($scope, $package, $grantVersion);
    }
}
