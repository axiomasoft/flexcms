<?php

declare(strict_types=1);

namespace FlexCMS\Media\Filament;

final readonly class MediaPickerPage
{
    /** @param list<MediaPickerItem> $items */
    public function __construct(
        public array $items,
        public ?string $next = null,
    ) {}

    /** @return array{items: list<array{fileId: string, version: int, thumbnail: ?string}>, next: ?string} */
    public function toLegacyArray(): array
    {
        return [
            'items' => array_map(static fn (MediaPickerItem $i): array => $i->toLegacyArray(), $this->items),
            'next' => $this->next,
        ];
    }
}
