<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

/**
 * Deduplicated, ordered CSS and JS assets for a page response.
 */
final readonly class AssetList
{
    /**
     * @param  list<array<string, mixed>>  $styles
     * @param  list<array<string, mixed>>  $scripts
     */
    public function __construct(
        public array $styles,
        public array $scripts = [],
    ) {}

    /**
     * @return list<string>
     */
    public function styleIds(): array
    {
        return array_values(array_map(static fn (array $entry): string => $entry['id'], $this->styles));
    }

    /**
     * @return list<string>
     */
    public function styleHashes(): array
    {
        return array_values(array_map(static fn (array $entry): string => $entry['sha256'], $this->styles));
    }

    /**
     * @return list<string>
     */
    public function scriptIds(): array
    {
        return array_values(array_map(static fn (array $entry): string => $entry['id'], $this->scripts));
    }
}
