<?php

declare(strict_types=1);

namespace Flex\Webhooks\Internal;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Webhooks\Contracts\WebhookEgressPolicy;
use Flex\Webhooks\Data\WebhookDestination;
use Override;
use Packman\Attributes\Internal;

/** @internal Host restrictions are opt-in; the separate URL policy always enforces public IPs. */
#[Internal]
final readonly class PermitPublicEgressPolicy implements WebhookEgressPolicy
{
    #[Override]
    public function allows(DataScope $scope, WebhookDestination $destination): bool
    {
        return true;
    }
}
