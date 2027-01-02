<?php

declare(strict_types=1);

namespace Flex\Foundation\Scheduling\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Scheduling\Data\ScheduledWakeup;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface WakeupReader
{
    /**
     * Lists pending/retry-scheduled wakeup requests matching the given scope and kinds, ordered by fireAt ascending.
     *
     * @param  list<string>  $kinds
     * @return list<ScheduledWakeup>
     */
    public function listPending(DataScope $scope, array $kinds, int $limit = 100): array;
}
