<?php

declare(strict_types=1);

namespace FlexCMS\ImportExport\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CancellationSignal
{
    public function isCancelled(): bool;
}
