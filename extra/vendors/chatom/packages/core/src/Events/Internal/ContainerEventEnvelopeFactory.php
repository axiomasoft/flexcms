<?php

declare(strict_types=1);

namespace Chatom\Events\Internal;

use Carbon\CarbonImmutable;
use Chatom\Actors\Contracts\ActorDirectory;
use Chatom\Actors\Data\ActorRef;
use Chatom\Configuration\Internal\Settings\WireSettings;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\Enums\EventAudience;
use Chatom\Events\EventEnvelope;
use Chatom\Events\EventFamily;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Events\Exceptions\UnknownEventException;
use Chatom\Spaces\Data\SpaceId;
use LogicException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class ContainerEventEnvelopeFactory implements EventEnvelopeFactory
{
    public function __construct(
        private EventFamilyRegistry $families,
        private WireSettings $wire,
        private ActorDirectory $actors,
    ) {}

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
    ): EventEnvelope {
        $family = $wireKey instanceof EventFamily ? $wireKey : $this->families->requireWire($wireKey);
        $spaceId = SpaceId::from($space)->value;

        if ($shared && $family->audience === EventAudience::Process) {
            throw UnknownEventException::forWireKey($family->wireKey);
        }

        // A shared envelope reaches every recipient: a recipient-private field in it is a schema violation, never
        // silently stripped. Whoever holds a full payload makes the shared copy first with sharedData().
        if ($shared && $family->shared()) {
            $leaked = array_values(array_intersect(array_keys($data), $family->viewerFields));

            if ($leaked !== []) {
                throw new LogicException("Shared envelope of [{$family->wireKey}] carries the viewer field [{$leaked[0]}].");
            }
        }

        $payload = $data;
        unset($payload['event_id'], $payload['checkpoint'], $payload['space']);

        return new EventEnvelope(
            specversion: '1.0',
            id: $id,
            source: 'chatom://'.$this->wire->appId.'/spaces/'.rawurlencode($spaceId),
            type: $family->type(),
            time: CarbonImmutable::parse($time ?? 'now', 'UTC')->utc()->format('Y-m-d\\TH:i:s.v\\Z'),
            datacontenttype: 'application/json',
            dataschema: $family->dataschema(),
            subject: $subject,
            chatomspace: $spaceId,
            chatomactor: $actor instanceof ActorRef ? (string) $actor : null,
            chatomorigin: $actor instanceof ActorRef ? $this->actors->kindOf($actor)->value : 'system',
            chatomrevision: $revision,
            chatomposition: $position,
            data: $payload,
        );
    }
}
