<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Contracts;

use Flex\Foundation\Context\Data\ProviderEffectRef;
use Flex\Foundation\Context\Data\ProviderEffectStatus;
use Flex\Foundation\Context\Data\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface ProviderEffectRecovery
{
    public function assertReceipt(ProviderEffectStatus $status, ConnectionInterface $connection): TenantContext;

    public function recover(ProviderEffectRef $effect): bool;
}
