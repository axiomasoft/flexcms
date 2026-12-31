<?php

declare(strict_types=1);

namespace Flex\Notifications\Delivery\Contracts;

use Flex\Notifications\Delivery\Data\ChannelDescriptor;
use Flex\Notifications\Delivery\Data\DeliveryInput;
use Flex\Notifications\Delivery\Data\DeliveryOutcome;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface NotificationChannelDriver
{
    public function descriptor(): ChannelDescriptor;

    public function send(DeliveryInput $input): DeliveryOutcome;

    public function reconcile(DeliveryInput $input): DeliveryOutcome;
}
