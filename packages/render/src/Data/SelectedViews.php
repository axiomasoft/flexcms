<?php

declare(strict_types=1);

namespace Flex\Render\Data;

/**
 * Ordered list of selected block views for a rendered page, input to CollectAssets::handle().
 */
final readonly class SelectedViews
{
    /**
     * @param  list<SelectedViewEntry|array{
     *     instanceId: string,
     *     blockKey: string,
     *     layer: string,
     *     variant: string,
     *     assetKeys: list<string>,
     *     jsKeys?: list<string>
     * }>  $entries
     */
    public function __construct(
        public string $siteId,
        public string $theme,
        public array $entries,
    ) {}

    /** @return list<SelectedViewEntry> */
    public function typedEntries(): array
    {
        $typed = [];
        foreach ($this->entries as $entry) {
            $typed[] = $entry instanceof SelectedViewEntry ? $entry : SelectedViewEntry::fromArray($entry);
        }

        return $typed;
    }
}
