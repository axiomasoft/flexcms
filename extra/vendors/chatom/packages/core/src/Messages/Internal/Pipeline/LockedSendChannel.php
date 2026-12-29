<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Channels\Models\Channel;
use Packman\Attributes\Internal;

/** The channel row LockChannel holds for the rest of the send transaction. */
#[Internal]
final readonly class LockedSendChannel
{
    public function __construct(public Channel $channel) {}
}
