<?php

declare(strict_types=1);

namespace Flex\Publication\Adapters;

use Flex\Foundation\Context\ExecutionContext;
use Flex\Kernel\Runtime\Resettable;
use Flex\Publication\Contracts\ExtensionGate;

final class ExtensionDisplay implements ExtensionGate, Resettable
{
    /** @var array<string, array{enabled: bool, grantVersion: int, fallback: bool}> */
    private array $grants = [];

    public function setGrant(ExecutionContext $scope, string $package, bool $enabled, int $grantVersion, bool $fallback = false): void
    {
        $this->grants[$this->key($scope, $package)] = [
            'enabled' => $enabled,
            'grantVersion' => $grantVersion,
            'fallback' => $fallback,
        ];
    }

    public function forRender(ExecutionContext $scope, string $package, int $grantVersion): array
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

    private function key(ExecutionContext $scope, string $package): string
    {
        return "{$scope->installationId}|{$scope->scope->scopeId}|{$package}";
    }
}
