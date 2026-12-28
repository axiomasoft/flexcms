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
    protected const string OPERATION = '';

    protected const int FIELDS = 0;

    public function __construct(protected CartAccess $access, protected StoreBinding $binding, private OperationReceipts $receipts) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    final public function handle(SiteScope $site, Viewer $viewer, string $key, array $input = []): array
    {
        $result = $this->access->write($site, $viewer, function () use ($site, $viewer, $key, $input): array {
            $refs = $this->binding->resolve($site);
            if (! $this instanceof CreateCart) {
                $cartId = $input['cartId'] ?? null;
                if (! is_string($cartId) || ! Str::isUuid($cartId)) {
                    throw new InvalidArgumentException;
                }
                $this->access->assertOwned($site, $viewer, new CartId($cartId));
                if (! is_int($input['expectedVersion'] ?? null) || $input['expectedVersion'] < 1) {
                    throw new InvalidArgumentException;
                }
            }
            if (! Str::isUuid($key) || count($input) !== static::FIELDS) {
                throw new InvalidArgumentException;
            }
            $result = $this->receipts->once(
                static::OPERATION, $this->access->key($site, $viewer, $key), Fingerprint::of($input),
                function () use ($site, $viewer, $refs, $input): array {
                    if (config('storefront.salesOpen') !== true) {
                        throw new Denied('store_restricted');
                    }
                    $this->binding->verify($refs);

                    return $this->apply($site, $viewer, $refs, $input);
                },
                static fn (array $value): array => $value,
                static fn (array $value): array => $value,
            );
            if ($this instanceof CreateCart) {
                $id = $result['id'] ?? null;
                if (! is_string($id)) {
                    throw new InvalidArgumentException;
                }
                $this->access->assertOwned($site, $viewer, new CartId($id));
            }

            return $result;
        });
        assert(is_array($result));

        /** @var array<string, mixed> $result */
        return $result;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    abstract protected function apply(SiteScope $site, Viewer $viewer, DemoRefs $refs, array $input): array;

    /**
     * @return array{id: string, version: int}
     */
    protected function result(CartView $cart): array
    {
        return ['id' => $cart->id->value, 'version' => $cart->version];
    }
}
