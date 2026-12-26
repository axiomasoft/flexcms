<?php

declare(strict_types=1);

namespace FlexCMS\Content\Documents;

use FlexCMS\Content\Exceptions\ContentException;

final readonly class MenuBody
{
    /** @param list<InternalLink> $items */
    public function __construct(
        public array $items,
    ) {}

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $rawItems = $data['items'] ?? null;
        if (! is_array($rawItems) || ! array_is_list($rawItems)) {
            throw new ContentException('invalid_menu_body', 422, 'Menu document requires items array.');
        }
        $items = [];
        foreach ($rawItems as $item) {
            if (! is_array($item)) {
                throw new ContentException('invalid_menu_item', 422, 'Menu item must be an object.');
            }
            $items[] = InternalLink::fromArray($item);
        }

        return new self($items);
    }

    /** @return array{items: list<array<string, string>>} */
    public function toArray(): array
    {
        return [
            'items' => array_map(static fn (InternalLink $i): array => $i->toArray(), $this->items),
        ];
    }
}
