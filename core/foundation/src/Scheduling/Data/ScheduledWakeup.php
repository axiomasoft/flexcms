<?php

declare(strict_types=1);

namespace Flex\Foundation\Scheduling\Data;

use DateTimeImmutable;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '2.0.0')]
final readonly class ScheduledWakeup
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $id,
        public string $kind,
        public string $requestKey,
        public DateTimeImmutable $fireAt,
        public string $status,
        public array $payload,
    ) {
        new WakeupIdentity(kind: $kind, requestKey: $requestKey);

        if ($id === '' || $status === '' || $fireAt->getOffset() !== 0) {
            throw new InvalidArgumentException('Invalid scheduled wakeup item.');
        }
    }
}
