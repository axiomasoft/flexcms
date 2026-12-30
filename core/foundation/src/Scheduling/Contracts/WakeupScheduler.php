<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Scheduling\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Foundation\Scheduling\Data\CancelResult;
use FlexCMS\Foundation\Scheduling\Data\ScheduleResult;
use FlexCMS\Foundation\Scheduling\Data\WakeupIdentity;
use FlexCMS\Foundation\Scheduling\Data\WakeupRequest;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface WakeupScheduler
{
    public function schedule(WakeupRequest $request): ScheduleResult;

    public function cancel(DataScope $scope, WakeupIdentity $identity): CancelResult;
}
