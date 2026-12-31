<?php

declare(strict_types=1);

namespace Flex\Dam\Data;

/**
 * Paginated result returned by AssetPicker::page().
 */
final readonly class AssetPickerPage
{
    /** @param list<AssetPickerItem> $items */
    public function __construct(
        public array $items,
        public ?string $next = null,
    ) {}

    /** @return array{items: list<array{fileId: string, version: int, thumbnail: ?string}>, next: ?string} */
    public function toLegacyArray(): array
    {
        return [
            'items' => array_map(static fn (AssetPickerItem $i): array => $i->toLegacyArray(), $this->items),
            'next' => $this->next,
        ];
    }
}
