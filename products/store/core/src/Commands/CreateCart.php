<?php

declare(strict_types=1);

namespace FlexStore\Core\Commands;

use Commerz\Sales\Carts\Data\CreateCart as Create;
use Commerz\Sales\Facades\Sales;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Data\DemoRefs;

final readonly class CreateCart extends CartCommand
{
    protected const string OPERATION = 'storefront.create_cart.v1';

    protected const int FIELDS = 0;

    protected function apply(ExecutionContext $context, Principal $principal, DemoRefs $refs, array $input): array
    {
        $cart = Sales::carts()->create(new Create($refs->context()));
        $this->access->bind($context, $principal, $cart->id);

        return $this->result($cart);
    }
}
