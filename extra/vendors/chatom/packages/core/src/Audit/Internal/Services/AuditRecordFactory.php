<?php

declare(strict_types=1);

namespace Chatom\Audit\Internal\Services;

use Chatom\Actors\Contracts\Actor;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Audit\Data\AuditRecord;
use Chatom\Audit\Enums\AuditAction;
use DateTimeImmutable;
use Packman\Attributes\Internal;

/**
 * Builds a pure audit value from an actor the directory has already described. Time is captured here,
 * not in the value constructor.
 */
#[Internal]
final readonly class AuditRecordFactory
{
    public function __construct(private ActorDirectory $actors) {}

    /**
     * @param  array<string, bool|int|float|string|null>  $target
     */
    public function forActor(
        AuditAction $action,
        Actor $actor,
        array $target,
        string $outcome,
        ?string $correlationId = null,
    ): AuditRecord {
        return new AuditRecord(
            action: $action,
            actor: $this->actors->refOf($actor),
            target: $target,
            outcome: $outcome,
            occurredAt: new DateTimeImmutable,
            correlationId: $correlationId,
        );
    }
}
