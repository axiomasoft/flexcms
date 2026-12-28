<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commerz;

use Commerz\Money\Money;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Checkout\Contracts\ConfirmedCheckout;
use Commerz\Sales\Checkout\Data\ConfirmOffer;
use Commerz\Sales\Checkout\Data\PlacementReceipt;
use Commerz\Sales\Checkout\Data\QuoteOffer;
use Commerz\Sales\Facades\Sales;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Access\CartAccess;
use FlexStore\Storefront\Data\DemoRefs;
use FlexStore\Storefront\Data\PlaceOrderInput;

final readonly class CheckoutAdapter
{
    public function __construct(private ConfirmedCheckout $checkout, private CartAccess $access, private StoreBinding $binding) {}

    /**
     * @return array{
     *     scopeRef: string,
     *     subjectRef: string,
     *     testMode: bool,
     *     aliases: array<string, string>,
     *     sellerRef: string,
     *     saleTermsVersion: string,
     *     rulesVersion: string
     * }
     */
    private function options(SiteScope $site, Viewer $viewer, DemoRefs $refs, CartId $id): array
    {
        $subject = $this->access->subject($site, $viewer);
        $cart = Sales::carts()->find($id);
        $aliases = [];
        if ($cart->state === CartState::Open) {
            [, $allowed] = $this->binding->offered($site, $viewer);
            foreach ($allowed as $alias => $ref) {
                $aliases[(string) $ref] = $alias;
            }
            // Commerz otherwise uses the SKU as the alias for an unmapped line.
            foreach ($cart->lines as $line) {
                if (! isset($aliases[(string) $line->sellable])) {
                    throw new Denied('unavailable', 409);
                }
            }
        }

        $sellerRef = config('storefront.seller');

        return [
            'scopeRef' => $site->installationId.'/'.$site->siteId,
            'subjectRef' => $subject,
            'testMode' => $refs->testMode, 'aliases' => $aliases,
            'sellerRef' => is_string($sellerRef) ? $sellerRef : '',
            'saleTermsVersion' => 'demo-1', 'rulesVersion' => 'retail-1',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function quote(SiteScope $site, Viewer $viewer, DemoRefs $refs, CartId $cart, int $version): array
    {
        $options = $this->options($site, $viewer, $refs, $cart);
        $offer = $this->checkout->quote(new QuoteOffer(
            $cart,
            $version,
            $options['scopeRef'],
            $options['subjectRef'],
            testMode: $options['testMode'],
            ttlSeconds: 900,
            aliases: $options['aliases'],
            sellerRef: $options['sellerRef'],
            saleTermsVersion: $options['saleTermsVersion'],
            rulesVersion: $options['rulesVersion'],
        ));

        return [
            'cartId' => $cart->value, 'cartVersion' => $offer->cartVersion, 'offerId' => $offer->offerId,
            'issuedAt' => $offer->issuedAt->format(DATE_ATOM), 'expiresAt' => $offer->expiresAt->format(DATE_ATOM),
            'termsHash' => $offer->termsHash, 'terms' => $offer->terms, 'total' => self::money($offer->total),
        ];
    }

    public function confirm(SiteScope $site, Viewer $viewer, DemoRefs $refs, PlaceOrderInput $input): PlacementReceipt
    {
        $cart = new CartId($input->cartId);
        $options = $this->options($site, $viewer, $refs, $cart);

        return $this->checkout->confirm(new ConfirmOffer(
            $cart,
            $input->offerId,
            $input->cartVersion,
            $input->termsHash,
            Money::ofMinor((int) $input->expectedTotal['minor'], $input->expectedTotal['currency']),
            $this->access->key($site, $viewer, $input->clientKey),
            $options['scopeRef'],
            $options['subjectRef'],
            testMode: $options['testMode'],
            aliases: $options['aliases'],
            sellerRef: $options['sellerRef'],
            saleTermsVersion: $options['saleTermsVersion'],
            rulesVersion: $options['rulesVersion'],
        ));
    }

    /**
     * @return array{minor: string, currency: string}
     */
    public static function money(Money $money): array
    {
        return ['minor' => (string) $money->amountMinor, 'currency' => $money->currency->code];
    }
}
