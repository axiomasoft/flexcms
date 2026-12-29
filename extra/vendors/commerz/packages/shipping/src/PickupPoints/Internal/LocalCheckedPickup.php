<?php

declare(strict_types=1);

namespace Commerz\Shipping\PickupPoints\Internal;

use Commerz\Context\CommerceContext;
use Commerz\Ports\Delivery\Contracts\CheckedPickup;
use Commerz\Ports\Delivery\Data\DeliveryRequest;
use Commerz\Ports\Delivery\Data\Parcel;
use Commerz\Ports\Delivery\Data\PickupChoice;
use Commerz\Ports\Delivery\Data\SelectedPickup;
use Commerz\Shipping\Options\Exceptions\DeliveryUnavailable;
use Commerz\Shipping\Options\Internal\MethodPricer;
use Commerz\Shipping\Options\Internal\PricedMethod;
use Commerz\Shipping\PickupPoints\Contracts\PickupPoints;
use Commerz\Shipping\PickupPoints\Enums\PickupPointStatus;
use Commerz\Shipping\PickupPoints\Exceptions\PickupPointNotFound;
use Commerz\Shipping\PickupPoints\Exceptions\PickupPointOversized;
use Packman\Attributes\Internal;

/**
 * Resolves a pickup choice strictly by (provider, code), verifying active status, mode alignment,
 * parcel limits, and channel availability of the selected delivery method.
 */
#[Internal]
final readonly class LocalCheckedPickup implements CheckedPickup
{
    public function __construct(
        private PickupPoints $pickupPoints,
        private MethodPricer $pricer,
    ) {}

    public function resolve(CommerceContext $context, PickupChoice $choice, Parcel $parcel): SelectedPickup
    {
        $recordId = "{$choice->provider}:{$choice->code}";

        try {
            $view = $this->pickupPoints->findView($choice->provider, $choice->code);

            if ($view->status !== PickupPointStatus::Active) {
                throw new DeliveryUnavailable(
                    $choice->methodCode,
                    'pickup_point_unavailable',
                    "pickup point '{$choice->provider}:{$choice->code}' is {$view->status->value}",
                );
            }

            $recordId = $view->id->value;
            $point = $view->toPickupPoint($context->locale);
        } catch (PickupPointNotFound) {
            try {
                $point = $this->pickupPoints->find($choice->code, $context, $choice->provider);
            } catch (PickupPointNotFound $e) {
                throw new DeliveryUnavailable($choice->methodCode, 'pickup_point_unavailable', $e->getMessage());
            }
        }

        if ($point->mode !== $choice->mode) {
            throw new DeliveryUnavailable(
                $choice->methodCode,
                'mode_mismatch',
                "pickup point '{$point->provider}:{$point->id}' supports {$point->mode->value}, not {$choice->mode->value}",
            );
        }

        $destination = $point->toDestination($choice->recipientName, $choice->recipientPhone);

        try {
            $validated = $this->pickupPoints->validateSelection($destination, $parcel, $context);
        } catch (PickupPointNotFound|PickupPointOversized $e) {
            throw new DeliveryUnavailable($choice->methodCode, 'pickup_point_unavailable', $e->getMessage());
        }

        $method = $this->pricer->price(
            new DeliveryRequest(
                context: $context,
                destination: $validated->toDestination($choice->recipientName, $choice->recipientPhone)->toDeliveryAddress(),
                parcel: $parcel,
                pickupPoint: $validated->toDestination($choice->recipientName, $choice->recipientPhone),
                mode: $choice->mode,
            ),
            $choice->methodCode,
        )[0] ?? PricedMethod::notFound($choice->methodCode);

        if (! $method->isAvailable()) {
            throw new DeliveryUnavailable($method->methodCode, $method->verdict, $method->message);
        }

        return new SelectedPickup($recordId, $validated, $choice->methodCode, $choice->mode);
    }
}
