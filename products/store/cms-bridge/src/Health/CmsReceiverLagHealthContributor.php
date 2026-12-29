<?php

declare(strict_types=1);

namespace FlexStore\CmsBridge\Health;

use FlexCMS\System\Release\Contracts\HealthProbeContributor;
use FlexStore\Core\Health\ReceiverLagHealthProbe;

final readonly class CmsReceiverLagHealthContributor implements HealthProbeContributor
{
    public function __construct(private ReceiverLagHealthProbe $probe) {}

    public function probeName(): string
    {
        return $this->probe->probeName();
    }

    public function check(array &$metrics): bool
    {
        return $this->probe->check($metrics);
    }
}
