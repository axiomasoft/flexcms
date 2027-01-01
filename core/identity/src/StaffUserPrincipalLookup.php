<?php

declare(strict_types=1);

namespace Flex\Identity;

use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\StaffPrincipalLookup;
use Flex\Identity\Models\StaffUser;

final readonly class StaffUserPrincipalLookup implements StaffPrincipalLookup
{
    public function findActiveById(string $installationId, string $principalId): ?Principal
    {
        $staff = StaffUser::query()
            ->where('installation_id', $installationId)
            ->where('id', $principalId)
            ->first();

        return $staff instanceof StaffUser && $staff->mayAct() ? $staff : null;
    }
}
