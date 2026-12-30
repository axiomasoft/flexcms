<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Digest\Contracts;

use FlexCMS\Notifications\Digest\Data\DigestRef;
use FlexCMS\Notifications\Digest\Data\DigestWindow;
use FlexCMS\Notifications\Inbox\Data\NotificationContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DigestBuilder
{
    public function build(NotificationContext $context, DigestWindow $window): ?DigestRef;
}
