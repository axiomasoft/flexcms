<?php

declare(strict_types=1);

namespace FlexCMS\Content\Blueprints\Snapshots;

/**
 * Generic collection key for immutable Blueprint snapshots (without domain-specific fields).
 */
final readonly class CollectionKey
{
    /**
     * @param  array<string, scalar|null>  $filters
     */
    public function __construct(
        public string $collection,
        public array $filters = [],
        public int $limit = 12,
        public ?string $afterId = null,
        public int $schemaVersion = 1,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $filters = $this->filters;
        ksort($filters, SORT_STRING);

        return [
            'afterId' => $this->afterId,
            'collection' => $this->collection,
            'filters' => $filters,
            'limit' => $this->limit,
            'schemaVersion' => $this->schemaVersion,
        ];
    }
}
