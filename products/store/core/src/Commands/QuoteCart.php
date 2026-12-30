<?php

declare(strict_types=1);

namespace FlexStore\Core\Commands;

use Commerz\Sales\Carts\Data\CartId;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Commerz\CheckoutAdapter;
use FlexStore\Core\Data\DemoRefs;
use InvalidArgumentException;

final readonly class QuoteCart extends CartCommand
{
    protected const string OPERATION = 'storefront.quote.v1';

    protected const int FIELDS = 2;

    protected function apply(ExecutionContext $context, Principal $principal, DemoRefs $refs, array $input): array
    {
        $cartId = $input['cartId'] ?? null;
        $expectedVersion = $input['expectedVersion'] ?? null;
        if (! is_string($cartId) || ! is_int($expectedVersion)) {
            throw new InvalidArgumentException;
        }

        return app(CheckoutAdapter::class)->quote($context, $principal, $refs, new CartId($cartId), $expectedVersion);
    }
}
