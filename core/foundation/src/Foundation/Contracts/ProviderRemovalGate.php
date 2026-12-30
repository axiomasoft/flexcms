<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Foundation\Contracts;

use FlexCMS\Foundation\Foundation\Data\ModuleRef;
use FlexCMS\Foundation\Foundation\Data\PlanDigest;
use FlexCMS\Foundation\Foundation\Data\RemovalApproval;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface ProviderRemovalGate
{
    public function prepare(ModuleRef $provider, PlanDigest $installed, PlanDigest $proposed): RemovalApproval;

    public function consume(RemovalApproval $approval, PlanDigest $installed): void;
}
