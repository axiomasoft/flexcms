<?php

declare(strict_types=1);

namespace Chatom\Outbox\Exceptions;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use RuntimeException;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class DeliveryIntentConflict extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('DELIVERY_INTENT_CONFLICT: the existing identity has different immutable content.');
    }
}
