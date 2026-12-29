<?php

declare(strict_types=1);

namespace Chatom\Audit\Data;

use Chatom\Actors\Data\ActorRef;
use Chatom\Audit\Enums\AuditAction;
use Chatom\Events\EventId;
use Chatom\Spaces\Data\SpaceId;
use DateTimeImmutable;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final readonly class AuditIntent
{
    /** @param array<string, bool|int|float|string|null> $target */
    public function __construct(
        public AuditId $id,
        public SpaceId $space,
        public AuditAction $action,
        public ActorRef $actor,
        public array $target,
        public string $outcome,
        public DateTimeImmutable $occurredAt,
        public ?string $correlationId = null,
        public ?EventId $eventId = null,
    ) {}
}
