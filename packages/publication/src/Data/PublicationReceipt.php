<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Data;

final readonly class PublicationReceipt
{
    /**
     * @param  array<string, array<string, int>>  $revisions
     */
    public function __construct(
        public string $operationKey,
        public int $generation,
        public ?int $baseGeneration,
        public array $revisions,
        public string $manifestHash,
        public string $impactHash,
        public string $eventId,
        public bool $replayed = false,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'operationKey' => $this->operationKey,
            'generation' => 'g'.$this->generation,
            'generationNumber' => $this->generation,
            'baseGeneration' => $this->baseGeneration !== null ? 'g'.$this->baseGeneration : null,
            'revisions' => $this->revisions,
            'manifestHash' => $this->manifestHash,
            'impactHash' => $this->impactHash,
            'eventId' => $this->eventId,
            'replayed' => $this->replayed,
        ];
    }
}
