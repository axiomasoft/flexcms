<?php

declare(strict_types=1);

namespace Flex\Foundation\Scheduling\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Scheduling\Data\CancelResult;
use Flex\Foundation\Scheduling\Data\ScheduleResult;
use Flex\Foundation\Scheduling\Data\WakeupIdentity;
use Flex\Foundation\Scheduling\Data\WakeupRequest;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface WakeupScheduler
{
    public function schedule(WakeupRequest $request): ScheduleResult;

    public function cancel(DataScope $scope, WakeupIdentity $identity): CancelResult;
}
