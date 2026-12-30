<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Observability\Contracts;

use FlexCMS\Foundation\Observability\Data\OperationCompleted;
use FlexCMS\Foundation\Observability\Data\OperationFailed;
use FlexCMS\Foundation\Observability\Data\OperationStarted;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OperationObserver
{
    public function started(OperationStarted $event): void;

    public function completed(OperationCompleted $event): void;

    public function failed(OperationFailed $event): void;
}
