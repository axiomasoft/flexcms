<?php

declare(strict_types=1);

namespace Flex\Webhooks\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Webhooks\Data\WebhookDelivery;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface WebhookDeliveryStore
{
    public function find(DataScope $scope, string $id): ?WebhookDelivery;

    /** @return list<WebhookDelivery> */
    public function forEvent(DataScope $scope, string $eventId): array;
}
