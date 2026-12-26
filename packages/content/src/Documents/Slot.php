<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class Slot
{
    /** @param list<Placement> $placements */
    public function __construct(
        public string $name,
        public array $placements = [],
    ) {
        if ($name === '' || preg_match('/^[a-z][a-z0-9_-]{0,63}$/', $name) !== 1) {
            throw new ContentException('invalid_slot', 422, "Invalid slot name '{$name}'.");
        }
    }

    /** @param array<mixed> $items */
    public static function fromArray(string $name, array $items): self
    {
        if (! array_is_list($items)) {
            throw new ContentException('invalid_slot_items', 422, "Slot '{$name}' placements must be a JSON array.");
        }
        $placements = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                throw new ContentException('invalid_placement', 422, "Slot '{$name}' entry must be a placement object.");
            }
            $placements[] = Placement::fromArray($item);
        }

        return new self($name, $placements);
    }

    /** @return list<array<string, mixed>> */
    public function toArray(): array
    {
        return array_map(static fn (Placement $p): array => $p->toArray(), $this->placements);
    }
}
