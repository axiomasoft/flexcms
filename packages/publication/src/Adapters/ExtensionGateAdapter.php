<?php

declare(strict_types=1);

namespace Flex\Publication\Adapters;

use Flex\Extensions\ReadGrant;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Publication\Contracts\ExtensionGate;

final readonly class ExtensionGateAdapter implements ExtensionGate
{
    public function __construct(
        private ReadGrant $grants,
        private ?ExtensionGate $prior = null,
    ) {}

    /** @return array<string, mixed>|null */
    public function palette(ExecutionContext $site, ?Principal $viewer, string $id): ?array
    {
        return $this->grants->palette($site, $viewer, $id);
    }

    /** @return array{allowed: bool, reason: string, grantVersion: int, fallback: bool} */
    public function forRender(ExecutionContext $scope, string $package, int $grantVersion): array
    {
        if (! str_contains($package, '@') && $this->prior instanceof ExtensionGate) {
            return $this->prior->forRender($scope, $package, $grantVersion);
        }

        return $this->grants->forRender($scope, $package, $grantVersion);
    }
}
