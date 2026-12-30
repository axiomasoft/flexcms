<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Delivery\Data;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class DeliveryTarget
{
    public function __construct(public string $channel, public string $reference) {}
}
