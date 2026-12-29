<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Commands;

use Closure;

final readonly class DistrictBatch
{
    /**
     * @param  ?Closure(list<array<string, mixed>>, int): void  $beforeCasHook  Invoked between batch SELECT and CAS UPDATE
     * @param  ?Closure(int, list<array<string, mixed>>): void  $afterCommitBeforeCursorHook  Invoked after COMMIT and before cursor write
     */
    public function __construct(
        public ?string $cursorFile = null,
        public ?string $ledgerFile = null,
        public int $batchSize = 2000,
        public int $rulesVersion = 1,
        public ?string $afterId = null,
        public ?string $afterLocale = null,
        public ?int $stopAfterProcessed = null,
        public bool $sweepNullsFromStart = true,
        public ?Closure $beforeCasHook = null,
        public ?Closure $afterCommitBeforeCursorHook = null,
    ) {}
}
