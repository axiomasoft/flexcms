<?php

declare(strict_types=1);

namespace FlexCMS\Delivery\Release\Data;

final readonly class ProcessReport
{
    /**
     * @param  list<array{pid: int, role: string, releaseId: string}>  $processes
     * @param  list<int>  $stalePids
     */
    public function __construct(
        public bool $refreshed,
        public string $releaseId,
        public array $processes,
        public array $stalePids,
        public bool $cachesCleared,
        public string $reasonCode = 'ok',
    ) {}
}
