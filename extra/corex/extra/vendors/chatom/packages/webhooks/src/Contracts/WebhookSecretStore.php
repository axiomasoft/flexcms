<?php

declare(strict_types=1);

namespace Chatom\Webhooks\Contracts;

use Chatom\Spaces\Data\SpaceId;
use Chatom\Webhooks\Data\Secret;
use Chatom\Webhooks\Data\WebhookEndpointId;
use DateTimeImmutable;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use SensitiveParameter;

/**
 * Hosts may replace encrypted columns with a provisioned KMS or vault. An endpoint id is unique only inside a
 * space, so every call names the space that owns the endpoint; an unknown pair throws UnknownWebhookEndpointException.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface WebhookSecretStore
{
    public function current(SpaceId $space, WebhookEndpointId $endpoint): Secret;

    public function previous(SpaceId $space, WebhookEndpointId $endpoint, DateTimeImmutable $at): ?Secret;

    public function rotate(SpaceId $space, WebhookEndpointId $endpoint, #[SensitiveParameter] Secret $next, DateTimeImmutable $graceUntil): int;
}
