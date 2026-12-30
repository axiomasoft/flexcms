<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Messaging\Contracts;

use Closure;
use FlexCMS\Foundation\Messaging\Data\ConsumerId;
use FlexCMS\Foundation\Messaging\Data\MessageEnvelope;
use FlexCMS\Foundation\Messaging\Enums\BrokerReceipt;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface BrokerReceiver
{
    /** @param Closure(ConnectionInterface,MessageEnvelope):void $apply Resolve the subscriber inside this callback. */
    public function consume(ConsumerId $consumer, string $restrictedRef, Closure $apply): BrokerReceipt;
}
