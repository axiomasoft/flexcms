<?php

declare(strict_types=1);

namespace Flex\Render\Release;

use Flex\Foundation\Foundation\Contracts\DoctorCheck;

final readonly class BlockReleaseDoctorCheck implements DoctorCheck
{
    public function __construct(
        private BlockReleases $releases,
    ) {}

    public function check(): array
    {
        return $this->releases->verifyAll();
    }
}
