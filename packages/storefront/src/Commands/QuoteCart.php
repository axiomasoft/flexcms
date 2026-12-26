<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Commands;

use Commerz\Sales\Carts\Data\CartId;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use FlexStore\Storefront\Commerz\CheckoutAdapter;
use FlexStore\Storefront\Data\DemoRefs;

final readonly class QuoteCart extends CartCommand
{
    protected const OPERATION = 'storefront.quote.v1';

    protected const FIELDS = 2;

    protected function apply(SiteScope $site, Viewer $viewer, DemoRefs $refs, array $input): array
    {
        return app(CheckoutAdapter::class)->quote($site, $viewer, $refs, new CartId($input['cartId']), $input['expectedVersion']);
    }
}
