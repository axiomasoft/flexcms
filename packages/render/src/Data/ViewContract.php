<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

/**
 * Expected view contract for a block variant during CheckOverride::handle().
 */
final readonly class ViewContract
{
    /**
     * @param  list<string>  $requiredSlots
     * @param  list<string>  $requiredInputs
     * @param  list<string>  $expectedAssets
     * @param  list<string>  $contractVariables
     */
    public function __construct(
        public string $block,
        public string $variant,
        public int $version,
        public array $requiredSlots = [],
        public array $requiredInputs = [],
        public ?string $currentBaseHash = null,
        public ?string $currentBaseSource = null,
        public ?string $previousBaseHash = null,
        public ?string $previousBaseSource = null,
        public int $assetVersion = 1,
        public array $expectedAssets = [],
        public ?string $expectedBasePath = null,
        public array $contractVariables = ['view'],
    ) {}
}
