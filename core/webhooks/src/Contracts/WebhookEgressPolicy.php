<?php

declare(strict_types=1);

namespace Flex\Webhooks\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Webhooks\Data\WebhookDestination;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface WebhookEgressPolicy
{
    /** Called on subscription create/update and before every attempt, including replays. */
    public function allows(DataScope $scope, WebhookDestination $destination): bool;
}
