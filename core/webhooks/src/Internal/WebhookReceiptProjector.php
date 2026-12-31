<?php

declare(strict_types=1);

namespace Flex\Webhooks\Internal;

use Flex\Foundation\Context\Contracts\ProviderReceiptProjector;
use Flex\Foundation\Context\Data\ProviderEffectStatus;
use Flex\Foundation\Context\Data\ProviderObservation;
use Flex\Foundation\Context\Enums\ProviderObservationKind;
use Flex\Webhooks\Contracts\WebhookEgressPolicy;
use Flex\Webhooks\Contracts\WebhookProviderLookup;
use Flex\Webhooks\Data\WebhookDestination;
use Flex\Webhooks\Data\WebhookProviderReference;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use Packman\Attributes\Internal;

#[Internal]
final readonly class WebhookReceiptProjector implements ProviderReceiptProjector
{
    public function __construct(
        private SqlWebhookDeliveryStore $store,
        private Container $container,
        private WebhookEgressPolicy $egress,
    ) {}

    public function owner(): string
    {
        return WebhookWork::Owner;
    }

    public function lookup(ProviderEffectStatus $status): ?ProviderObservation
    {
        $delivery = $this->store->providerDelivery($status);

        if ($delivery === null) {
            return $this->store->claimPrecededSend($status)
                ? new ProviderObservation(kind: ProviderObservationKind::Absent, reference: 'owner-send-not-started', observer: $this->owner())
                : null;
        }

        if (! $this->container->bound(WebhookProviderLookup::class)) {
            return null;
        }

        try {
            $destination = WebhookDestination::fromUrl($delivery->endpointSnapshot);
        } catch (InvalidArgumentException) {
            return null;
        }

        if (! $this->egress->allows(scope: $status->ticket->scope, destination: $destination)) {
            return null;
        }

        return $this->container->make(WebhookProviderLookup::class)->lookup(new WebhookProviderReference(
            scope: $status->ticket->scope, deliveryId: $delivery->id, endpoint: $delivery->endpointSnapshot, effectKey: $delivery->effectKey,
        ));
    }

    public function project(ProviderEffectStatus $status): ?string
    {
        return $this->store->project($status);
    }
}
