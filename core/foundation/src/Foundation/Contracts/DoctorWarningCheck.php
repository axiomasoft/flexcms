<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Contracts;

/**
 * Optional companion to `DoctorCheck` for non-fatal warnings reported by `flex:doctor`.
 */
interface DoctorWarningCheck
{
    /** @return list<string> */
    public function warnings(): array;
}
