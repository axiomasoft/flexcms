<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commands;

use Commerz\Operations\Contracts\OperationReceipts;
use Commerz\Operations\Fingerprint;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Data\CartView;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Access\CartAccess;
use FlexStore\Storefront\Commerz\StoreBinding;
use FlexStore\Storefront\Data\DemoRefs;
use Illuminate\Support\Str;
use InvalidArgumentException;

abstract readonly class CartCommand
{
    public function __construct(protected CartAccess $access, protected StoreBinding $binding, private OperationReceipts $receipts) {}

    final public function handle(SiteScope $site, Viewer $viewer, string $key, array $input = []): array
    {
        return $this->access->write($site, $viewer, function () use ($site, $viewer, $key, $input) {
            $refs = $this->binding->resolve($site);
            if (! $this instanceof CreateCart) {
                if (! Str::isUuid($input['cartId'] ?? null)) {
                    throw new InvalidArgumentException;
                }
                $this->access->assertOwned($site, $viewer, new CartId($input['cartId']));
                if (! is_int($input['expectedVersion'] ?? null) || $input['expectedVersion'] < 1) {
                    throw new InvalidArgumentException;
                }
            }
            if (! Str::isUuid($key) || count($input) !== static::FIELDS) {
                throw new InvalidArgumentException;
            }
            $result = $this->receipts->once(
                static::OPERATION, $this->access->key($site, $viewer, $key), Fingerprint::of($input),
                function () use ($site, $viewer, $refs, $input) {
                    if (config('storefront.salesOpen') !== true) {
                        throw new Denied('store_restricted');
                    }
                    $this->binding->verify($refs);

                    return $this->apply($site, $viewer, $refs, $input);
                },
                static fn (array $value) => $value,
                static fn (array $value) => $value,
            );
            if ($this instanceof CreateCart) {
                $this->access->assertOwned($site, $viewer, new CartId($result['id']));
            }

            return $result;
        });
    }

    abstract protected function apply(SiteScope $site, Viewer $viewer, DemoRefs $refs, array $input): array;

    protected function result(CartView $cart): array
    {
        return ['id' => $cart->id->value, 'version' => $cart->version];
    }
}
