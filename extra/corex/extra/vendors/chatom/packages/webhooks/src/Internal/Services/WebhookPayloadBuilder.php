<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Internal\Services;

use Chatom\Actors\Data\ActorRef;
use Chatom\Events\Contracts\EventEnvelopeFactory;
use Chatom\Events\EventFamilyRegistry;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Internal\Support\StoredValue;
use Chatom\Webhooks\Models\Internal\WebhookDelivery;
use Chatom\Webhooks\Models\Internal\WebhookEndpoint;
use Packman\Attributes\Internal;
use TypeError;

/**
 * Projects a stored webhook delivery payload into its signed CloudEvents JSON body
 * for a target endpoint, applying audience allowlists and integration envelopes.
 */
#[Internal]
final readonly class WebhookPayloadBuilder
{
    public function __construct(
        private EventFamilyRegistry $families,
        private SharedIntegrationPayload $integrationPayload,
        private PayloadAudience $audience,
        private EventEnvelopeFactory $envelopes,
    ) {}

    public function build(WebhookDelivery $delivery, WebhookEndpoint $endpoint, SpaceId $space): string
    {
        $payload = $delivery->payload;
        $allowlist = is_array($endpoint->data_allowlist) ? $endpoint->data_allowlist : null;

        if (isset($payload['__integration'], $payload['envelope'])) {
            $family = $this->families->requireWire($delivery->event);
            $envelope = $this->integrationPayload->project($family, $space, $payload, $allowlist);

            return json_encode($envelope, JSON_THROW_ON_ERROR);
        }

        $resourceRevision = isset($payload['__resource_revision']) ? StoredValue::integer($payload['__resource_revision']) : null;
        $channelPosition = isset($payload['__channel_position']) ? StoredValue::integer($payload['__channel_position']) : null;
        $actorData = $payload['__actor'] ?? null;
        $actor = null;

        if (is_array($actorData)) {
            $type = $actorData['type'] ?? null;
            $id = $actorData['id'] ?? null;

            if (! is_string($type) || (! is_string($id) && ! is_int($id))) {
                throw new TypeError('Invalid stored webhook actor.');
            }

            $actor = ActorRef::of($type, $id);
        }

        $time = is_string($payload['__time'] ?? null) ? $payload['__time'] : $delivery->created_at?->toISOString();
        $subject = isset($payload['channel_id']) ? 'channels/'.StoredValue::string($payload['channel_id']) : null;
        unset($payload['__resource_revision'], $payload['__channel_position'], $payload['__actor'], $payload['__time'], $payload['event_id']);

        $family = $this->families->requireWire($delivery->event);
        $projected = $this->audience->project(
            family: $family,
            payload: $payload,
            allowlist: $allowlist,
        );

        return json_encode($this->envelopes->wrap(
            wireKey: $family,
            id: $delivery->event_id ?? '',
            data: $projected,
            space: (string) $space,
            actor: $actor,
            subject: $subject,
            time: $time,
            revision: $resourceRevision,
            position: $channelPosition,
        )->toArray(), JSON_THROW_ON_ERROR);
    }
}
