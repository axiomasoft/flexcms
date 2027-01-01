<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Contracts;

/**
 * Extension point for installation diagnostics run by `flex:doctor`.
 */
interface DoctorCheck
{
    /** @return list<string> */
    public function check(): array;
}
