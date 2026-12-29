<?php

declare(strict_types=1);

namespace App\Publication;

use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Sites\SiteScope;

/**
 * Host adapter checking extension render grants per site (C5/C9/T17 handoff).
 * Fails closed if a package is disabled or grantVersion changed; re-enabling does not clear fallback automatically.
 */
final class ExtensionDisplay implements ExtensionGate
{
    /** @var array<string, array{enabled: bool, grantVersion: int, fallback: bool}> */
    private array $grants = [];

    public function setGrant(SiteScope $scope, string $package, bool $enabled, int $grantVersion, bool $fallback = false): void
    {
        $this->grants[$this->key($scope, $package)] = [
            'enabled' => $enabled,
            'grantVersion' => $grantVersion,
            'fallback' => $fallback,
        ];
    }

    public function forRender(object $scope, string $package, int $grantVersion): array
    {
        if (! $scope instanceof SiteScope) {
            return ['allowed' => false, 'reason' => 'scope_mismatch', 'grantVersion' => 0, 'fallback' => true];
        }
        $entry = $this->grants[$this->key($scope, $package)] ?? null;
        if ($entry === null) {
            return [
                'allowed' => false,
                'reason' => 'grant_missing',
                'grantVersion' => 0,
                'fallback' => true,
            ];
        }

        if (! $entry['enabled'] || $entry['grantVersion'] !== $grantVersion) {
            return [
                'allowed' => false,
                'reason' => ! $entry['enabled'] ? 'disabled' : 'grant_version_mismatch',
                'grantVersion' => $entry['grantVersion'],
                'fallback' => true,
            ];
        }

        return [
            'allowed' => true,
            'reason' => 'allowed',
            'grantVersion' => $entry['grantVersion'],
            'fallback' => $entry['fallback'],
        ];
    }

    private function key(SiteScope $scope, string $package): string
    {
        return "{$scope->installationId}|{$scope->siteId}|{$package}";
    }
}
