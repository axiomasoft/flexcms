<?php

declare(strict_types=1);

namespace Chatom\Operations\Internal\Data;

use Chatom\Channels\Models\Channel;
use Chatom\Messages\Models\Message;
use Packman\Attributes\Internal;

/**
 * Rows locked for one message command (channel, then message when present).
 */
#[Internal]
final readonly class MessageTransitionContext
{
    public function __construct(
        public Channel $channel,
        public ?Message $message,
        public ?string $space,
    ) {}
}
