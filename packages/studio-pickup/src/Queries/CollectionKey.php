<?php

declare(strict_types=1);

namespace Studio\Pickup\Queries;

final readonly class CollectionKey
{
    public function __construct(
        public string $cityId,
        public int $limit = 12,
        public ?string $afterId = null,
        public int $schemaVersion = 2,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'afterId' => $this->afterId,
            'cityId' => $this->cityId,
            'limit' => $this->limit,
            'schemaVersion' => $this->schemaVersion,
        ];
    }
}
