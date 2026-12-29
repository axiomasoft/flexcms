<?php

declare(strict_types=1);

namespace Chatom\Operations\Pipeline;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * One step of an operation. The runner calls every applicable stage in compiled order; a stage cannot skip
 * the ones after it — the only way to stop an operation is to throw. Stages are resolved from the container
 * per operation, so constructor dependencies are fine; per-operation state lives in the context, never on
 * the stage.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface Stage
{
    public function handle(OperationContext $context): void;
}
