<?php

declare(strict_types=1);

namespace FlexCMS\Notifications\Runtime\Internal;

use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Scheduling\Data\WakeupWindow;
use Packman\Attributes\Internal;

#[Internal]
final readonly class DigestTick
{
    public function __construct(public TenantContext $tenant, public DataScope $scope, public WakeupWindow $window, public string $requestKey) {}
}
