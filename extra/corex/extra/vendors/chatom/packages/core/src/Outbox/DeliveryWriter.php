<?php

declare(strict_types=1);

namespace Chatom\Outbox;

use Chatom\Outbox\Data\DeliveryId;
use Chatom\Outbox\Data\DeliverySource;
use Chatom\Spaces\Data\SpaceId;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Durable staging only: no handler resolution, transport, queue or filesystem work. */
#[Spi(kind: SpiKind::Call, since: '1.0')]
interface DeliveryWriter
{
    /**
     * Requires an already active transaction on this space's connection, including host outer transactions.
     * Payload is self-contained JSON with version, destination_revision and audience_policy metadata.
     * The latter two are stable semantic IDs, never credentials or a definitions/configuration digest.
     *
     * @param  array<string, mixed>  $payload
     */
    public function stage(SpaceId $space, DeliverySource $source, string $consumerKey, string $destinationKey, array $payload): DeliveryId;
}
