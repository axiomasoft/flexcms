<?php

declare(strict_types=1);

namespace Chatom\Operations\Pipeline;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Declared effect policy, not a security sandbox for arbitrary PHP handlers.
 * Db uses the operation's space connection: owner Persist, core locks, contributed Project/Record writes.
 * Admission is bounded pretransaction I/O used only to accept/reject or normalize the command (e.g. rate limiting
 * or a media probe). Handlers must bound calls, payload and driver timeouts; it promises no durable business work.
 * Dispatch is business delivery (network, queue, filesystem, broadcast) only after the outer commit. Required
 * delivery still needs a durable intent recorded before commit; this metadata provides no retry guarantee.
 * No admission or delivery I/O may run in Lock..Record.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
enum Effects: string
{
    case None = 'none';
    case Db = 'db';

    case Admission = 'admission';

    case Dispatch = 'dispatch';
}
