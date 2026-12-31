<?php

declare(strict_types=1);

namespace Flex\Notifications\Runtime\Internal;

use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Scheduling\Data\WakeupWindow;
use Packman\Attributes\Internal;

#[Internal]
final readonly class DigestTick
{
    public function __construct(public TenantContext $tenant, public DataScope $scope, public WakeupWindow $window, public string $requestKey) {}
}
