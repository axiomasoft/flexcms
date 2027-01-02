<?php

declare(strict_types=1);

namespace Flex\Operations\Testing;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ProviderKeyHandler
{
    public static string $mode = 'timeout';

    /** @return array{provider_status: string} */
    public function handle(): array
    {
        return match (self::$mode) {
            'committed' => ['provider_status' => 'done'],
            default => throw new RuntimeException('provider timeout'),
        };
    }
}
