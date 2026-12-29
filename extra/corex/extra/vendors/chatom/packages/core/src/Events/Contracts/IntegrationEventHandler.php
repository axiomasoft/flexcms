<?php

declare(strict_types=1);

namespace Chatom\Events\Contracts;

use Chatom\Events\EventDelivery;
use Chatom\Outbox\Data\DeliveryResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface IntegrationEventHandler
{
    /** At least once, outside the producer transaction, after a current recipient authorization check. */
    public function deliver(EventDelivery $event): DeliveryResult;
}
