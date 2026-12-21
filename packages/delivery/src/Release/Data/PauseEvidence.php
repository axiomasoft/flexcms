<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release\Data;

use DateTimeImmutable;

final readonly class PauseEvidence
{
    public function __construct(
        public bool $paused,
        public string $barrierFile,
        public string $operationId,
        public DateTimeImmutable $pausedAt,
        public int $activeTransactions,
        public int $activeWorkers,
        public string $reasonCode = 'paused',
    ) {}
}
