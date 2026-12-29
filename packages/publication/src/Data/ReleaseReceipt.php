<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

readonly class ReleaseReceipt
{
    public int $generation;

    public ?int $baseGeneration;

    /**
     * @param  array<string, array<string, int>>  $revisions
     */
    public function __construct(
        public string $operationKey,
        public int $releaseNo,
        public ?int $baseReleaseNo,
        public array $revisions,
        public string $manifestHash,
        public string $impactHash,
        public string $eventId,
        public bool $replayed = false,
    ) {
        $this->generation = $releaseNo;
        $this->baseGeneration = $baseReleaseNo;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'operationKey' => $this->operationKey,
            'releaseNo' => $this->releaseNo,
            'releaseLabel' => 'r'.$this->releaseNo,
            'baseReleaseNo' => $this->baseReleaseNo,
            'revisions' => $this->revisions,
            'manifestHash' => $this->manifestHash,
            'impactHash' => $this->impactHash,
            'eventId' => $this->eventId,
            'replayed' => $this->replayed,
        ];
    }
}
