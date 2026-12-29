<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Messages\Data\PurgeMessage;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Public erasure contract for permanently purging a message and invoking all registered purge members. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessagePurge
{
    public function purge(PurgeMessage $command): void;
}
