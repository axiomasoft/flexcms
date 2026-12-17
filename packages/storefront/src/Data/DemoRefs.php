<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Data;

use Commerz\Context\CommerceContext;
use Commerz\Identity\SellableRef;
use Commerz\Money\Currency;
use Commerz\Stores\Data\ChannelId;

final readonly class DemoRefs
{
    public function __construct(
        public string $store,
        public string $channel,
        public string $product,
        public string $v1,
        public string $priceList,
        public string $item,
        public string $location,
        public string $method,
        public bool $testMode,
    ) {}

    public function sellable(): SellableRef
    {
        return SellableRef::fromString($this->v1);
    }

    public function context(): CommerceContext
    {
        return CommerceContext::for(new ChannelId($this->channel),
            Currency::of(config('storefront.currency')), config('storefront.locale'));
    }
}
