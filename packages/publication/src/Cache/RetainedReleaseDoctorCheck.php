<?php

declare(strict_types=1);

namespace Flex\Publication\Cache;

use Flex\Foundation\Foundation\Contracts\DoctorCheck;

final readonly class RetainedReleaseDoctorCheck implements DoctorCheck
{
    public function __construct(
        private PersistentReleaseStore $store,
    ) {}

    public function check(): array
    {
        return $this->store->verifyAll();
    }
}
