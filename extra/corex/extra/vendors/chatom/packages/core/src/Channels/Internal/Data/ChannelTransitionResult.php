<?php

declare(strict_types=1);

namespace Chatom\Channels\Internal\Data;

use Chatom\Channels\Internal\Enums\ChannelTransitionCode;
use Chatom\Channels\Models\Channel;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ChannelTransitionResult
{
    public function __construct(
        public ChannelTransitionCode $code,
        public ?Channel $channel = null,
    ) {}

    public static function created(Channel $channel): self
    {
        return new self(ChannelTransitionCode::Created, $channel);
    }

    public static function unchanged(Channel $channel): self
    {
        return new self(ChannelTransitionCode::Unchanged, $channel);
    }

    public static function rejected(ChannelTransitionCode $code): self
    {
        return new self($code);
    }
}
