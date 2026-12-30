<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Membership\Data;

use LogicException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ClockReading
{
    public function __construct(
        public string $domainId,
        public string $processId,
        public int $ticks,
        public int $ticksPerSecond,
        public int $errorTicks,
    ) {
        if ($domainId === '' || $processId === '' || $ticks < 0 || $ticksPerSecond < 1 || $errorTicks < 0) {
            throw new LogicException('Clock reading is not qualified.');
        }
    }
}
