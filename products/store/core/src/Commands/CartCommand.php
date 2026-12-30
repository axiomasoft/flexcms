<?php

declare(strict_types=1);

namespace FlexStore\Core\Commands;

use Commerz\Operations\Contracts\OperationReceipts;
use Commerz\Operations\Fingerprint;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Data\CartView;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Access\CartAccess;
use FlexStore\Core\Commerz\StoreBinding;
use FlexStore\Core\Data\DemoRefs;
use FlexStore\Core\Exceptions\StoreDenied;
use Illuminate\Support\Str;
use InvalidArgumentException;

abstract readonly class CartCommand
{
    protected const string OPERATION = '';

    protected const int FIELDS = 0;

    public function __construct(
        protected CartAccess $access,
        protected StoreBinding $binding,
        private OperationReceipts $receipts,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    final public function handle(ExecutionContext $context, Principal $principal, string $key, array $input = []): array
    {
        return $this->access->write($context, $principal, function () use ($context, $principal, $key, $input): array {
            $refs = $this->binding->resolve($context);
            if (! $this instanceof CreateCart) {
                $cartId = $input['cartId'] ?? null;
                if (! is_string($cartId) || ! Str::isUuid($cartId)) {
                    throw new InvalidArgumentException;
                }
                $this->access->assertOwned($context, $principal, new CartId($cartId));
                if (! is_int($input['expectedVersion'] ?? null) || $input['expectedVersion'] < 1) {
                    throw new InvalidArgumentException;
                }
            }
            if (! Str::isUuid($key) || count($input) !== static::FIELDS) {
                throw new InvalidArgumentException;
            }
            $result = $this->receipts->once(
                static::OPERATION,
                $this->access->key($context, $principal, $key),
                Fingerprint::of($input),
                function () use ($context, $principal, $refs, $input): array {
                    if (config('store.salesOpen') !== true) {
                        throw new StoreDenied('store_restricted');
                    }
                    $this->binding->verify($refs);

                    return $this->apply($context, $principal, $refs, $input);
                },
                static fn (array $value): array => $value,
                static fn (array $value): array => $value,
            );
            if ($this instanceof CreateCart) {
                $id = $result['id'] ?? null;
                if (! is_string($id)) {
                    throw new InvalidArgumentException;
                }
                $this->access->assertOwned($context, $principal, new CartId($id));
            }

            /** @var array<string, mixed> $result */
            return $result;
        });
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    abstract protected function apply(ExecutionContext $context, Principal $principal, DemoRefs $refs, array $input): array;

    /** @return array{id: string, version: int} */
    protected function result(CartView $cart): array
    {
        return ['id' => $cart->id->value, 'version' => $cart->version];
    }
}
