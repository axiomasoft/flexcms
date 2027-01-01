<?php

declare(strict_types=1);

namespace Flex\Access\Contracts;

use Flex\Foundation\Context\Contracts\RevocablePrincipal;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** A staff session may delegate its own permissions only within its authenticated installation. */
#[Spi(kind: SpiKind::Implement, since: '2.0')]
interface StaffPrincipal extends RevocablePrincipal
{
    public function belongsToInstallation(string $installationId): bool;
}
