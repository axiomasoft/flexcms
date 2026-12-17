<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commerz;

use Commerz\Money\Money;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Checkout\Contracts\ConfirmedCheckout;
use Commerz\Sales\Checkout\Data\{ConfirmOffer, PlacementReceipt, QuoteOffer};
use FlexCMS\Sites\{SiteScope, Viewer};
use FlexStore\Storefront\Access\CartAccess;
use FlexStore\Storefront\Data\{DemoRefs, PlaceOrderInput};

final readonly class CheckoutAdapter
{
    public function __construct(private ConfirmedCheckout $checkout, private CartAccess $access) {}

    private function options(SiteScope $site, Viewer $viewer, DemoRefs $refs): array
    {
        return [
            'scopeRef' => $site->installationId.'/'.$site->siteId,
            'subjectRef' => $this->access->subject($site, $viewer),
            'testMode' => $refs->testMode, 'aliases' => [$refs->v1 => 'v1'],
            'sellerRef' => config('storefront.seller'), 'saleTermsVersion' => 'demo-1', 'rulesVersion' => 'retail-1',
        ];
    }

    public function quote(SiteScope $site, Viewer $viewer, DemoRefs $refs, CartId $cart, int $version): array
    {
        $offer = $this->checkout->quote(new QuoteOffer($cart, $version, ...$this->options($site, $viewer, $refs), ttlSeconds: 900));
        return [
            'cartId' => $cart->value, 'cartVersion' => $offer->cartVersion, 'offerId' => $offer->offerId,
            'issuedAt' => $offer->issuedAt->format(DATE_ATOM), 'expiresAt' => $offer->expiresAt->format(DATE_ATOM),
            'termsHash' => $offer->termsHash, 'terms' => $offer->terms, 'total' => self::money($offer->total),
        ];
    }

    public function confirm(SiteScope $site, Viewer $viewer, DemoRefs $refs, PlaceOrderInput $input): PlacementReceipt
    {
        return $this->checkout->confirm(new ConfirmOffer(
            new CartId($input->cartId), $input->offerId, $input->cartVersion, $input->termsHash,
            Money::ofMinor((int) $input->expectedTotal['minor'], $input->expectedTotal['currency']),
            $this->access->key($site, $viewer, $input->clientKey), ...$this->options($site, $viewer, $refs),
        ));
    }

    public static function money(Money $money): array
    {
        return ['minor' => (string) $money->amountMinor, 'currency' => $money->currency->code];
    }
}
