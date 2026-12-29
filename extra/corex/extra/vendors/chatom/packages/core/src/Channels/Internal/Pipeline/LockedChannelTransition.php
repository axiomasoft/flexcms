<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Pipeline;

use Chatom\Channels\Models\Channel;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LockedChannelTransition
{
    public function __construct(public Channel $channel) {}
}
