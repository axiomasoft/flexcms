<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Observability\Internal;

use FlexCMS\Foundation\Observability\Contracts\OperationObserver;
use FlexCMS\Foundation\Observability\Data\OperationCompleted;
use FlexCMS\Foundation\Observability\Data\OperationFailed;
use FlexCMS\Foundation\Observability\Data\OperationStarted;
use Packman\Attributes\Internal;

#[Internal]
final class NullOperationObserver implements OperationObserver
{
    public function started(OperationStarted $event): void {}

    public function completed(OperationCompleted $event): void {}

    public function failed(OperationFailed $event): void {}
}
