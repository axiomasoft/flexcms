<?php

declare(strict_types=1);

namespace Chatom\Events\Contracts;

use Chatom\Events\EventId;
use Chatom\Events\IntegrationEvent;
use Chatom\Operations\Pipeline\OperationContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface IntegrationEvents
{
    /** Requires the owning registered Record stage and its live space transaction. */
    public function record(OperationContext $context, IntegrationEvent $event): EventId;
}
