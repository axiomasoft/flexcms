<?php

declare(strict_types=1);

namespace Chatom\Agents\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Data\MessageId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Minimal accepted trigger; possession does not authorize publication. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AgentMessageSnapshot
{
    public function __construct(
        public MessageId $id,
        public ActorRef $sender,
        public MessageDocument $content,
        public int $position,
        public int $revision,
    ) {}
}
