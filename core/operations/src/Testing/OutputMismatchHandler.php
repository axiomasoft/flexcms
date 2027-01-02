<?php

declare(strict_types=1);

namespace Flex\Operations\Testing;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class OutputMismatchHandler
{
    /** @return array{unexpected: string} */
    public function handle(): array
    {
        return ['unexpected' => 'field'];
    }
}
