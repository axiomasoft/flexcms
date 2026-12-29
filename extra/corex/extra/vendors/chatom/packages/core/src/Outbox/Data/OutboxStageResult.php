<?php

declare(strict_types=1);

namespace Chatom\Outbox\Data;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class OutboxStageResult
{
    /** @param list<string> $consumers */
    public function __construct(
        public string $eventId,
        public string $status,
        public bool $replayed,
        public array $consumers,
    ) {}
}
