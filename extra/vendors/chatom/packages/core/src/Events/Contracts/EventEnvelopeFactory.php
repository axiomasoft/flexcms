<?php

declare(strict_types=1);

namespace Chatom\Events\Contracts;

use Chatom\Actors\Data\ActorRef;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamily;
use Chatom\Events\Exceptions\UnknownEventException;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Assembles the CloudEvents envelope of one event: the family comes from the wire key, the source from the wire
 * settings and the origin from the actor directory.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface EventEnvelopeFactory
{
    /**
     * A shared envelope reaches every recipient: a recipient-private field in it is a schema violation, never silently
     * stripped. Whoever holds a full payload makes the shared copy first with EventEnvelope::sharedData(). A private
     * envelope (`$shared` false) goes to one recipient and may carry the viewer fields.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws UnknownEventException when the wire key is unknown, or names a process event for a shared envelope
     * @throws LogicException when a shared envelope carries a viewer field of the family
     */
    public function wrap(
        EventFamily|string $wireKey,
        string $id,
        array $data,
        string $space,
        ?ActorRef $actor,
        ?string $subject = null,
        ?string $time = null,
        ?int $revision = null,
        ?int $position = null,
        bool $shared = true,
    ): EventEnvelope;
}
