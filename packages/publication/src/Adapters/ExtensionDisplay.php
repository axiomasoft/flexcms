<?php

declare(strict_types=1);

namespace Flex\Publication\Adapters;

use Flex\Kernel\Runtime\Resettable;
use Flex\Publication\Contracts\ExtensionGate;
use Flex\Publication\Internal\ScopeContext;

final class ExtensionDisplay implements ExtensionGate, Resettable
{
    /** @var array<string, array{enabled: bool, grantVersion: int, fallback: bool}> */
    private array $grants = [];

    public function setGrant(object $scope, string $package, bool $enabled, int $grantVersion, bool $fallback = false): void
    {
        $this->grants[$this->key($scope, $package)] = [
            'enabled' => $enabled,
            'grantVersion' => $grantVersion,
            'fallback' => $fallback,
        ];
    }

    public function forRender(object $scope, string $package, int $grantVersion): array
    {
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

    public function reset(): void
    {
        $this->grants = [];
    }

    private function key(object $scope, string $package): string
    {
        $ctx = ScopeContext::from($scope);

        return "{$ctx->installationId}|{$ctx->siteId}|{$package}";
    }
}
