<?php

declare(strict_types=1);

namespace Flex\Access\Data;

use AzGuard\Kernel\Identity\PermissionKey;

final readonly class AccessOptions
{
    /** @param array<string, string> $policyPanels Local permission key to owning panel. */
    public function __construct(
        public string $panel,
        private array $policyPanels,
    ) {}

    public function permission(string $local): PermissionKey
    {
        return PermissionKey::of($this->policyPanels[$local] ?? $this->panel, $local);
    }
}
