<?php

declare(strict_types=1);

namespace Flex\Foundation\Observability\Internal;

use Flex\Foundation\Observability\Contracts\OperationObserver;
use Flex\Foundation\Observability\Data\OperationCompleted;
use Flex\Foundation\Observability\Data\OperationFailed;
use Flex\Foundation\Observability\Data\OperationStarted;
use Packman\Attributes\Internal;

#[Internal]
final class NullOperationObserver implements OperationObserver
{
    public function started(OperationStarted $event): void {}

    public function completed(OperationCompleted $event): void {}

    public function failed(OperationFailed $event): void {}
}
