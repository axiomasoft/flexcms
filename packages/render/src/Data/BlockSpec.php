<?php

declare(strict_types=1);

namespace FlexCMS\Render\Data;

use DomainException;

/**
 * Compiled, immutable block definition stored in BlockRegistry.
 */
final readonly class BlockSpec
{
    /**
     * @param list<string> $allowedSlots
     * @param array<string, array<string, mixed>> $fields
     * @param array<string, array<string, mixed>> $variants
     * @param array<string, bool> $allowFallback
     * @param list<array<string, mixed>> $baseCss
     * @param array<string, mixed> $publicData
     * @param array<string, array<string, string>> $lang
     */
    public function __construct(
        public string $key,
        public string $owner,
        public int $schemaVersion,
        public int $viewContract,
        public array $allowedSlots,
        public array $fields,
        public array $variants,
        public array $allowFallback,
        public array $baseCss,
        public array $publicData,
        public array $lang = [],
        public ?string $schemaRef = null,
        public int $assetVersion = 1,
    ) {}

    public function assertSlotAllowed(string $slot): void
    {
        if (!in_array($slot, $this->allowedSlots, true)) {
            throw new DomainException("forbidden_slot:{$this->key}:{$slot}");
        }
    }

    /**
     * Safe metadata for T09 editor schema handoff (no server filesystem paths or internal classes).
     *
     * @return array<string, mixed>
     */
    public function toEditorDescriptor(): array
    {
        return [
            'key' => $this->key,
            'owner' => $this->owner,
            'schemaVersion' => $this->schemaVersion,
            'schemaRef' => $this->schemaRef,
            'viewContract' => $this->viewContract,
            'allowedSlots' => $this->allowedSlots,
            'allowedVariants' => array_keys($this->variants),
            'fallbackVariants' => array_keys(array_filter($this->allowFallback)),
            'fields' => $this->fields,
            'publicData' => $this->publicData,
            'lang' => $this->lang,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'owner' => $this->owner,
            'schemaVersion' => $this->schemaVersion,
            'schemaRef' => $this->schemaRef,
            'viewContract' => $this->viewContract,
            'allowedSlots' => $this->allowedSlots,
            'fields' => $this->fields,
            'variants' => $this->variants,
            'allowFallback' => $this->allowFallback,
            'baseCss' => $this->baseCss,
            'publicData' => $this->publicData,
            'lang' => $this->lang,
            'assetVersion' => $this->assetVersion,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            key: $data['key'],
            owner: $data['owner'],
            schemaVersion: (int) $data['schemaVersion'],
            viewContract: (int) $data['viewContract'],
            allowedSlots: $data['allowedSlots'],
            fields: $data['fields'],
            variants: $data['variants'],
            allowFallback: $data['allowFallback'],
            baseCss: $data['baseCss'],
            publicData: $data['publicData'],
            lang: $data['lang'] ?? [],
            schemaRef: $data['schemaRef'] ?? null,
            assetVersion: (int) ($data['assetVersion'] ?? 1),
        );
    }
}
