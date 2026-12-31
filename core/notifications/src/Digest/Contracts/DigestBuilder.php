<?php

declare(strict_types=1);

namespace Flex\Notifications\Digest\Contracts;

use Flex\Notifications\Digest\Data\DigestRef;
use Flex\Notifications\Digest\Data\DigestWindow;
use Flex\Notifications\Inbox\Data\NotificationContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DigestBuilder
{
    public function build(NotificationContext $context, DigestWindow $window): ?DigestRef;
}
