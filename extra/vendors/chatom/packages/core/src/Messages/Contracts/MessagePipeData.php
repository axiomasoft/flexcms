<?php

declare(strict_types=1);

namespace Chatom\Messages\Contracts;

use Chatom\Actors\Contracts\Actor;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Enums\MessageType;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Read-only message data exposed to application-defined send pipeline stages.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface MessagePipeData
{
    public function channelId(): string;

    public function sender(): Actor;

    public function body(): string;

    public function content(): ?MessageDocument;

    public function type(): MessageType;

    public function space(): ?string;

    /** The id of the message this one replies in the thread of, exactly as the send command carried it (a key of the space); null for a top-level message. */
    public function parentId(): ?string;

    /** @return array<string, list<object>> */
    public function contributions(): array;
}
