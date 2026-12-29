<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Contracts;

use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Data\IssuedWebhookSecret;
use Chatom\Webhooks\Data\RegisterWebhookEndpoint;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Data\WebhookEndpointId;
use Chatom\Webhooks\Data\WebhookEndpointView;
use Packman\Attributes\Api;
use SensitiveParameter;

/**
 * Host-side management of webhook receivers. The host authorizes the caller;
 * this API performs no actor check. A null space means the default space.
 *
 * Invalid input throws InvalidCommandException; an id that does not exist in
 * the space throws UnknownWebhookEndpointException.
 */
#[Api(since: '1.0')]
interface WebhookEndpoints
{
    public function register(RegisterWebhookEndpoint $command): IssuedWebhookSecret;

    public function find(WebhookEndpointId $id, ?SpaceId $space = null): ?WebhookEndpointView;

    /** The previous secret stays valid for the configured rotation window. */
    public function rotateSecret(WebhookEndpointId $id, ?SpaceId $space = null, #[SensitiveParameter] ?Secret $secret = null): IssuedWebhookSecret;

    /** Stop deliveries; the endpoint can be inspected but is no longer active. */
    public function disable(WebhookEndpointId $id, ?SpaceId $space = null): WebhookEndpointView;

    /** Stop deliveries permanently and record the revocation time. */
    public function revoke(WebhookEndpointId $id, ?SpaceId $space = null): WebhookEndpointView;
}
