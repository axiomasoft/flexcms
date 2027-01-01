<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Contracts;

/**
 * Looks up an active staff Principal within an installation without coupling
 * platform packages (e.g. core/operations) to core/identity models.
 */
interface StaffPrincipalLookup
{
    public function findActiveById(string $installationId, string $principalId): ?Principal;
}
