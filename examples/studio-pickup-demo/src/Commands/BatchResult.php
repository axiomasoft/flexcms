<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Commands;

final readonly class BatchResult
{
    /**
     * @param  list<array{id: string, locale: string, version: int, status: string, reason: string, candidates?: list<string>}>  $disputed
     * @param  list<array{id: string, locale: string, seenVersion: int, currentVersion: ?int, outcome: string, district: ?string}>  $conflictDetails
     */
    public function __construct(
        public int $inspected,
        public int $updated,
        public int $conflicts,
        public array $disputed,
        public array $conflictDetails,
        public ?string $lastId,
        public ?string $lastLocale,
        public bool $paused,
        public bool $sweepPerformed,
        public int $batchesCommitted,
        public int $remainingNullCount,
        public string $directoryDigest,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'inspected' => $this->inspected,
            'updated' => $this->updated,
            'conflicts' => $this->conflicts,
            'disputed' => $this->disputed,
            'conflictDetails' => $this->conflictDetails,
            'lastId' => $this->lastId,
            'lastLocale' => $this->lastLocale,
            'paused' => $this->paused,
            'sweepPerformed' => $this->sweepPerformed,
            'batchesCommitted' => $this->batchesCommitted,
            'remainingNullCount' => $this->remainingNullCount,
            'directoryDigest' => $this->directoryDigest,
        ];
    }
}
