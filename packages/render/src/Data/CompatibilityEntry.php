<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

/**
 * Result of CheckOverride::handle(): base provenance, source diff, expected inputs, and asset delta.
 */
final readonly class CompatibilityEntry
{
    /**
     * @param  array<string, mixed>  $sourceDiff
     * @param  array<string, mixed>  $expectedInputs
     * @param  array<string, mixed>  $assets
     * @param  array<string, mixed>  $comparisons
     */
    public function __construct(
        public string $block,
        public string $variant,
        public string $owner,
        public string $overridePath,
        public string $baseRelease,
        public string $basePath,
        public string $baseHash,
        public ?string $currentBaseHash,
        public int $viewContract,
        public bool $compatible,
        public bool $baseAvailable,
        public bool $baseChanged,
        public bool $requiresReview,
        public string $status,
        public ?string $reason,
        public array $sourceDiff,
        public array $expectedInputs,
        public array $assets,
        public array $comparisons = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'block' => $this->block,
            'variant' => $this->variant,
            'owner' => $this->owner,
            'overridePath' => $this->overridePath,
            'baseRelease' => $this->baseRelease,
            'basePath' => $this->basePath,
            'baseHash' => $this->baseHash,
            'currentBaseHash' => $this->currentBaseHash,
            'viewContract' => $this->viewContract,
            'compatible' => $this->compatible,
            'baseAvailable' => $this->baseAvailable,
            'baseChanged' => $this->baseChanged,
            'requiresReview' => $this->requiresReview,
            'status' => $this->status,
            'reason' => $this->reason,
            'sourceDiff' => $this->sourceDiff,
            'expectedInputs' => $this->expectedInputs,
            'assets' => $this->assets,
            'comparisons' => $this->comparisons,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            block: $data['block'],
            variant: $data['variant'],
            owner: $data['owner'],
            overridePath: $data['overridePath'],
            baseRelease: $data['baseRelease'],
            basePath: $data['basePath'],
            baseHash: $data['baseHash'],
            currentBaseHash: $data['currentBaseHash'],
            viewContract: (int) $data['viewContract'],
            compatible: (bool) $data['compatible'],
            baseAvailable: (bool) $data['baseAvailable'],
            baseChanged: (bool) $data['baseChanged'],
            requiresReview: (bool) $data['requiresReview'],
            status: $data['status'],
            reason: $data['reason'],
            sourceDiff: $data['sourceDiff'],
            expectedInputs: $data['expectedInputs'],
            assets: $data['assets'],
            comparisons: $data['comparisons'] ?? [],
        );
    }
}
