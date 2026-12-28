<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

/**
 * Parsed override.json metadata and template contents for compatibility verification.
 */
final readonly class OverrideDescriptor
{
    /**
     * @param  list<string>  $declaredSlots
     * @param  array<string, mixed>|string  $assets
     * @param  list<string>  $replacedAssets
     */
    public function __construct(
        public string $block,
        public string $variant,
        public string $owner,
        public string $baseRelease,
        public string $basePath,
        public string $baseHash,
        public int $viewContract,
        public array|string $assets,
        public string $overridePath,
        public string $templateSource,
        public string $sourceHash,
        public int $assetVersion = 1,
        public array $declaredSlots = [],
        public array $replacedAssets = [],
    ) {}
}
