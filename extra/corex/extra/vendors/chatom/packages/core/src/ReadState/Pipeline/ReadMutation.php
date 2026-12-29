<?php

declare(strict_types=1);

namespace Chatom\ReadState\Pipeline;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class ReadMutation
{
    public function __construct(public string $channelId, public string $readerId, public string $lastReadMessageId) {}
}
