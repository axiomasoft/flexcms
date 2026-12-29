<?php

declare(strict_types=1);

namespace Chatom\Messages\Internal\Pipeline;

use Chatom\Channels\Models\Channel;
use Packman\Attributes\Internal;

/**
 * Pre-transaction channel row already fetched before entering the send pipeline.
 * Strictly for Phase::Authorize — Phase::Reauthorize always uses LockedSendChannel.
 */
#[Internal]
final readonly class PreloadedChannel
{
    public function __construct(public Channel $channel) {}
}
