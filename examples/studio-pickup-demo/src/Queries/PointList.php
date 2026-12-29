<?php

declare(strict_types=1);

namespace Examples\PickupDemo\Queries;

/**
 * Public DTO list returned by ListPickupPoints.
 * Strictly separated from internal editorial RecordSnapshot and Eloquent models.
 */
final readonly class PointList
{
    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $projectedFields
     */
    public function __construct(
        public int $readerVersion,
        public int $sourceSchemaVersion,
        public ?string $revision,
        public array $projectedFields,
        public array $items,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'readerVersion' => $this->readerVersion,
            'sourceSchemaVersion' => $this->sourceSchemaVersion,
            'revision' => $this->revision,
            'projectedFields' => $this->projectedFields,
            'items' => $this->items,
        ];
    }
}
