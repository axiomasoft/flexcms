<?php

declare(strict_types=1);

namespace FlexCMS\Webhooks\Internal;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Webhooks\Contracts\WebhookEgressPolicy;
use FlexCMS\Webhooks\Data\WebhookDestination;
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
