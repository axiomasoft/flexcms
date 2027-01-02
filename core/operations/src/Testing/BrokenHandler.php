<?php

declare(strict_types=1);

namespace Flex\Operations\Testing;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class BrokenHandler
{
    /** @return array<string, mixed> */
    public function handle(): array
    {
        throw new RuntimeException('SQLSTATE secret_password private_table');
    }
}
