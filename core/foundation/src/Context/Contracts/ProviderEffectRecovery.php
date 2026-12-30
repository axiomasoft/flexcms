<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Contracts;

use FlexCMS\Foundation\Context\Data\ProviderEffectRef;
use FlexCMS\Foundation\Context\Data\ProviderEffectStatus;
use FlexCMS\Foundation\Context\Data\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface ProviderEffectRecovery
{
    public function assertReceipt(ProviderEffectStatus $status, ConnectionInterface $connection): TenantContext;

    public function recover(ProviderEffectRef $effect): bool;
}
